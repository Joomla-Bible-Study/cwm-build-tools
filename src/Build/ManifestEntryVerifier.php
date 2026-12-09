<?php

declare(strict_types=1);

namespace CWM\BuildTools\Build;

use ZipArchive;

/**
 * Checks that every file and folder an extension zip's manifest lists is in the zip.
 *
 * Joomla's installer copies each listed entry and aborts the whole install on
 * the first one missing (`Installer::copyFiles()`), so a build that drops a
 * listed file produces a zip that installs nowhere. Nothing else notices until
 * an install runs.
 *
 * The paths resolve the way Joomla 6.2's installer resolves them:
 *
 *   - The manifest is the first XML whose root is `<extension>`, at the zip's
 *     root before one folder down (`Installer::findManifest()`). Its folder is
 *     the package root.
 *   - `<files>`, `<media>` and `<languages>` take their `folder` attribute only
 *     when that folder exists, and fall back to the package root otherwise
 *     (`parseFiles()`, `parseMedia()`, `parseLanguages()`).
 *   - A package's `<files folder>` is appended without that fallback
 *     (`PackageAdapter`).
 *   - A `<folder>` child is a folder, and any other child a file.
 *   - A language file is copied only when the site has that language, so a
 *     missing one breaks the install only on those sites. It is reported with
 *     its tag.
 *
 * SQL files named under `<install>`, `<uninstall>` and `<update>` are not
 * checked. Their paths resolve against the folder the files were copied to,
 * which differs by extension type, and the folder holding them is normally
 * listed in `<files>` anyway.
 *
 * Inputs are project-controlled build outputs (trusted, per the build-tools
 * threat model); the zip is only read, never extracted.
 */
final class ManifestEntryVerifier
{
    /**
     * Check one zip.
     *
     * @param  string  $zipPath  The zip to check.
     *
     * @return array{manifest: ?string, type: ?string, checked: int, missing: list<array{entry: string, kind: string, section: string, tag: ?string, folderMissing: ?string}>, errors: list<string>}
     */
    public function verify(string $zipPath): array
    {
        $result = ['manifest' => null, 'type' => null, 'checked' => 0, 'missing' => [], 'errors' => []];
        $zip    = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            $result['errors'][] = 'The zip cannot be opened.';

            return $result;
        }

        try {
            $entries = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);

