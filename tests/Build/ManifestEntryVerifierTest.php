<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Build;

use CWM\BuildTools\Build\ManifestEntryVerifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * The verifier resolves a manifest's paths the way Joomla's installer does.
 *
 * Each case pins one rule from Joomla 6.2's `Installer` and `PackageAdapter`:
 * where the manifest is found, when a `folder` attribute counts, and what a
 * folder entry is. Getting one wrong either fails a zip that installs, which
 * gets the check switched off, or passes one that doesn't.
 */
final class ManifestEntryVerifierTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/cwm-manifest-entries-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->tmpDir);
    }

    #[Test]
    public function a_complete_component_has_nothing_missing(): void
    {
        $result = $this->verify([
            'x.xml'                         => $this->component(),
            'script.php'                    => '<?php',
            'site/src/Foo.php'              => '<?php',
            'site/router.php'               => '<?php',
            'admin/access.xml'              => '<access/>',
            'admin/sql/install.sql'         => '--',
            'admin/language/en-GB/com_x.ini' => 'COM_X="X"',
            'media/js/x.js'                 => '',
        ]);

        self::assertSame([], $result['errors']);
        self::assertSame([], $result['missing']);
        self::assertSame('x.xml', $result['manifest']);
        self::assertSame('component', $result['type']);
        self::assertSame(7, $result['checked']);
    }

    #[Test]
    public function reports_a_missing_file_and_a_missing_folder_with_their_sections(): void
    {
        $result = $this->verify([
            'x.xml'                          => $this->component(),
            'script.php'                     => '<?php',
            'site/src/Foo.php'               => '<?php',
            'site/router.php'                => '<?php',
            'admin/language/en-GB/com_x.ini' => 'COM_X="X"',
            'media/js/x.js'                  => '',
        ]);

        self::assertSame([
            ['entry' => 'admin/access.xml', 'kind' => 'file', 'section' => 'administration/files', 'tag' => null, 'folderMissing' => null],
            ['entry' => 'admin/sql', 'kind' => 'folder', 'section' => 'administration/files', 'tag' => null, 'folderMissing' => null],
        ], $result['missing']);
    }

    #[Test]
    public function a_missing_language_file_is_reported_with_its_tag(): void
    {
        $result = $this->verify([
            'x.xml'                          => $this->component(),
            'script.php'                     => '<?php',
            'site/src/Foo.php'               => '<?php',
            'site/router.php'                => '<?php',
            'admin/access.xml'               => '<access/>',
            'admin/sql/install.sql'          => '--',
            'admin/language/en-GB/other.ini' => '',
            'media/js/x.js'                  => '',
        ]);

        self::assertSame([
            ['entry' => 'admin/language/en-GB/com_x.ini', 'kind' => 'file', 'section' => 'administration/languages', 'tag' => 'en-GB', 'folderMissing' => null],
        ], $result['missing']);
    }

    #[Test]
    public function a_missing_section_folder_is_named_with_what_joomla_looks_for_instead(): void
    {
        // Without admin/language in the zip, Joomla looks for en-GB/com_x.ini at the root.
        $zip = $this->zip([
            'x.xml'                 => $this->component(),
            'script.php'            => '<?php',
            'site/src/Foo.php'      => '<?php',
            'site/router.php'       => '<?php',
            'admin/access.xml'      => '<access/>',
            'admin/sql/install.sql' => '--',
            'media/js/x.js'         => '',
        ]);

        self::assertSame([
            ['entry' => 'en-GB/com_x.ini', 'kind' => 'file', 'section' => 'administration/languages', 'tag' => 'en-GB', 'folderMissing' => 'admin/language'],
        ], (new ManifestEntryVerifier())->verify($zip)['missing']);

        $this->expectExceptionMessage("en-GB/com_x.ini, listed in <administration/languages>, installed only where en-GB is; its folder admin/language/ isn't in the zip, so Joomla looks in the root");
        (new ManifestEntryVerifier())->assertComplete($zip, 'com_x.zip');
    }

    #[Test]
    public function a_folder_attribute_that_is_not_in_the_zip_falls_back_to_its_root(): void
    {
        // Joomla's parseFiles() uses the folder only when it exists.
        $result = $this->verify([
            'x.xml' => $this->manifest('module', '<files folder="site"><filename>a.php</filename></files>'),
            'a.php' => '<?php',
        ]);

        self::assertSame([], $result['missing']);
    }

    #[Test]
    public function a_package_appends_its_folder_without_the_fallback(): void
    {
        // PackageAdapter appends the folder as given.
        $result = $this->verify([
            'pkg.xml'   => $this->manifest('package', '<files folder="packages"><file type="component" id="com_x">com_x.zip</file></files>'),
            'com_x.zip' => 'PK',
        ]);

        self::assertSame([
            ['entry' => 'packages/com_x.zip', 'kind' => 'file', 'section' => 'files', 'tag' => null, 'folderMissing' => null],
        ], $result['missing']);
    }

    #[Test]
    public function a_package_checks_its_own_language_files_too(): void
    {
        $result = $this->verify([
            'pkg.xml'            => $this->manifest('package', '<files><file type="component" id="com_x">com_x.zip</file></files><languages folder="language"><language tag="de-DE">de-DE/pkg_x.sys.ini</language></languages>'),
            'com_x.zip'          => 'PK',
            'language/placeholder.txt' => '',
        ]);

        self::assertSame(['language/de-DE/pkg_x.sys.ini'], array_column($result['missing'], 'entry'));
    }

    #[Test]
    public function a_manifest_one_folder_down_makes_that_folder_the_root(): void
    {
        $result = $this->verify([
            'readme.txt'   => 'not a manifest',
            'plg/plg.xml'  => $this->manifest('plugin', '<files><filename plugin="x">x.php</filename><folder>src</folder></files>'),
            'plg/x.php'    => '<?php',
            'plg/src/A.php' => '<?php',
        ]);

        self::assertSame('plg/plg.xml', $result['manifest']);
        self::assertSame([], $result['missing']);
        self::assertSame(2, $result['checked']);
    }

    #[Test]
    public function a_zip_without_a_manifest_is_an_error(): void
    {
        $result = $this->verify(['config.xml' => '<config/>', 'a.php' => '<?php']);

        self::assertNull($result['manifest']);
        self::assertStringStartsWith('No installation manifest', $result['errors'][0] ?? '');
    }

    #[Test]
    public function two_manifests_at_the_root_are_an_error(): void
    {
        $result = $this->verify([
            'a.xml' => $this->manifest('plugin', ''),
            'b.xml' => $this->manifest('plugin', ''),
        ]);

        self::assertSame('a.xml', $result['manifest']);
        self::assertSame(['More than one installation manifest at the zip\'s root: a.xml, b.xml. Joomla uses a.xml.'], $result['errors']);
    }

    #[Test]
    public function an_empty_folder_entry_counts_as_the_folder(): void
    {
        $result = $this->verify([
            'x.xml'  => $this->manifest('module', '<files><folder>tmpl</folder></files>'),
            'tmpl/'  => null,
        ]);

        self::assertSame([], $result['missing']);
    }

    #[Test]
    public function matching_is_case_sensitive(): void
    {
        // A zip built on macOS installs on a case-sensitive Linux server.
        $result = $this->verify([
            'x.xml'     => $this->manifest('module', '<files><filename>Helper.php</filename></files>'),
            'helper.php' => '<?php',
        ]);

        self::assertSame(['Helper.php'], array_column($result['missing'], 'entry'));
    }

    #[Test]
    public function sql_files_under_install_are_not_checked(): void
    {
        $result = $this->verify([
            'x.xml' => $this->manifest('library', '<install><sql><file driver="mysql">sql/install.sql</file></sql></install><files><filename>a.php</filename></files>'),
            'a.php' => '<?php',
        ]);

        self::assertSame([], $result['missing']);
        self::assertSame(1, $result['checked']);
    }

    #[Test]
    public function assert_complete_names_each_problem_and_counts_a_complete_zip(): void
    {
        $complete = $this->zip(['x.xml' => $this->manifest('module', '<files><filename>a.php</filename></files>'), 'a.php' => '<?php']);
        self::assertSame(1, (new ManifestEntryVerifier())->assertComplete($complete, 'mod_x.zip'));

        $broken = $this->zip(['x.xml' => $this->manifest('module', '<files><filename>a.php</filename><folder>tmpl</folder></files>')]);

        try {
            (new ManifestEntryVerifier())->assertComplete($broken, 'mod_x.zip');
            self::fail('A zip without its listed entries passed.');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith("mod_x.zip: its manifest (x.xml) lists entries the zip lacks, so Joomla's installer would abort:", $e->getMessage());
            self::assertStringContainsString('  - a.php, listed in <files>', $e->getMessage());
            self::assertStringContainsString('  - tmpl/, listed in <files>', $e->getMessage());
        }
    }

    /**
     * @param  array<string, ?string>  $entries  Entry names and contents; null adds a folder entry.
     *
     * @return array{manifest: ?string, type: ?string, checked: int, missing: list<array{entry: string, kind: string, section: string, tag: ?string, folderMissing: ?string}>, errors: list<string>}
     */
    private function verify(array $entries): array
    {
        return (new ManifestEntryVerifier())->verify($this->zip($entries));
    }

    /**
     * @param  array<string, ?string>  $entries  Entry names and contents; null adds a folder entry.
     */
    private function zip(array $entries): string
    {
        $path = $this->tmpDir . '/' . bin2hex(random_bytes(4)) . '.zip';
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE) === true);

        foreach ($entries as $name => $contents) {
            $contents === null ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $contents);
        }

        $zip->close();

        return $path;
    }

    private function component(): string
    {
        return $this->manifest('component', <<<'XML'
<scriptfile>script.php</scriptfile>
<files folder="site"><folder>src</folder><filename>router.php</filename></files>
<administration>
    <files folder="admin"><filename>access.xml</filename><folder>sql</folder></files>
    <languages folder="admin/language"><language tag="en-GB">en-GB/com_x.ini</language></languages>
</administration>
<media destination="com_x" folder="media"><folder>js</folder></media>
<install><sql><file driver="mysql">sql/install.sql</file></sql></install>
XML);
    }

    private function manifest(string $type, string $body): string
    {
        return "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<extension type=\"$type\" method=\"upgrade\"><name>x</name><version>1.0.0</version>$body</extension>";
    }
}
