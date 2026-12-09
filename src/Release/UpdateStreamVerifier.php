<?php

declare(strict_types=1);

namespace CWM\BuildTools\Release;

use DOMDocument;
use DOMXPath;

/**
 * Checks that a published update stream can actually reach sites.
 *
 * Everything else in the release pipeline runs before publish and therefore
 * cannot see what the stream serves afterwards. The failure this catches is
 * silent by construction: valid XML, a clean release, and some population of
 * sites simply never sees an update again. Null ARS environments mis-shipped
 * three Proclaim releases that way — published fine, offered to nobody.
 *
 * ## Parsing is separate from fetching
 *
 * {@see entriesFor()} takes XML and returns rows; {@see findings()} takes rows
 * and returns problems. Neither touches the network, so both are tested against
 * committed fixture feeds — including feeds that are *wrong*, which is the only
 * way to know the assertions can fail. Fetching lives in the CLI.
 *
 * ## Project-specific assertions belong to the project
 *
 * A feed can carry entries that only one extension cares about. Proclaim serves
 * a legacy `com_proclaim` entry for sites installed before it shipped a package,
 * and requires it to sort *before* the package entry of the same version,
 * because Joomla keeps a single `$latest` per feed and replaces it only on a
 * strictly greater version — so at equal versions the first block parsed wins.
 *
 * That is one extension's migration history, and it does not belong in an
 * extension-agnostic build tool. So `entriesFor()` returns the parsed rows,
 * in document order with their positions, and a project asserts whatever else
 * it needs on top rather than forking the fetcher to get at them.
 *
 * Feeds are semi-trusted (TLS), and parsed with the default libxml options —
 * external entities are disabled by default on libxml ≥ 2.9, and nothing here
 * passes `LIBXML_NOENT` or `LIBXML_DTDLOAD`.
 */
final class UpdateStreamVerifier
{
    /**
     * `<client>` values Joomla reads as client 0, where packages are installed.
     *
     * ExtensionAdapter accepts a client name or number. Without the element,
     * client_id stays 1 (administrator), so a package entry needs one of these.
     */
    public const PACKAGE_CLIENTS = ['site', '0'];

    /**
     * The element a package installs as, from its `<packagename>`.
     *
     * Derived as PackageAdapter::getElement() does: `pkg_` plus the name
     * filtered as InputFilter's `cmd`, which keeps letters, digits, `_`, `.`
     * and `-` and drops leading dots.
     */
    public static function packageElement(string $packageName): string
    {
        return 'pkg_' . ltrim((string) preg_replace('/[^A-Z0-9_.-]/i', '', $packageName), '.');
    }

    /**
     * The element of the package a manifest describes.
     *
     * Read from the manifest, like {@see streamUrlFromManifest()}, so the check
     * follows the package that ships rather than a value configured beside it.
     *
     * @return string|null Null when the file is unreadable, is not a package
     *                     manifest, or names no package.
     */
    public static function packageElementFromManifest(string $manifestPath): ?string
    {
        if (!is_file($manifestPath)) {
            return null;
        }

        $doc = new DOMDocument();

        if (!@$doc->load($manifestPath)) {
            return null;
        }

        $xpath = new DOMXPath($doc);
        $root  = $xpath->query('/extension')?->item(0);

        if (!$root instanceof \DOMElement || $root->getAttribute('type') !== 'package') {
            return null;
        }

        $name = $xpath->query('packagename', $root)?->item(0);

        if ($name === null || self::packageElement($name->textContent) === 'pkg_') {
            return null;
        }

        return self::packageElement($name->textContent);
    }

    /**
     * Whether an entry is offered to the package as Joomla installs it.
     *
     * Joomla links an entry to the installed extension with the same element,
     * type, client and folder (Updater::getUpdateObjectsForSite()), comparing
     * the text exactly as served: ExtensionAdapter appends it untrimmed. So the
     * served values are compared as they are, and a stray space fails here as
     * it fails on every site.
     *
     * @param  array{served: array{element: string, type: string, client: ?string, folder: ?string}} $entry
     */
    public static function servesPackage(array $entry, string $packageElement): bool
    {
        $served = $entry['served'];

        return $served['element'] === $packageElement
            && $served['type'] === 'package'
            && \in_array($served['client'], self::PACKAGE_CLIENTS, true)
            && ($served['folder'] === null || $served['folder'] === '');
    }

    /**
     * The update-server URL declared by a package manifest.
     *
     * Read from the manifest rather than configured separately, so a manifest
     * pointing at the wrong stream is caught by the same check — that is a real
     * failure mode, and a separately configured URL would verify a stream the
     * shipped package never consults.
     *
     * @return string|null Null when the file is unreadable, unparseable, or
     *                     declares no update server at all — which means the
     *                     package cannot self-update.
     */
    public static function streamUrlFromManifest(string $manifestPath): ?string
    {
        if (!is_file($manifestPath)) {
            return null;
        }

        $doc = new DOMDocument();

        if (!@$doc->load($manifestPath)) {
            return null;
        }

        $node = (new DOMXPath($doc))->query('/extension/updateservers/server')?->item(0);

        if ($node === null) {
            return null;
        }

        $url = trim($node->textContent);

        return $url === '' ? null : $url;
    }