                if ($name !== false) {
                    $entries[] = $name;
                }
            }

            [$manifestEntry, $xml, $errors] = $this->findManifest($zip, $entries);
            $result['errors'] = $errors;

            if ($manifestEntry === null || $xml === null) {
                return $result;
            }

            $base               = \dirname($manifestEntry) === '.' ? '' : \dirname($manifestEntry);
            $result['manifest'] = $manifestEntry;
            $result['type']     = (string) $xml['type'];

            // A folder entry such as `admin/` is a folder, not a file: Joomla
            // extracts it as an empty folder, which copies fine.
            $files = [];
            $dirs  = [];

            foreach ($entries as $entry) {
                $name = $this->normalise($entry);

                if (str_ends_with($entry, '/')) {
                    $dirs[$name] = true;
                } else {
                    $files[$name] = true;
                }
            }

            $dirs += $this->folders(array_keys($files));

            foreach ($this->expected($xml, $base, $files, $dirs) as $item) {
                $result['checked']++;

                $present = $item['kind'] === 'folder' ? isset($dirs[$item['entry']]) : isset($files[$item['entry']]);

                if (!$present) {
                    $result['missing'][] = $item;
                }
            }
        } finally {
            $zip->close();
        }

        return $result;
    }

    /**
     * Check one zip, and throw when its manifest lists anything the zip lacks.
     *
     * @param  string  $zipPath  The zip to check.
     * @param  string  $label    The zip's name in the message.
     *
     * @return int  How many listed entries were checked.
     *
     * @throws \RuntimeException  When the zip has no manifest, or lacks a listed entry.
     */
    public function assertComplete(string $zipPath, string $label): int
    {
        $result   = $this->verify($zipPath);
        $problems = $result['errors'];

        foreach ($result['missing'] as $item) {
            $problems[] = $item['entry'] . ($item['kind'] === 'folder' ? '/' : '')
                . ', listed in <' . $item['section'] . '>'
                . ($item['tag'] !== null ? ", installed only where {$item['tag']} is" : '')
                . ($item['folderMissing'] !== null ? "; its folder {$item['folderMissing']}/ isn't in the zip, so Joomla looks in the root" : '');
        }

        if ($problems !== []) {
            $what = $result['manifest'] === null
                ? 'it has no installation manifest'
                : "its manifest ({$result['manifest']}) lists entries the zip lacks, so Joomla's installer would abort";

            throw new \RuntimeException("$label: $what:\n  - " . implode("\n  - ", $problems));
        }

        return $result['checked'];
    }

    /**
     * The installation manifest, chosen as Joomla chooses it.
     *
     * More than one `<extension>` XML at the root is reported. Joomla would
     * take the first in name order, which is rarely what the build meant.
     *
     * @param  list<string>  $entries  The zip's entry names.
     *
     * @return array{0: ?string, 1: ?\SimpleXMLElement, 2: list<string>}
     */
    private function findManifest(ZipArchive $zip, array $entries): array
    {
        $root    = [];
        $nested  = [];

        foreach ($entries as $entry) {
            $name = $this->normalise($entry);

            if (!str_ends_with(strtolower($name), '.xml')) {
                continue;
            }

            $depth = substr_count($name, '/');

            if ($depth === 0) {
                $root[] = $entry;
            } elseif ($depth === 1) {
                $nested[] = $entry;
            }
        }

        sort($root);
        sort($nested);

        $rootManifests = [];
        $chosen        = null;

        foreach ([...$root, ...$nested] as $entry) {
            $xml = $this->loadXml((string) $zip->getFromName($entry));

            if ($xml === null || $xml->getName() !== 'extension') {
                continue;
            }

            if (\in_array($entry, $root, true)) {
                $rootManifests[] = $entry;
            }

            $chosen ??= [$this->normalise($entry), $xml];
        }

        if ($chosen === null) {
            return [null, null, ['No installation manifest: no XML whose root is <extension> at the zip\'s root or one folder down. Joomla cannot install this zip.']];
        }

        $errors = \count($rootManifests) > 1
            ? ['More than one installation manifest at the zip\'s root: ' . implode(', ', $rootManifests) . '. Joomla uses ' . $rootManifests[0] . '.']
            : [];

        return [$chosen[0], $chosen[1], $errors];
    }

    /**
     * Every entry the manifest lists, with the path Joomla copies it from.
     *
     * @param  array<string, true>  $files  The zip's entries, normalised.
     * @param  array<string, true>  $dirs   Every folder an entry sits in.
     *
     * @return list<array{entry: string, kind: string, section: string, tag: ?string, folderMissing: ?string}>
     */
    private function expected(\SimpleXMLElement $xml, string $base, array $files, array $dirs): array
    {
        $items = [];

        $script = trim((string) $xml->scriptfile);

        if ($script !== '') {
            $items[] = $this->item($base, $script, 'file', 'scriptfile', null, null);
        }

        $isPackage = (string) $xml['type'] === 'package';

        // A package's child zips: its folder attribute is appended as given.
        if ($isPackage) {
            foreach ($xml->files as $element) {
                $source = $this->join($base, trim((string) $element['folder']));

                foreach ($element->children() as $child) {
                    $items[] = $this->item($source, (string) $child, $child->getName() === 'folder' ? 'folder' : 'file', 'files', null, null);
                }
            }
        }

        $sections = $isPackage ? ['languages' => $xml->languages] : [
            'files'                    => $xml->files,
            'administration/files'     => $xml->administration->files,
            'api/files'                => $xml->api->files,
            'media'                    => $xml->media,
            'fileset/files'            => $xml->fileset->files,
            'languages'                => $xml->languages,
            'administration/languages' => $xml->administration->languages,
            'api/languages'            => $xml->api->languages,
        ];

        foreach ($sections as $section => $elements) {
            foreach ($elements ?? [] as $element) {
                $folder        = trim((string) $element['folder']);
                $source        = $this->source($base, $folder, $files, $dirs);
                $folderMissing = $folder !== '' && $source === $base ? $this->join($base, $folder) : null;

                foreach ($element->children() as $child) {
                    $kind = $child->getName() === 'folder' ? 'folder' : 'file';
                    $tag  = str_ends_with($section, 'languages') && trim((string) $child['tag']) !== '' ? trim((string) $child['tag']) : null;

                    $items[] = $this->item($source, (string) $child, $kind, $section, $tag, $folderMissing);
                }
            }
        }

        return $items;
    }

    /**
     * The folder a section copies from: its `folder` attribute when that exists, else the package root.
     *
     * @param  array<string, true>  $files  The zip's entries, normalised.
     * @param  array<string, true>  $dirs   Every folder an entry sits in.
     */
    private function source(string $base, string $folder, array $files, array $dirs): string
    {
        if ($folder === '') {
            return $base;
        }

        $path = $this->join($base, $folder);

        return isset($dirs[$path]) || isset($files[$path]) ? $path : $base;
    }

    /**
     * One listed entry. `folderMissing` names the section's `folder` when the
     * zip lacks it, so Joomla looked in the package root instead.
     *
     * @return array{entry: string, kind: string, section: string, tag: ?string, folderMissing: ?string}
     */
    private function item(string $source, string $child, string $kind, string $section, ?string $tag, ?string $folderMissing): array
    {
        return ['entry' => $this->join($source, trim($child)), 'kind' => $kind, 'section' => $section, 'tag' => $tag, 'folderMissing' => $folderMissing];
    }

    /**
     * Every folder that holds an entry, including the entry's own when it is a folder entry.
     *
     * @param  list<string>  $files  The zip's entries, normalised.
     *
     * @return array<string, true>
     */
    private function folders(array $files): array
    {
        $dirs = [];

        foreach ($files as $file) {
            $parts = explode('/', $file);
            array_pop($parts);
            $path = '';

            foreach ($parts as $part) {
                $path        = $path === '' ? $part : $path . '/' . $part;
                $dirs[$path] = true;
            }
        }

        return $dirs;
    }

    /**
     * Join two zip paths, dropping empty and `.` parts.
     */
    private function join(string $base, string $path): string
    {
        return $this->normalise($base === '' ? $path : $base . '/' . $path);
    }

    /**
     * A zip path with forward slashes, no `./` parts, and no leading or trailing slash.
     */
    private function normalise(string $path): string
    {
        $parts = array_filter(explode('/', str_replace('\\', '/', $path)), static fn (string $part): bool => $part !== '' && $part !== '.');

        return implode('/', $parts);
    }

    /**
     * Parse XML without network access, or null when it isn't XML.
     */
    private function loadXml(string $contents): ?\SimpleXMLElement
    {
        if ($contents === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($contents, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $xml === false ? null : $xml;
    }
}
