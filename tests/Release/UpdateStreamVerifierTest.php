<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Release;

use CWM\BuildTools\Release\UpdateStreamVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Parsing and assertion, against committed feeds — including wrong ones.
 *
 * A post-publish check that has only ever been run against a healthy
 * production stream is a check nobody knows can fail. The fixtures here include
 * a feed missing the metadata Joomla filters on, which is the exact shape that
 * shipped three Proclaim releases to nobody.
 */
final class UpdateStreamVerifierTest extends TestCase
{
    private function feed(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/updates/' . $name);
    }

    #[Test]
    public function finds_the_entry_for_the_released_version(): void
    {
        $entries = UpdateStreamVerifier::entriesFor($this->feed('sound.xml'), '1.3.0');

        self::assertCount(1, $entries);
        self::assertSame('pkg_example', $entries[0]['element']);
        self::assertSame('8.1', $entries[0]['php_minimum']);
        self::assertSame('5\\.[0-9]+', $entries[0]['targetplatform']);
    }

    #[Test]
    public function a_sound_feed_yields_no_findings(): void
    {
        $entries = UpdateStreamVerifier::entriesFor($this->feed('sound.xml'), '1.3.0');

        self::assertSame([], UpdateStreamVerifier::findings($entries, '1.3.0'));
    }

    #[Test]
    public function a_version_with_no_entry_is_the_headline_failure(): void
    {
        // Published, and offered to nobody. No pre-publish check can see this.
        $entries = UpdateStreamVerifier::entriesFor($this->feed('sound.xml'), '9.9.9');

        self::assertSame([], $entries);

        $findings = UpdateStreamVerifier::findings($entries, '9.9.9');

        self::assertCount(1, $findings);
        self::assertSame('fail', $findings[0]['level']);
        self::assertStringContainsString('no site will be offered it', $findings[0]['message']);
    }

    #[Test]
    public function a_missing_entry_names_what_to_check(): void
    {
        // An unpublished category emptied cwmconnect 2.0.0's stream, and the
        // advice was to wait for ARS, which was never going to catch up.
        $message = UpdateStreamVerifier::findings([], '2.0.0')[0]['message'];

        foreach (['its release, its category and the update stream are all', 'published', 'on this stream'] as $part) {
            self::assertStringContainsString($part, $message);
        }
    }

    #[Test]
    public function missing_php_minimum_and_targetplatform_are_both_reported(): void
    {
        // The null-ARS-environment shape: the entry exists, the release looks
        // clean, and Joomla filters it out at every site.
        $entries  = UpdateStreamVerifier::entriesFor($this->feed('missing-metadata.xml'), '1.3.0');
        $findings = UpdateStreamVerifier::findings($entries, '1.3.0');

        self::assertCount(2, $findings);
        self::assertStringContainsString('php_minimum', $findings[0]['message']);
        self::assertStringContainsString('targetplatform', $findings[1]['message']);
    }

    #[Test]
    public function entries_keep_their_document_position(): void
    {
        /*
         * Document order decides a tie: Joomla keeps a single $latest per feed
         * and replaces it only on a strictly greater version, so at equal
         * versions the first block parsed wins. A project asserting on ordering
         * cannot recover the position afterwards, so it is returned.
         */
        $entries = UpdateStreamVerifier::entriesFor($this->feed('two-entries.xml'), '1.3.0');

        self::assertSame(['com_example', 'pkg_example'], array_column($entries, 'element'));
        self::assertSame([1, 2], array_column($entries, 'position'));
    }

    #[Test]
    public function two_entries_at_one_version_are_not_themselves_a_problem(): void
    {
        // Whether a second entry is expected is the project's business, not
        // this class's. Reporting it generically would fail every Proclaim
        // release, which serves a legacy component entry on purpose.
        $entries = UpdateStreamVerifier::entriesFor($this->feed('two-entries.xml'), '1.3.0');

        self::assertSame([], UpdateStreamVerifier::findings($entries, '1.3.0'));
    }

    #[Test]
    public function unparseable_xml_yields_no_entries_rather_than_an_error(): void
    {
        // An ARS error page is HTML, not XML. The caller reports "no entry",
        // which is the true statement about what sites will be offered.
        self::assertSame([], UpdateStreamVerifier::entriesFor('<html>500</html>', '1.3.0'));
        self::assertSame([], UpdateStreamVerifier::entriesFor('', '1.3.0'));
    }

    #[Test]
    public function reads_the_stream_url_from_the_package_manifest(): void
    {
        // From the manifest, not from separate config: a manifest pointing at
        // the wrong stream is a real failure, and a separately configured URL
        // would verify a stream the shipped package never consults.
        self::assertSame(
            'https://example.test/updates.xml',
            UpdateStreamVerifier::streamUrlFromManifest(__DIR__ . '/../fixtures/updates/manifest-with-server.xml')
        );
    }

    #[Test]
    public function a_manifest_with_no_update_server_reads_as_null(): void
    {
        self::assertNull(
            UpdateStreamVerifier::streamUrlFromManifest(__DIR__ . '/../fixtures/updates/manifest-no-server.xml')
        );
        self::assertNull(UpdateStreamVerifier::streamUrlFromManifest(__DIR__ . '/../fixtures/updates/nope.xml'));
    }