    /**
     * Every `<update>` entry in the feed carrying this exact version.
     *
     * `position` is the entry's 1-based index across the whole feed, in document
     * order. It is kept because document order is what decides a tie between two
     * entries at the same version, so a project asserting on ordering needs it
     * and cannot recover it afterwards.
     *
     * `element` and `type` are trimmed, for display and for project assertions.
     * `served` holds the identity Joomla matches on exactly as served, untrimmed,
     * with `client` and `folder` null when the entry has no such element.
     *
     * @return list<array{element: string, type: string, version: string, position: int, php_minimum: string, targetplatform: string, served: array{element: string, type: string, client: ?string, folder: ?string}}>
     */
    public static function entriesFor(string $xml, string $version): array
    {
        $doc = new DOMDocument();

        if ($xml === '' || !@$doc->loadXML($xml)) {
            return [];
        }

        $xpath    = new DOMXPath($doc);
        $matching = [];
        $position = 0;

        foreach ($xpath->query('//update') ?: [] as $update) {
            $position++;
            $versionNode = $xpath->query('version', $update)?->item(0);

            if ($versionNode === null || trim($versionNode->textContent) !== $version) {
                continue;
            }

            $platformNode = $xpath->query('targetplatform', $update)?->item(0);

            $matching[] = [
                'element'        => self::text($xpath, $update, 'element'),
                'type'           => self::text($xpath, $update, 'type'),
                'version'        => $version,
                'position'       => $position,
                'php_minimum'    => self::text($xpath, $update, 'php_minimum'),
                'targetplatform' => $platformNode === null ? '' : trim($platformNode->getAttribute('version')),
                'served'         => [
                    'element' => self::raw($xpath, $update, 'element') ?? '',
                    'type'    => self::raw($xpath, $update, 'type') ?? '',
                    'client'  => self::raw($xpath, $update, 'client'),
                    'folder'  => self::raw($xpath, $update, 'folder'),
                ],
            ];
        }

        return $matching;
    }

    /**
     * Generic problems with a released version's entries.
     *
     * Three assertions, each of which fails silently in production if broken:
     *
     *   - an entry exists at all. Without one the release is published and no
     *     site is ever offered it, which no pre-publish check can see;
     *   - `php_minimum` is present. Joomla filters entries by it, and an absent
     *     value is not "any version" on every code path;
     *   - `targetplatform` is present. Same shape — the entry is served and
     *     matches nobody.
     *
     * Given the package's element, a fourth: at least one entry is for that
     * package as sites have it installed ({@see servesPackage()}). One, not
     * all: Proclaim serves a legacy component entry before its package entry
     * at the same version, on purpose.
     *
     * @param  list<array{element: string, type: string, version: string, position: int, php_minimum: string, targetplatform: string, served: array{element: string, type: string, client: ?string, folder: ?string}}>  $entries
     * @param  string|null  $packageElement  The package's element, such as pkg_proclaim; null skips the check.
     *
     * @return list<array{level: string, message: string}> Empty when the feed is sound.
     */
    public static function findings(array $entries, string $version, ?string $packageElement = null): array
    {
        if ($entries === []) {
            return [[
                'level'   => 'fail',
                'message' => "No <update> entry at version {$version}. The release is published and no site will be offered it. "
                    . 'ARS serves an item only when the item, its release, its category and the update stream are all '
                    . 'published, and the item is on this stream: check those before waiting for ARS to catch up.',
            ]];
        }

        $findings = [];

        foreach ($entries as $entry) {
            $name = $entry['element'] === '' ? '(no element)' : $entry['element'];

            if ($entry['php_minimum'] === '') {
                $findings[] = [
                    'level'   => 'fail',
                    'message' => "Entry '{$name}' at {$version} has no <php_minimum>. Joomla filters on it, and an absent value is not 'any version' everywhere.",
                ];
            }

            if ($entry['targetplatform'] === '') {
                $findings[] = [
                    'level'   => 'fail',
                    'message' => "Entry '{$name}' at {$version} has no <targetplatform version=\"...\">. It will be served and match no site.",
                ];
            }
        }

        if ($packageElement !== null) {
            $matches = array_filter($entries, static fn (array $entry): bool => self::servesPackage($entry, $packageElement));

            if ($matches === []) {
                $findings[] = [
                    'level'   => 'fail',
                    'message' => "No entry at {$version} is for {$packageElement} as sites install it: element "
                        . "'{$packageElement}', type 'package', client 'site', no folder. Joomla offers an entry only to "
                        . 'the extension it names, so no site running the package will be offered this release. Served: '
                        . implode('; ', array_map(self::describeServed(...), $entries)) . '.',
                ];
            }
        }

        return $findings;
    }

    /**
     * An entry's identity as served, quoted so a stray character shows.
     *
     * @param  array{position: int, served: array{element: string, type: string, client: ?string, folder: ?string}} $entry
     */
    public static function describeServed(array $entry): string
    {
        $served = $entry['served'];

        return \sprintf(
            "#%d element '%s', type '%s', %s%s",
            $entry['position'],
            $served['element'],
            $served['type'],
            $served['client'] === null ? 'no client' : "client '{$served['client']}'",
            $served['folder'] === null || $served['folder'] === '' ? '' : ", folder '{$served['folder']}'"
        );
    }

    /** Text of a child element exactly as served, or null when absent. */
    private static function raw(DOMXPath $xpath, \DOMNode $context, string $child): ?string
    {
        $node = $xpath->query($child, $context)?->item(0);

        return $node === null ? null : $node->textContent;
    }

    /** Trimmed text of a child element, or '' when absent. */
    private static function text(DOMXPath $xpath, \DOMNode $context, string $child): string
    {
        $node = $xpath->query($child, $context)?->item(0);

        return $node === null ? '' : trim($node->textContent);
    }
}
