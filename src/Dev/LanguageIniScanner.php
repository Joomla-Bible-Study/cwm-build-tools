<?php

declare(strict_types=1);

namespace CWM\BuildTools\Dev;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Checks Joomla language files the way Joomla reads them.
 *
 * Joomla parses a language file with PHP's own parser in raw mode
 * (`LanguageHelper::parseIniFile()`), then turns `\"` into `"` and nothing
 * else. A PHP warning during that parse drops the whole file, so none of its
 * strings load. Its language debug mode (`Language::debugFile()`) adds three
 * line checks: an odd number of quotes, a line that isn't `KEY="value"`, and a
 * reserved word as the key. This runs the same parse and the same checks, plus
 * five mistakes that load cleanly but show wrong: two entries on one line,
 * whose missing line break folds the second into the first value; `_QQ_`,
 * which stopped meaning a quote in Joomla 4; two quotes in a row inside a
 * value; a key set twice; and bytes that aren't UTF-8.
 *
 * Raw mode keeps everything between a value's outer quotes as written, on PHP
 * 8.3 to 8.5 alike, so a line that passes these checks shows as written.
 *
 * Lines split on `\n`, `\r\n` and `\r` only, as Joomla's do. PCRE's `\R`
 * without the `u` flag also matches byte 0x85, which occurs inside many CJK
 * characters in UTF-8, and splitting on it reports errors in files that are
 * fine.
 *
 * Inputs are project-controlled files (trusted, per the build-tools threat
 * model); this only reads, never executes.
 */
final class LanguageIniScanner
{
    /**
     * Path fragments skipped, matched against the path relative to the project.
     *
     * `libraries/` holds copies of other repositories, such as a library
     * submodule that lints its own files, and `tests/` holds fixtures that are
     * broken on purpose. `build/` itself is searched: a package's own language
     * files can live there, as Proclaim's `build/language/` does. Its build
     * output sits under `dist/`.
     *
     * @var list<string>
     */
    public const DEFAULT_SKIP = ['/vendor/', '/node_modules/', '/.git/', '/tests/', '/libraries/', '/dist/'];

    /**
     * Keys Joomla's language debug rejects. PHP's parser reads them as values,
     * so a line using one fails the parse and drops the whole file.
     *
     * @var list<string>
     */
    public const RESERVED_KEYS = ['YES', 'NO', 'NULL', 'FALSE', 'ON', 'OFF', 'NONE', 'TRUE'];

    /**
     * Joomla's line format, from `Language::debugFile()`, matched once `\"` is removed.
     */
    private const LINE_FORMAT = '#^[A-Z][A-Z0-9_:\*\-\.]*\s*=\s*".*"(\s*;.*)?$#';

    /**
     * A `[section]` line, which Joomla ignores.
     */
    private const SECTION = '#^\[[^\]]*\](\s*;.*)?$#';

    /**
     * Find the language files: every `.ini` inside a `language` folder.
     *
     * @param  string        $projectRoot  Directory the roots and skips are relative to.
     * @param  list<string>  $roots        Directories to search; `.` searches the whole project.
     * @param  list<string>  $skip         Path fragments to skip.
     * @param  list<string>  $excludeDirs  Directory names to skip wherever they occur.
     *
     * @return list<string>  Paths relative to the project root, sorted.
     */
    public function files(string $projectRoot, array $roots, array $skip = self::DEFAULT_SKIP, array $excludeDirs = []): array
    {
        $projectRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $pruned      = $this->prunedNames($skip, $excludeDirs);
        $found       = [];
        $seen        = [];

        foreach ($roots as $root) {
            $root     = str_replace('\\', '/', $root);
            $absolute = match (true) {
                \in_array(trim($root, '/'), ['', '.'], true) && !str_starts_with($root, '/') => $projectRoot,
                str_starts_with($root, '/')                                                 => rtrim($root, '/'),
                default                                                                     => $projectRoot . '/' . trim($root, '/'),
            };

            if (!is_dir($absolute)) {
                continue;
            }

            // Skipped folders are never opened, so node_modules costs nothing.
            $filter = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $entry): bool => !$entry->isDir() || !\in_array($entry->getFilename(), $pruned, true)
            );

