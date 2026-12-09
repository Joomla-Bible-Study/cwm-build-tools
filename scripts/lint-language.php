<?php

declare(strict_types=1);

/**
 * Check the project's language .ini files the way Joomla reads them, and exit
 * non-zero on any finding so CI can gate on it.
 */

require_once __DIR__ . '/../src/Dev/LanguageIniScanner.php';

use CWM\BuildTools\Dev\LanguageIniScanner;

$projectRoot = getcwd() ?: '.';

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    echo <<<CWM_HELP
cwm-lint-language — check language .ini files the way Joomla reads them.

WHAT IT DOES
  Parses every language file the way Joomla does and reports file:line for
  each line Joomla would show wrong, or that its language debug mode reports.

  Joomla reads a language file with PHP's own parser in raw mode, then turns
  \\" into " and nothing else. A warning during that parse drops the whole
  file, so none of its strings load. The checks:

    file       The file doesn't parse, so none of its strings load.
    encoding   Bytes that aren't UTF-8.
    quotes     An odd number of quotes once \\" is set aside.
    format     Not a KEY="value" line. A key is upper case.
    reserved   YES, NO, NULL, FALSE, ON, OFF, NONE or TRUE as a key.
    merged     Two KEY="value" entries on one line. Joomla reads the second
               as part of the first value.
    qq         _QQ_, which stopped meaning a quote in Joomla 4 and shows as
               typed.
    doubled    Two quotes in a row inside a value; Joomla shows both.
    duplicate  A key set twice in one file; Joomla uses the later value.

  The first five are what Joomla's language debug mode reports. To put a quote
  inside a value, write \\".

PREREQUISITES
  None. It searches the whole project for .ini files inside a folder named
  language, and fails if it finds none.

USAGE
  composer lint:language                # check, exit 1 on findings
  composer lint:language -- --warn      # report but always exit 0
  composer lint:language -- admin/      # check one subtree

OPTIONS
  -w, --warn         Report findings but exit 0 (don't fail CI yet).
  <path>             Search this directory instead of the configured paths.

CONFIGURATION
  lint.languagePaths[]  Directories to search. Defaults to the whole project.
  lint.skip[]           Extra path fragments to skip, on top of vendor/,
                        node_modules/, .git/, tests/, libraries/ and dist/.
  lint.excludeDirs[]    Folder names to skip wherever they occur. Name a git
                        submodule here: its repository checks its own files.

  libraries/ is skipped by default because it holds copies of other
  repositories, such as a library submodule. build/ is searched, since a
  package can keep its own language files there; build output is under dist/.

RELATED
  composer lint:comments       # issue numbers in code comments
  cwm-sync-languages           # writes the translations this checks

EXIT CODE
  0  no findings (or --warn)
  1  one or more findings, or no language files found

CWM_HELP;

    exit(0);
}

$warnOnly  = false;
$scanRoots = [];
$args      = array_slice($argv, 1);

foreach ($args as $arg) {
    if ($arg === '-w' || $arg === '--warn') {
        $warnOnly = true;

        continue;
    }

    if (!str_starts_with($arg, '-')) {
        $scanRoots[] = $arg;
    }
}

/**
 * Read a dotted key out of the project's cwm-build.config.json.
 *
 * @return mixed The value, or null when the file or the key is absent.
 */
$readConfig = static function (string $dotted) use ($projectRoot) {
    $file = $projectRoot . '/cwm-build.config.json';

    if (!is_file($file)) {
        return null;
    }

    $config = json_decode((string) file_get_contents($file), true);

    if (!is_array($config)) {
        return null;
    }

    $value = $config;

    foreach (explode('.', $dotted) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return null;
        }

        $value = $value[$key];
    }

    return $value;
};

/**
 * A config list of strings, or an empty list.
 *
 * @return list<string>
 */
$readList = static function (string $dotted) use ($readConfig): array {
    $value = $readConfig($dotted);

    return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
};

$skip        = array_merge(LanguageIniScanner::DEFAULT_SKIP, $readList('lint.skip'));
$excludeDirs = $readList('lint.excludeDirs');

if ($scanRoots === []) {
    $scanRoots = $readList('lint.languagePaths') ?: ['.'];
}

foreach ($scanRoots as $root) {
    $absolute = str_starts_with($root, '/') ? $root : $projectRoot . '/' . $root;

    if (!is_dir($absolute)) {
        fwrite(STDERR, "Path not found: {$root}\n");

        exit(1);
    }
}

$result = (new LanguageIniScanner())->scan($projectRoot, $scanRoots, $skip, $excludeDirs);
$where  = $scanRoots === ['.'] ? 'the project' : implode(', ', $scanRoots);

// Reporting "no findings" for files that were never opened is the failure
// mode a linter must not have, so finding none is an error, --warn or not.
if ($result['files'] === []) {
    fwrite(STDERR, "No language files found in {$where}: no .ini file inside a folder named language.\n");
    fwrite(STDERR, "  Set lint.languagePaths[] in cwm-build.config.json, or pass a path.\n");

    exit(1);
}

echo 'Checked ' . count($result['files']) . " language files in {$where}.\n";

if ($result['findings'] === []) {
    echo "No problems found.\n";

    exit(0);
}

$counts = [];

foreach ($result['findings'] as $finding) {
    $counts[$finding['check']] = ($counts[$finding['check']] ?? 0) + 1;
}

echo 'Problems found (' . count($result['findings']) . "):\n\n";

foreach ($result['findings'] as $finding) {
    echo "  {$finding['file']}:{$finding['line']}  [{$finding['check']}] {$finding['message']}\n";

    if ($finding['snippet'] !== '') {
        echo '      ' . (mb_strlen($finding['snippet']) > 96 ? mb_substr($finding['snippet'], 0, 96) . '…' : $finding['snippet']) . "\n";
    }
}

ksort($counts);
echo "\n" . implode(', ', array_map(static fn (string $check, int $n): string => "{$n} {$check}", array_keys($counts), $counts)) . "\n";

exit($warnOnly ? 0 : 1);