    #[Test]
    public function the_package_element_is_derived_as_joomla_derives_it(): void
    {
        // PackageAdapter::getElement(): pkg_ plus the name filtered as cmd.
        self::assertSame('pkg_example', UpdateStreamVerifier::packageElement('example'));
        self::assertSame('pkg_example', UpdateStreamVerifier::packageElement(' ex ample '));
        self::assertSame('pkg_hidden', UpdateStreamVerifier::packageElement('.hidden'));
        self::assertSame('pkg_proclaim', UpdateStreamVerifier::packageElement('pro/claim!'));
    }

    #[Test]
    public function only_a_package_manifest_with_a_name_gives_a_package_element(): void
    {
        $dir = __DIR__ . '/../fixtures/updates/';

        self::assertSame('pkg_example', UpdateStreamVerifier::packageElementFromManifest($dir . 'package-manifest.xml'));
        self::assertNull(UpdateStreamVerifier::packageElementFromManifest($dir . 'component-manifest.xml'));
        self::assertNull(UpdateStreamVerifier::packageElementFromManifest($dir . 'manifest-with-server.xml'), 'No <packagename>.');
        self::assertNull(UpdateStreamVerifier::packageElementFromManifest($dir . 'no-such-manifest.xml'));
    }

    #[Test]
    public function entries_keep_their_identity_as_served(): void
    {
        // Joomla matches the text untrimmed, so the check needs it untrimmed.
        $entry = UpdateStreamVerifier::entriesFor($this->feed('identity-trailing-space.xml'), '1.3.0')[0];

        self::assertSame('pkg_example', $entry['element'], 'The display value is trimmed.');
        self::assertSame('pkg_example ', $entry['served']['element']);
        self::assertSame('site', $entry['served']['client']);
        self::assertNull($entry['served']['folder']);

        $entry = UpdateStreamVerifier::entriesFor($this->feed('identity-no-client.xml'), '1.3.0')[0];

        self::assertNull($entry['served']['client'], 'An absent <client> is not an empty one.');
    }

    /**
     * Feeds that are sound in every other way and offer the release to no site
     * running pkg_example.
     *
     * @return array<string, array{string}>
     */
    public static function feedsForAnotherExtension(): array
    {
        return [
            'the old component identity'      => ['identity-old-component.xml'],
            'a package entry for the admin'   => ['identity-admin-client.xml'],
            'a package entry with no client'  => ['identity-no-client.xml'],
            'a stray character in the element' => ['identity-stray-element.xml'],
            'a trailing space in the element' => ['identity-trailing-space.xml'],
            'a package entry with a folder'   => ['identity-with-folder.xml'],
        ];
    }

    #[Test]
    #[DataProvider('feedsForAnotherExtension')]
    public function a_feed_that_serves_another_extension_fails(string $fixture): void
    {
        $entries  = UpdateStreamVerifier::entriesFor($this->feed($fixture), '1.3.0');
        $findings = UpdateStreamVerifier::findings($entries, '1.3.0', 'pkg_example');

        self::assertCount(1, $findings, 'Only the identity is wrong in these feeds.');
        self::assertSame('fail', $findings[0]['level']);
        self::assertStringContainsString('no site running the package will be offered this release', $findings[0]['message']);
    }

    #[Test]
    public function the_failure_quotes_what_was_served(): void
    {
        $entries  = UpdateStreamVerifier::entriesFor($this->feed('identity-stray-element.xml'), '1.3.0');
        $findings = UpdateStreamVerifier::findings($entries, '1.3.0', 'pkg_example');

        self::assertStringContainsString("#1 element ' │ pkg_example', type 'package', client 'site'", $findings[0]['message']);
    }

    #[Test]
    public function a_legacy_entry_before_the_package_entry_passes(): void
    {
        // Proclaim's shape: com_proclaim first, then pkg_proclaim, at one version.
        // The rule is that one entry serves the package, not that all do.
        $entries = UpdateStreamVerifier::entriesFor($this->feed('identity-legacy-first.xml'), '1.3.0');

        self::assertSame([], UpdateStreamVerifier::findings($entries, '1.3.0', 'pkg_example'));
    }

    #[Test]
    public function a_numeric_client_passes(): void
    {
        // ExtensionAdapter takes a client name or number; 0 is site.
        $entries = UpdateStreamVerifier::entriesFor($this->feed('identity-numeric-client.xml'), '1.3.0');

        self::assertSame([], UpdateStreamVerifier::findings($entries, '1.3.0', 'pkg_example'));
    }

    #[Test]
    public function without_a_package_the_identity_is_not_checked(): void
    {
        // A library's stream, or a project without manifests.package.
        $entries = UpdateStreamVerifier::entriesFor($this->feed('identity-old-component.xml'), '1.3.0');

        self::assertSame([], UpdateStreamVerifier::findings($entries, '1.3.0'));
    }
}