            foreach (new RecursiveIteratorIterator($filter) as $file) {
                $path = str_replace('\\', '/', $file->getPathname());

                if (!str_ends_with($path, '.ini')) {
                    continue;
                }

                // Relative to the project, so a checkout under a folder named
                // build/ or tests/ is not skipped as a whole.
                $relative = str_starts_with($path, $projectRoot . '/') ? substr($path, \strlen($projectRoot)) : $path;

                if (!str_contains($relative, '/language/') || $this->skipped($relative, $skip, $excludeDirs)) {
                    continue;
                }

                $real = realpath($path);

                if ($real === false || isset($seen[$real])) {
                    continue;
                }

                $seen[$real] = true;
                $found[]     = ltrim($relative, '/');
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Check one language file.
     *
     * @param  string  $path  The file to check.
     *
     * @return list<array{line: int, check: string, message: string, snippet: string}>
     */
    public function check(string $path): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;

        if ($raw === false) {
            return [$this->finding(0, 'read', 'The file cannot be read.', '')];
        }

        $lines    = preg_split('/\r\n|\n|\r/', $raw) ?: [];
        $findings = [];

        // The parse Joomla runs. Only a warning drops the file, as there.
        $warning = null;
        set_error_handler(static function (int $errno, string $message) use (&$warning): bool {
            $warning ??= $message;

            return true;
        }, E_WARNING);

        try {
            $parsed = parse_ini_string($raw, false, INI_SCANNER_RAW);
        } finally {
            restore_error_handler();
        }

        if ($warning !== null || !\is_array($parsed)) {
            $line   = preg_match('/on line (\d+)/', (string) $warning, $match) ? (int) $match[1] : 0;
            $reason = $warning === null ? 'the parse failed' : (string) preg_replace('/ in Unknown on line \d+$/', '', $warning);

            $findings[] = $this->finding(
                $line,
                'file',
                "Joomla can't parse this file, so none of its strings load: {$reason}.",
                trim($lines[$line - 1] ?? '')
            );
        }

        $keys        = [];
        $notUtf8Seen = false;

        foreach ($lines as $index => $line) {
            $number = $index + 1;

            if ($index === 0 && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }

            if (!$notUtf8Seen && !mb_check_encoding($line, 'UTF-8')) {
                $notUtf8Seen = true;
                $findings[]  = $this->finding($number, 'encoding', 'Not valid UTF-8 from this line on. Joomla shows the bytes as they are.', '');
            }

            $text = trim($line);

            if ($text === '' || $text[0] === ';' || preg_match(self::SECTION, $text)) {
                continue;
            }

            $unescaped = str_replace('\"', '', $text);

            // A second KEY=" inside the value: the line break between two
            // entries is missing. Joomla reads the second as part of the first,
            // and an even quote count passes its own debug check.
            if (preg_match('#^[A-Z][A-Z0-9_:\*\-\.]*\s*=\s*"(.*)"#', $unescaped, $match)
                && preg_match('#"\s*([A-Z][A-Z0-9_:\*\-\.]*)\s*=\s*"#', $match[1], $second)) {
                $findings[] = $this->finding($number, 'merged', "{$second[1]} starts inside this value: two KEY=\"value\" entries share the line, so Joomla reads the second as part of the first. Put each on its own line.", $text);

                continue;
            }

            if (substr_count($unescaped, '"') % 2 !== 0) {
                $findings[] = $this->finding($number, 'quotes', 'An odd number of quotes once \" is set aside, so Joomla\'s language debug reports this line. Write a quote inside a value as \".', $text);

                continue;
            }

            if (!preg_match(self::LINE_FORMAT, $unescaped)) {
                $findings[] = $this->finding($number, 'format', 'Not a KEY="value" line, so Joomla\'s language debug reports it. A key is upper case: letters, digits and _ : * - .', $text);

                continue;
            }

            $key = trim(substr($text, 0, (int) strpos($text, '=')));

            if (\in_array($key, self::RESERVED_KEYS, true)) {
                $findings[] = $this->finding($number, 'reserved', "{$key} is a reserved word in INI files: PHP's parser fails on it, so Joomla drops the whole file.", $text);

                continue;
            }

            if (isset($keys[$key])) {
                $findings[] = $this->finding($number, 'duplicate', "{$key} is already set on line {$keys[$key]}. Joomla uses this later value.", $text);
            } else {
                $keys[$key] = $number;
            }

            // The text between the outer quotes, with escaped quotes set aside.
            $value = preg_match('#^[^=]*=\s*"(.*)"(\s*;.*)?$#', $unescaped, $match) ? $match[1] : '';

            if (str_contains($value, '_QQ_')) {
                $findings[] = $this->finding($number, 'qq', '_QQ_ stopped meaning a quote in Joomla 4 and shows as typed. Write \" instead.', $text);
            }

            if (str_contains($value, '""')) {
                $findings[] = $this->finding($number, 'doubled', 'Two quotes in a row inside the value, and Joomla shows both. Write a quote inside a value as \".', $text);
            }
        }

        usort($findings, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

        return $findings;
    }

    /**
     * Find the language files and check each one.
     *
     * @param  string             $projectRoot  Directory the roots and skips are relative to.
     * @param  list<string>       $roots        Directories to search; `.` searches the whole project.
     * @param  list<string>|null  $skip         Path fragments to skip. Defaults to self::DEFAULT_SKIP.
     * @param  list<string>       $excludeDirs  Directory names to skip wherever they occur.
     *
     * @return array{files: list<string>, findings: list<array{file: string, line: int, check: string, message: string, snippet: string}>}
     */
    public function scan(string $projectRoot, array $roots, ?array $skip = null, array $excludeDirs = []): array
    {
        $files    = $this->files($projectRoot, $roots, $skip ?? self::DEFAULT_SKIP, $excludeDirs);
        $findings = [];

        foreach ($files as $file) {
            $absolute = str_starts_with($file, '/') ? $file : rtrim($projectRoot, '/') . '/' . $file;

            foreach ($this->check($absolute) as $finding) {
                $findings[] = ['file' => $file] + $finding;
            }
        }

        return ['files' => $files, 'findings' => $findings];
    }

    /**
     * Directory names never opened: each single-folder skip fragment, and each excluded name.
     *
     * @param  list<string>  $skip         Path fragments to skip.
     * @param  list<string>  $excludeDirs  Directory names to skip.
     *
     * @return list<string>
     */
    private function prunedNames(array $skip, array $excludeDirs): array
    {
        $names = [];

        foreach ($skip as $fragment) {
            if (preg_match('#^/([^/]+)/$#', $fragment, $match)) {
                $names[] = $match[1];
            }
        }

        foreach ($excludeDirs as $dir) {
            $names[] = trim($dir, '/');
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether a project-relative path falls under a skip fragment or an excluded folder.
     *
     * @param  string        $relative     Path relative to the project, with a leading slash.
     * @param  list<string>  $skip         Path fragments to skip.
     * @param  list<string>  $excludeDirs  Directory names to skip.
     */
    private function skipped(string $relative, array $skip, array $excludeDirs): bool
    {
        foreach ($skip as $fragment) {
            if (str_contains($relative, $fragment)) {
                return true;
            }
        }

        foreach ($excludeDirs as $dir) {
            if (str_contains($relative, '/' . trim($dir, '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{line: int, check: string, message: string, snippet: string}
     */
    private function finding(int $line, string $check, string $message, string $snippet): array
    {
        return ['line' => $line, 'check' => $check, 'message' => $message, 'snippet' => $snippet];
    }
}
