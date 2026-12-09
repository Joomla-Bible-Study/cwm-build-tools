<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Build;

use CWM\BuildTools\Build\BuildConfig;
use CWM\BuildTools\Build\PackageBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * End-to-end tests that build a real zip from a temp fixture project and
 * assert its contents — the only meaningful coverage for a script whose
 * job is producing a correct on-disk artifact.
 */
final class PackageBuilderTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/cwm-build-test-' . uniqid('', true);
        mkdir($this->tmpDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmpDir);
    }

    #[Test]
    public function buildsLibCwmscriptureShape(): void
    {
        $this->writeManifest('cwmscripture.xml', '1.2.0');
        $this->writeFile('script.php', '<?php // install hook');
        $this->writeFile('src/Service/Foo.php', '<?php // foo');
        $this->writeFile('src/Service/Bar.php', '<?php // bar');
        $this->writeFile('sql/install.mysql.utf8.sql', '-- DDL');
        $this->writeFile('language/en-GB/en-GB.lib_cwmscripture.ini', '');
        $this->writeFile('media/lib_cwmscripture/js/foo.js', 'console.log("foo");');
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js', 'console.log("foo")');
        $this->writeFile('media/lib_cwmscripture/css/foo.css', '.foo{}');
        $this->writeFile('media/lib_cwmscripture/css/foo.min.css', '.foo{}');
        // Excluded entries — should NOT end up in zip.
        $this->writeFile('src/.DS_Store', '');
        $this->writeFile('src/node_modules/x/index.js', '');

        $builder = new PackageBuilder($this->makeLibConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip \(v1\.2\.0\)/');

        $zipPath = $builder->build();

        $this->assertSame($this->tmpDir . '/build/dist/lib_cwmscripture-1.2.0.zip', $zipPath);
        $this->assertFileExists($zipPath);

        $entries = $this->zipEntries($zipPath);

        $this->assertContains('cwmscripture.xml', $entries);
        $this->assertContains('script.php', $entries);
        $this->assertContains('lib_cwmscripture/src/Service/Foo.php', $entries);
        $this->assertContains('lib_cwmscripture/src/Service/Bar.php', $entries);
        $this->assertContains('lib_cwmscripture/sql/install.mysql.utf8.sql', $entries);
        $this->assertContains('lib_cwmscripture/language/en-GB/en-GB.lib_cwmscripture.ini', $entries);
        $this->assertContains('media/lib_cwmscripture/js/foo.js', $entries);
        $this->assertContains('media/lib_cwmscripture/js/foo.min.js', $entries);

        $this->assertNotContains('src/.DS_Store', $entries);
        $this->assertNotContains('lib_cwmscripture/src/.DS_Store', $entries);
        // node_modules anywhere in the path is excluded by the substring match.
        foreach ($entries as $entry) {
            $this->assertStringNotContainsString('node_modules', $entry);
            $this->assertStringNotContainsString('.DS_Store', $entry);
        }
    }

    #[Test]
    public function omitsScriptFileWhenAbsent(): void
    {
        $this->writeManifest('cwmscripture.xml', '1.0.0');
        $this->writeFile('src/Foo.php', '<?php');

        $builder = new PackageBuilder($this->makeLibConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.0\.0\.zip/');

        $zipPath = $builder->build();
        $entries = $this->zipEntries($zipPath);

        $this->assertNotContains('script.php', $entries);
        $this->assertContains('cwmscripture.xml', $entries);
    }

    #[Test]
    public function versionOverrideTakesPrecedenceOverManifest(): void
    {
        $this->writeManifest('cwmscripture.xml', '1.0.0');
        $this->writeFile('src/Foo.php', '<?php');

        $builder = new PackageBuilder($this->makeLibConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-9\.9\.9\.zip \(v9\.9\.9\)/');

        $zipPath = $builder->build('9.9.9');

        $this->assertSame($this->tmpDir . '/build/dist/lib_cwmscripture-9.9.9.zip', $zipPath);
    }

    #[Test]
    public function ensureMinifiedGateFailsWhenSiblingMissing(): void
    {
        $this->writeManifest('cwmscripture.xml', '1.0.0');
        $this->writeFile('src/Foo.php', '<?php');
        $this->writeFile('media/lib_cwmscripture/js/foo.js', 'console.log');
        // foo.min.js intentionally missing.

        // Capture exit() via a child process — preg flag the missing-min message.
        [$exitCode, $stderr] = $this->runBuildInChild($this->libConfigArray());

        $this->assertSame(1, $exitCode, 'Gate failure should exit with 1');
        $this->assertStringContainsString('missing minified assets', $stderr);
        $this->assertStringContainsString('foo.min.js', $stderr);
    }

    #[Test]
    public function ensureMinifiedGatePassesWhenAllPairsPresent(): void
    {
        $this->writeManifest('cwmscripture.xml', '1.0.0');
        $this->writeFile('src/Foo.php', '<?php');
        $this->writeFile('media/lib_cwmscripture/js/foo.js', 'console.log');
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js', 'console.log');
        $this->writeFile('media/lib_cwmscripture/css/foo.css', '.foo{}');
        $this->writeFile('media/lib_cwmscripture/css/foo.min.css', '.foo{}');

        $builder = new PackageBuilder($this->makeLibConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Package built/');
        $zipPath = $builder->build();
        $this->assertFileExists($zipPath);
    }

    #[Test]
    public function ensureMinifiedGateIgnoresDerivedFiles(): void
    {
        // Regression: an earlier implementation iterated every extension in
        // the gated directories and treated `.map` / `.gz` companions as
        // "primary assets that need a minified sibling", producing spurious
        // failures like `foo.min.js.map → expected foo.min.js.min.map`. The
        // gate should only check actual primary `.js`/`.css` files.
        $this->writeManifest('cwmscripture.xml', '1.0.0');
        $this->writeFile('src/Foo.php', '<?php');
        // Real primary assets + their minified pairs
        $this->writeFile('media/lib_cwmscripture/js/scripture-tooltip.js', 'console.log');
        $this->writeFile('media/lib_cwmscripture/js/scripture-tooltip.min.js', 'console.log');
        // Source maps + gzip companions that don't need their own minified pair
        $this->writeFile('media/lib_cwmscripture/js/scripture-tooltip.min.js.map', '{}');
        $this->writeFile('media/lib_cwmscripture/js/scripture-tooltip.min.js.gz', '');
        $this->writeFile('media/lib_cwmscripture/js/scripture-tooltip.js.map', '{}');
        // Asset-bundle metadata
        $this->writeFile('media/lib_cwmscripture/js/joomla.asset.json', '{}');
        // CSS path with the same shape
        $this->writeFile('media/lib_cwmscripture/css/scripture-text.css', '.s{}');
        $this->writeFile('media/lib_cwmscripture/css/scripture-text.min.css', '.s{}');
        $this->writeFile('media/lib_cwmscripture/css/scripture-text.min.css.map', '{}');

        $builder = new PackageBuilder($this->makeLibConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Package built/');
        $zipPath = $builder->build();
        $this->assertFileExists($zipPath);
    }

    #[Test]
    public function verifyAssetsPassesWhenReferencedFilesExistAndSkipsCdnUrls(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('media/joomla.asset.json', (string) json_encode([
            'name'   => 'com_proclaim',
            'assets' => [
                // Local asset — built file lives in a /js/ subdir; resolved by basename.
                ['name' => 'com_proclaim.cwm-dialog', 'type' => 'script', 'uri' => 'com_proclaim/cwm-dialog.min.js'],
                // CDN asset — no local file, must be skipped (not flagged missing).
                ['name' => 'com_proclaim.cdn', 'type' => 'script', 'uri' => 'https://cdn.example.com/x.min.js'],
            ],
        ]));
        $this->writeFile('media/js/cwm-dialog.min.js', 'import x from "joomla.dialog";');

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], ['verifyAssets' => true]),
            $this->tmpDir
        );

        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();
        $this->assertFileExists($zip);
    }

    #[Test]
    public function verifyAssetsFailsWhenReferencedFileIsMissing(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('media/joomla.asset.json', (string) json_encode([
            'name'   => 'com_proclaim',
            'assets' => [
                ['name' => 'com_proclaim.cwm-dialog', 'type' => 'script', 'uri' => 'com_proclaim/cwm-dialog.min.js'],
            ],
        ]));
        // cwm-dialog.min.js intentionally not built — simulates the silent-skip.

        [$exitCode, $stderr] = $this->runBuildInChild([
            'outputDir'        => 'build/dist',
            'outputName'       => 'com_proclaim-{version}.zip',
            'manifest'         => 'proclaim.xml',
            'sources'          => [['from' => '.', 'to' => '']],
            'excludeMatchMode' => 'strict',
            'verifyAssets'     => true,
        ]);

        $this->assertSame(1, $exitCode, 'Missing asset should exit with 1');
        $this->assertStringContainsString('Asset verification failed', $stderr);
        $this->assertStringContainsString('cwm-dialog.min.js', $stderr);
    }

    #[Test]
    public function buildConfigRejectsMissingRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.outputDir is required');

        BuildConfig::fromArray([
            'outputName' => 'foo-{version}.zip',
            'manifest'   => 'foo.xml',
            'sources'    => [['from' => 'src', 'to' => 'src']],
        ]);
    }

    #[Test]
    public function buildConfigRejectsEmptySources(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.sources is required');

        BuildConfig::fromArray([
            'outputDir'  => 'build/dist',
            'outputName' => 'foo-{version}.zip',
            'manifest'   => 'foo.xml',
            'sources'    => [],
        ]);
    }

    #[Test]
    public function buildConfigRejectsUnknownPreBuildMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.preBuild.mode');

        BuildConfig::fromArray([
            'outputDir'  => 'build/dist',
            'outputName' => 'foo-{version}.zip',
            'manifest'   => 'foo.xml',
            'sources'    => [['from' => 'src', 'to' => 'src']],
            'preBuild'   => ['mode' => 'autorun'],
        ]);
    }

    // --- PR C: strict-mode excludes, vendor prune, include filter, run pre-build ---

    #[Test]
    public function strictModeMatchesAllFourPositionsForOnePattern(): void
    {
        // Files Proclaim's exact 4-mode logic must catch with a single ".git" entry.
        $this->writeManifest('proclaim.xml', '10.3.2');
        $this->writeFile('admin/index.html', '');                    // included
        $this->writeFile('.git/HEAD', '');                            // exact (root prefix '.git/')
        $this->writeFile('admin/.git/HEAD', '');                      // contained '/.git/'
        $this->writeFile('admin/sub/.git', '');                       // suffix '/.git'
        $this->writeFile('libraries/.git/x.txt', '');                 // contained
        // A path that contains "git" but not as a directory boundary should NOT be excluded.
        $this->writeFile('admin/widget.html', '');                    // included (contains 'git' but not in 4-mode)

        $builder = new PackageBuilder($this->makeProclaimConfig(['.git']), $this->tmpDir);
        $this->expectOutputRegex('/Building com_proclaim-10\.3\.2\.zip/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('admin/index.html', $entries);
        $this->assertContains('admin/widget.html', $entries);
        $this->assertNotContains('.git/HEAD', $entries);
        $this->assertNotContains('admin/.git/HEAD', $entries);
        $this->assertNotContains('admin/sub/.git', $entries);
        $this->assertNotContains('libraries/.git/x.txt', $entries);
    }

    #[Test]
    public function strictModeDoesNotOvermatchSubstrings(): void
    {
        // Pattern 'git' under contains-mode would match 'admin/widget.html' (contains "git").
        // Strict mode should NOT — strict requires '/git/' or '/git' or 'git/' or exact 'git'.
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/widget.html', '');
        $this->writeFile('admin/git/HEAD', '');

        $builder = new PackageBuilder($this->makeProclaimConfig(['git']), $this->tmpDir);
        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('admin/widget.html', $entries);
        $this->assertNotContains('admin/git/HEAD', $entries);
    }

    #[Test]
    public function excludeExtensionsDropsMapFiles(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/script.js', '');
        $this->writeFile('admin/script.js.map', '');
        $this->writeFile('media/foo.css', '');
        $this->writeFile('media/foo.css.map', '');

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], ['excludeExtensions' => ['map']]),
            $this->tmpDir
        );
        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('admin/script.js', $entries);
        $this->assertContains('media/foo.css', $entries);
        $this->assertNotContains('admin/script.js.map', $entries);
        $this->assertNotContains('media/foo.css.map', $entries);
    }

    #[Test]
    public function excludePathsGlobMatchesBackupSqlFiles(): void
    {
        // The exact rule Proclaim's existing script bakes in (lines 277-279).
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('media/backup/db.sql', '-- DDL');
        $this->writeFile('media/backup/sub/old.sql', '-- DDL');
        $this->writeFile('media/keep.sql', '-- KEEP');

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], ['excludePaths' => ['media/backup/*.sql']]),
            $this->tmpDir
        );
        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('media/keep.sql', $entries);
        $this->assertNotContains('media/backup/db.sql', $entries);
        $this->assertNotContains('media/backup/sub/old.sql', $entries);
    }

    #[Test]
    public function vendorPruneDropsComposerMetadataAndDocs(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('libraries/vendor/composer/installed.json', '{}');
        $this->writeFile('libraries/vendor/composer/installed.php', '<?php');
        $this->writeFile('libraries/vendor/symfony/dependency/README.md', '# readme');
        $this->writeFile('libraries/vendor/symfony/dependency/CHANGELOG.md', '# changelog');
        $this->writeFile('libraries/vendor/symfony/dependency/LICENSE', 'mit');
        $this->writeFile('libraries/vendor/symfony/dependency/src/X.php', '<?php // keep');
        // README outside vendor — must be kept (vendorPrune only acts on vendor subtrees).
        $this->writeFile('libraries/README.md', 'lib readme');

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], ['vendorPrune' => true]),
            $this->tmpDir
        );
        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('libraries/vendor/symfony/dependency/src/X.php', $entries);
        $this->assertContains('libraries/README.md', $entries);
        $this->assertNotContains('libraries/vendor/composer/installed.json', $entries);
        $this->assertNotContains('libraries/vendor/composer/installed.php', $entries);
        $this->assertNotContains('libraries/vendor/symfony/dependency/README.md', $entries);
        $this->assertNotContains('libraries/vendor/symfony/dependency/CHANGELOG.md', $entries);
        $this->assertNotContains('libraries/vendor/symfony/dependency/LICENSE', $entries);
    }

    #[Test]
    public function includeRootsFilterDropsPathsOutsideAllowlist(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/x.php', '<?php');
        $this->writeFile('media/y.css', '');
        $this->writeFile('libraries/z.php', '<?php');
        // Not in any allowlisted root and not a root-level allowlist-ext file:
        $this->writeFile('docs/architecture.md', '# arch');
        $this->writeFile('scratch/temp.txt', 'tmp');

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], [
                'includeRoots' => ['admin/', 'media/', 'libraries/'],
            ]),
            $this->tmpDir
        );
        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('admin/x.php', $entries);
        $this->assertContains('media/y.css', $entries);
        $this->assertContains('libraries/z.php', $entries);
        $this->assertNotContains('docs/architecture.md', $entries);
        $this->assertNotContains('scratch/temp.txt', $entries);
    }

    #[Test]
    public function includeRootExtensionsAdmitsAllowlistedRootFiles(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/x.php', '<?php');
        // Root-level files: only the allowlisted extensions should land in zip.
        // (proclaim.xml is the manifest — it lands at zip root through the
        // dedicated manifest path, not the source walk; tested elsewhere.)
        $this->writeFile('LICENSE.txt', 'GPL2');
        $this->writeFile('README.md', '# readme');
        $this->writeFile('package.json', '{}');                        // .json not allowed
        $this->writeFile('docs.html', '<html/>');                       // .html not allowed

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], [
                'includeRoots'          => ['admin/'],
                'includeRootExtensions' => ['xml', 'txt', 'md'],
            ]),
            $this->tmpDir
        );
        $this->expectOutputRegex('/Package built/');
        $zip = $builder->build();

        $entries = $this->zipEntries($zip);
        $this->assertContains('admin/x.php', $entries);
        $this->assertContains('LICENSE.txt', $entries);
        $this->assertContains('README.md', $entries);
        $this->assertNotContains('package.json', $entries);
        $this->assertNotContains('docs.html', $entries);
    }

    #[Test]
    public function runModePreBuildExecutesCommand(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/x.php', '<?php');

        // Echo a sentinel into a marker file we can assert was created.
        $marker = $this->tmpDir . '/_marker.txt';
        $cmd    = 'printf hello > ' . escapeshellarg($marker);

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], [
                'preBuild' => ['mode' => 'run', 'command' => $cmd],
            ]),
            $this->tmpDir
        );
        $this->expectOutputRegex('/Running pre-build:/');
        $builder->build();

        $this->assertFileExists($marker);
        $this->assertSame('hello', file_get_contents($marker));
    }

    #[Test]
    public function runModePreBuildAbortsOnNonZeroExit(): void
    {
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/x.php', '<?php');

        $builder = new PackageBuilder(
            $this->makeProclaimConfig([], [
                'preBuild' => ['mode' => 'run', 'command' => 'false'],
            ]),
            $this->tmpDir
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Pre-build command failed');
        $this->expectOutputRegex('/Running pre-build/');
        $builder->build();
    }

    #[Test]
    public function buildConfigRejectsRunPreBuildWithoutCommand(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.preBuild.command is required when mode is "run"');

        BuildConfig::fromArray([
            'outputDir'  => 'build/dist',
            'outputName' => 'foo-{version}.zip',
            'manifest'   => 'foo.xml',
            'sources'    => [['from' => 'src', 'to' => 'src']],
            'preBuild'   => ['mode' => 'run'],
        ]);
    }

    #[Test]
    public function buildConfigRejectsInvalidExcludeMatchMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.excludeMatchMode');

        BuildConfig::fromArray([
            'outputDir'        => 'build/dist',
            'outputName'       => 'foo-{version}.zip',
            'manifest'         => 'foo.xml',
            'sources'          => [['from' => 'src', 'to' => 'src']],
            'excludeMatchMode' => 'fuzzy',
        ]);
    }

    // --- 3-way version prompt (versionPrompt) ---

    #[Test]
    public function versionPromptIsSkippedWhenNonInteractive(): void
    {
        // Under PHPUnit (CI=1 or CWM_NONINTERACTIVE=1), Prompt::isNonInteractive()
        // returns true, so the prompt path is bypassed and the manifest version is
        // used. No prompt-options output should appear.
        putenv('CWM_NONINTERACTIVE=1');

        try {
            $this->writeManifest('proclaim.xml', '10.3.2');
            $this->writeFile('admin/x.php', '<?php');

            $config = $this->makeProclaimConfig([], [
                'versionPrompt' => ['enabled' => true, 'timeout' => 5],
            ]);

            $builder = new PackageBuilder($config, $this->tmpDir);
            // Build emits "Building com_proclaim-10.3.2.zip" but NOT "Version options:".
            $this->expectOutputRegex('/Building com_proclaim-10\.3\.2\.zip/');
            $zip = $builder->build();

            $this->assertSame($this->tmpDir . '/build/dist/com_proclaim-10.3.2.zip', $zip);
            $this->assertFileExists($zip);
        } finally {
            putenv('CWM_NONINTERACTIVE');
        }
    }

    #[Test]
    public function versionOverrideShortCircuitsThePrompt(): void
    {
        // Even when versionPrompt is enabled, an explicit --version override
        // skips the prompt entirely (the override is checked before the
        // versionPrompt branch).
        $this->writeManifest('proclaim.xml', '10.3.2');
        $this->writeFile('admin/x.php', '<?php');

        $config = $this->makeProclaimConfig([], [
            'versionPrompt' => ['enabled' => true, 'timeout' => 999],
        ]);

        $builder = new PackageBuilder($config, $this->tmpDir);
        $this->expectOutputRegex('/Building com_proclaim-9\.9\.9\.zip/');
        $zip = $builder->build('9.9.9');

        $this->assertSame($this->tmpDir . '/build/dist/com_proclaim-9.9.9.zip', $zip);
    }

    #[Test]
    public function buildConfigRejectsNonObjectVersionPrompt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.versionPrompt must be an object');

        BuildConfig::fromArray([
            'outputDir'     => 'build/dist',
            'outputName'    => 'foo-{version}.zip',
            'manifest'      => 'foo.xml',
            'sources'       => [['from' => 'src', 'to' => 'src']],
            'versionPrompt' => 'yes',
        ]);
    }

    #[Test]
    public function buildConfigRejectsNegativeVersionPromptTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('build.versionPrompt.timeout must be a non-negative integer');

        BuildConfig::fromArray([
            'outputDir'     => 'build/dist',
            'outputName'    => 'foo-{version}.zip',
            'manifest'      => 'foo.xml',
            'sources'       => [['from' => 'src', 'to' => 'src']],
            'versionPrompt' => ['enabled' => true, 'timeout' => -3],
        ]);
    }

    #[Test]
    public function buildConfigDefaultsVersionPromptTimeoutTo10(): void
    {
        $config = BuildConfig::fromArray([
            'outputDir'     => 'build/dist',
            'outputName'    => 'foo-{version}.zip',
            'manifest'      => 'foo.xml',
            'sources'       => [['from' => 'src', 'to' => 'src']],
            'versionPrompt' => ['enabled' => true],
        ]);

        $this->assertNotNull($config->versionPrompt);
        $this->assertSame(true, $config->versionPrompt['enabled']);
        $this->assertSame(10, $config->versionPrompt['timeout']);
    }

    // --- CLI script integration (catches missing require_once in scripts/build.php) ---

    #[Test]
    public function buildScriptResolvesAllRequiredClasses(): void
    {
        // Regression: Proclaim's migration enabled `versionPrompt` and the
        // `cwm-build` CLI threw `Class "CWM\BuildTools\Build\Prompt" not
        // found` because scripts/build.php didn't `require_once Prompt.php`.
        // The unit tests instantiate PackageBuilder directly with PHPUnit's
        // autoloader resolving every class — this child-process test exercises
        // the real CLI entry point.
        $this->writeManifest('cwmscripture.xml', '1.0.0');
        $this->writeFile('src/Foo.php', '<?php');
        $this->writeFile('media/lib_cwmscripture/js/foo.js', 'console.log');
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js', 'console.log');
        $this->writeFile('media/lib_cwmscripture/css/foo.css', '.foo{}');
        $this->writeFile('media/lib_cwmscripture/css/foo.min.css', '.foo{}');

        $config = $this->libConfigArray();
        // Add versionPrompt — the field that triggers Prompt::isNonInteractive()
        // at build time.
        $config['versionPrompt'] = ['enabled' => true, 'timeout' => 1];
        file_put_contents(
            $this->tmpDir . '/cwm-build.config.json',
            json_encode(['build' => $config], JSON_PRETTY_PRINT)
        );

        $cwm    = realpath(__DIR__ . '/../..');
        $script = $cwm . '/scripts/build.php';

        $proc = proc_open(
            ['php', $script],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->tmpDir,
            ['CWM_NONINTERACTIVE' => '1', 'PATH' => (string) getenv('PATH')]
        );

        if (!is_resource($proc)) {
            $this->fail('Could not spawn child PHP for CLI integration test');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        $this->assertSame(
            0,
            $exit,
            "scripts/build.php exited $exit\nSTDOUT: $stdout\nSTDERR: $stderr"
        );
        $this->assertStringNotContainsString('Class', (string) $stderr);
        $this->assertStringNotContainsString('not found', (string) $stderr);
        $this->assertFileExists($this->tmpDir . '/build/dist/lib_cwmscripture-1.0.0.zip');
    }

    // --- Helpers ---

    /**
     * @return array<string, mixed>
     */
    // ---------------------------------------------------------------------
    // verifyMediaSources — build output that outlived its source
    // ---------------------------------------------------------------------

    /**
     * The lib_cwmscripture case: translations-manager.es6.js was replaced by
     * bible-translations.es6.js, but the minified output is gitignored, so it
     * survived every checkout and shipped in releases for months.
     */
    #[Test]
    public function failsWhenBuiltMediaHasNoSource(): void
    {
        $this->seedMediaParityFixture();

        // Output whose source is gone — plus the derived files that travel with it.
        $this->writeFile('media/lib_cwmscripture/js/translations-manager.min.js', 'stale');
        $this->writeFile('media/lib_cwmscripture/js/translations-manager.min.js.gz', 'stale');
        $this->writeFile('media/lib_cwmscripture/js/translations-manager.min.js.map', '{}');

        $builder = new PackageBuilder($this->mediaParityConfig(), $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/translations-manager\.min\.js/');

        $builder->build();
    }

    #[Test]
    public function reportsEveryOrphanNotJustTheFirst(): void
    {
        $this->seedMediaParityFixture();
        $this->writeFile('media/lib_cwmscripture/js/gone.min.js', 'stale');
        $this->writeFile('media/lib_cwmscripture/css/also-gone.min.css', 'stale');

        $builder = new PackageBuilder($this->mediaParityConfig(), $this->tmpDir);

        try {
            $builder->build();
            $this->fail('Expected the orphan check to fail the build.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('gone.min.js', $e->getMessage());
            $this->assertStringContainsString('also-gone.min.css', $e->getMessage());
        }
    }

    #[Test]
    public function acceptsEveryDerivedFormOfALiveSource(): void
    {
        $this->seedMediaParityFixture();

        // All of these trace back to foo.es6.js / foo.css.
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js.gz', 'x');
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js.map', '{}');
        $this->writeFile('media/lib_cwmscripture/css/foo.min.css.map', '{}');

        // Not build products, so they need no source.
        $this->writeFile('media/lib_cwmscripture/js/joomla.asset.json', '{}');
        $this->writeFile('media/lib_cwmscripture/js/index.html', '');
        $this->writeFile('media/lib_cwmscripture/css/LICENSE.txt', '');

        $builder = new PackageBuilder($this->mediaParityConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    #[Test]
    public function ignoresSubdirectoriesOfTheOutputDirectory(): void
    {
        $this->seedMediaParityFixture();

        // A copied third-party payload: no relationship to media_source, and
        // flagging it would teach people to switch the check off.
        $this->writeFile('media/lib_cwmscripture/js/vendor/chart.js/chart.min.js', 'x');

        $builder = new PackageBuilder($this->mediaParityConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    #[Test]
    public function skipsPairsWhoseOutputDirectoryIsAbsent(): void
    {
        $this->seedMediaParityFixture();

        $config = BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'           => null,
            'verifyMediaSources' => [
                ['source' => 'build/media_source/js', 'output' => 'media/lib_cwmscripture/js'],
                ['source' => 'build/media_source/js', 'output' => 'media/not-built-here'],
            ],
        ]));

        $builder = new PackageBuilder($config, $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    #[Test]
    public function failsLoudlyWhenTheConfiguredSourceDirectoryIsMissing(): void
    {
        $this->seedMediaParityFixture();

        $config = BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'           => null,
            'verifyMediaSources' => [
                ['source' => 'build/media_source/typo', 'output' => 'media/lib_cwmscripture/js'],
            ],
        ]));

        $builder = new PackageBuilder($config, $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/source directory not found: build\/media_source\/typo/');

        $builder->build();
    }

    #[Test]
    public function rejectsMalformedVerifyMediaSourcesConfig(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/`source` and `output`/');

        BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'verifyMediaSources' => [['source' => 'build/media_source/js']],
        ]));
    }

    // ---------------------------------------------------------------------
    // verifyMediaFreshness — build output the source has moved on from
    // ---------------------------------------------------------------------

    /**
     * The pkg_cwmscripture case behind cwm-build-tools#159: the source was
     * edited, `subBuild` packaged the child without running its `build.command`,
     * and the zip shipped the previous build's minified output under a new
     * version number. Nothing 404s, so nothing surfaces until a user reports a
     * bug the source tree says is fixed.
     */
    #[Test]
    public function failsWhenBuiltMediaIsOlderThanItsSource(): void
    {
        $this->seedMediaParityFixture();
        $this->ageMedia('media/lib_cwmscripture/js/foo.min.js', 3 * 86400);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/foo\.min\.js — 3 days older than/');

        $builder->build();
    }

    /**
     * Off unless asked for. The five other CWM projects already declare
     * `verifyMediaSources` pairs; turning a new failure mode on underneath them
     * would fail their next release for something they never opted into.
     */
    #[Test]
    public function ignoresStaleOutputWhenTheFreshnessCheckIsOff(): void
    {
        $this->seedMediaParityFixture();
        $this->ageMedia('media/lib_cwmscripture/js/foo.min.js', 3 * 86400);

        $builder = new PackageBuilder($this->mediaParityConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    #[Test]
    public function acceptsOutputBuiltAfterItsSource(): void
    {
        $this->seedMediaParityFixture();

        // Explicit rather than relying on write order: the fixture writes every
        // file inside one second, which the tolerance would pass either way.
        $this->ageMedia('build/media_source/js/foo.es6.js', 600);
        $this->ageMedia('build/media_source/css/foo.css', 600);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    /**
     * A source edited seconds ago still fails. The gap being caught is a
     * forgotten build, so the tolerance only absorbs timestamp granularity —
     * widening it would excuse the exact case this exists for.
     */
    #[Test]
    public function failsOnASourceEditedMinutesAfterTheBuild(): void
    {
        $this->seedMediaParityFixture();
        $this->ageMedia('media/lib_cwmscripture/js/foo.min.js', 300);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/foo\.min\.js — 5 minutes older than/');

        $builder->build();
    }

    /**
     * Derived files are build products too: a fresh `.min.js` next to a `.map`
     * from the previous build still means the artifact disagrees with itself.
     */
    #[Test]
    public function checksEveryDerivedFormNotJustTheMinifiedFile(): void
    {
        $this->seedMediaParityFixture();
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js.map', '{}');
        $this->ageMedia('media/lib_cwmscripture/js/foo.min.js.map', 86400);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/foo\.min\.js\.map/');

        $builder->build();
    }

    #[Test]
    public function reportsEveryStaleFileNotJustTheFirst(): void
    {
        $this->seedMediaParityFixture();
        $this->ageMedia('media/lib_cwmscripture/js/foo.min.js', 86400);
        $this->ageMedia('media/lib_cwmscripture/css/foo.min.css', 86400);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        try {
            $builder->build();
            $this->fail('Expected the freshness check to fail the build.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('js/foo.min.js', $e->getMessage());
            $this->assertStringContainsString('css/foo.min.css', $e->getMessage());
        }
    }

    /**
     * An output with no source at all is the parity check's finding. Reporting
     * it here as well would give two errors for one cause.
     */
    #[Test]
    public function leavesOrphanedOutputToTheParityCheck(): void
    {
        $this->seedMediaParityFixture();
        $this->writeFile('media/lib_cwmscripture/js/gone.min.js', 'stale');
        $this->ageMedia('media/lib_cwmscripture/js/gone.min.js', 86400);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        try {
            $builder->build();
            $this->fail('Expected the build to fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no corresponding source', $e->getMessage());
            $this->assertStringNotContainsString('older than', $e->getMessage());
        }
    }

    #[Test]
    public function freshnessCheckDefaultsToOff(): void
    {
        $config = BuildConfig::fromArray($this->libConfigArray());

        $this->assertFalse($config->verifyMediaFreshness);
    }

    /**
     * Pin the tolerance at its own edge. Without this, the one constant whose
     * value is a judgement call has no test describing what it buys, and the
     * next person to widen it gets no signal about what that costs.
     *
     * A lag of exactly MTIME_TOLERANCE is the last one that passes.
     */
    #[Test]
    public function acceptsOutputLaggingItsSourceByExactlyTheTolerance(): void
    {
        $this->seedMediaParityFixture();
        $this->stampMediaPair(2);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    #[Test]
    public function failsOneSecondPastTheTolerance(): void
    {
        $this->seedMediaParityFixture();
        $this->stampMediaPair(3);

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/foo\.min\.js — 3 seconds older than/');

        $builder->build();
    }

    /**
     * A directory in the *source* dir must not register as a source. If it did,
     * its name would occupy a base and could vouch for an output file that has
     * no real source behind it.
     */
    #[Test]
    public function ignoresDirectoriesInsideTheSourceDirectory(): void
    {
        $this->seedMediaParityFixture();

        // A subdirectory named so that `sourceBaseName` would yield `bar`.
        $this->writeFile('build/media_source/js/bar.es6/partial.js', 'export default 2;');
        $this->writeFile('media/lib_cwmscripture/js/bar.min.js', 'stale');

        $builder = new PackageBuilder($this->mediaFreshnessConfig(), $this->tmpDir);

        // bar.min.js has no source file, so the parity check owns it — it must
        // not be quietly excused by the directory sharing its base name.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/no corresponding source/');

        $builder->build();
    }

    /**
     * Anchor every source at one instant and every built file $lagSeconds
     * behind it, so a tolerance test states the exact gap under test rather
     * than inheriting however long the fixture took to write.
     */
    private function stampMediaPair(int $lagSeconds): void
    {
        $now = time();

        foreach (['build/media_source/js/foo.es6.js', 'build/media_source/css/foo.css'] as $rel) {
            touch($this->tmpDir . '/' . $rel, $now);
        }

        $outputs = [
            'media/lib_cwmscripture/js/foo.js',
            'media/lib_cwmscripture/js/foo.min.js',
            'media/lib_cwmscripture/css/foo.css',
            'media/lib_cwmscripture/css/foo.min.css',
        ];

        foreach ($outputs as $rel) {
            touch($this->tmpDir . '/' . $rel, $now - $lagSeconds);
        }

        clearstatcache();
    }

    /**
     * The parity pairs with the freshness check turned on.
     */
    private function mediaFreshnessConfig(): BuildConfig
    {
        return BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'             => null,
            'verifyMediaSources'   => [
                ['source' => 'build/media_source/js',  'output' => 'media/lib_cwmscripture/js'],
                ['source' => 'build/media_source/css', 'output' => 'media/lib_cwmscripture/css'],
            ],
            'verifyMediaFreshness' => true,
        ]));
    }

    /**
     * Backdate a fixture file by $seconds, so a test states the age gap it means
     * rather than depending on how long the fixture took to write.
     */
    private function ageMedia(string $relPath, int $seconds): void
    {
        $path = $this->tmpDir . '/' . $relPath;

        $this->assertFileExists($path);
        touch($path, time() - $seconds);
        clearstatcache(true, $path);
    }

    // ---------------------------------------------------------------------
    // verifyMediaSources[].ignore — hand-maintained files in an output dir
    // ---------------------------------------------------------------------

    /**
     * The cwmconnect case: media/com_cwmconnect/js holds three committed files
     * (a vendored jscolor.min.js and two hand-written scripts referenced from
     * ten PHP files) alongside the rollup output. All three are live code with
     * no media_source counterpart, so parity called them orphans and the only
     * choices were to fail every build or declare no pair at all.
     */
    #[Test]
    public function ignoredOutputIsNotAnOrphan(): void
    {
        $this->seedMediaParityFixture();
        $this->writeFile('media/lib_cwmscripture/js/jscolor.min.js', 'vendored');
        $this->writeFile('media/lib_cwmscripture/js/hand-written.js', 'by hand');

        $config = BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'           => null,
            'verifyMediaSources' => [[
                'source' => 'build/media_source/js',
                'output' => 'media/lib_cwmscripture/js',
                'ignore' => ['jscolor.min.js', 'hand-written.js'],
            ]],
        ]));

        $builder = new PackageBuilder($config, $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    /**
     * ⚠️ ignore exempts the files it names and nothing else. A list that grows
     * until the check is silent would be worse than no check.
     */
    #[Test]
    public function ignoreDoesNotExemptEverythingElse(): void
    {
        $this->seedMediaParityFixture();
        $this->writeFile('media/lib_cwmscripture/js/jscolor.min.js', 'vendored');
        $this->writeFile('media/lib_cwmscripture/js/genuinely-orphaned.min.js', 'stale');

        $config = BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'           => null,
            'verifyMediaSources' => [[
                'source' => 'build/media_source/js',
                'output' => 'media/lib_cwmscripture/js',
                'ignore' => ['jscolor.min.js'],
            ]],
        ]));

        $builder = new PackageBuilder($config, $this->tmpDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/genuinely-orphaned\.min\.js/');

        $builder->build();
    }

    /**
     * A hand-maintained file whose name happens to match a source must not be
     * measured against it — the resemblance is a coincidence, not a build step.
     */
    #[Test]
    public function ignoredOutputIsNotCheckedForFreshness(): void
    {
        $this->seedMediaParityFixture();
        $this->ageMedia('media/lib_cwmscripture/js/foo.min.js', 30 * 86400);

        $config = BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'             => null,
            'verifyMediaSources'   => [[
                'source' => 'build/media_source/js',
                'output' => 'media/lib_cwmscripture/js',
                'ignore' => ['foo.min.js'],
            ]],
            'verifyMediaFreshness' => true,
        ]));

        $builder = new PackageBuilder($config, $this->tmpDir);

        $this->expectOutputRegex('/Building lib_cwmscripture-1\.2\.0\.zip/');

        $this->assertFileExists($builder->build());
    }

    #[Test]
    public function ignoreDefaultsToEmpty(): void
    {
        $config = BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'verifyMediaSources' => [['source' => 'build/media_source/js', 'output' => 'media/js']],
        ]));

        $this->assertSame([], $config->verifyMediaSources[0]['ignore']);
    }

    #[Test]
    public function rejectsMalformedIgnoreList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/`ignore` must be an array/');

        BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'verifyMediaSources' => [[
                'source' => 'build/media_source/js',
                'output' => 'media/js',
                'ignore' => 'jscolor.min.js',
            ]],
        ]));
    }

    /**
     * A minimal project with one live JS source and one live CSS source, plus the
     * manifest and the outputs a real build would leave behind.
     */
    private function seedMediaParityFixture(): void
    {
        $this->writeManifest('cwmscripture.xml', '1.2.0');
        $this->writeFile('script.php', '<?php // install hook');
        $this->writeFile('src/Service/Foo.php', '<?php // foo');
        $this->writeFile('sql/install.mysql.utf8.sql', '-- DDL');
        $this->writeFile('language/en-GB/en-GB.lib_cwmscripture.ini', '');

        $this->writeFile('build/media_source/js/foo.es6.js', 'export default 1;');
        $this->writeFile('build/media_source/css/foo.css', '.foo{}');

        $this->writeFile('media/lib_cwmscripture/js/foo.js', 'console.log(1);');
        $this->writeFile('media/lib_cwmscripture/js/foo.min.js', 'console.log(1)');
        $this->writeFile('media/lib_cwmscripture/css/foo.css', '.foo{}');
        $this->writeFile('media/lib_cwmscripture/css/foo.min.css', '.foo{}');
    }

    private function mediaParityConfig(): BuildConfig
    {
        // preBuild off: ensure-minified would fire first and mask what is under test.
        return BuildConfig::fromArray(array_merge($this->libConfigArray(), [
            'preBuild'           => null,
            'verifyMediaSources' => [
                ['source' => 'build/media_source/js',  'output' => 'media/lib_cwmscripture/js'],
                ['source' => 'build/media_source/css', 'output' => 'media/lib_cwmscripture/css'],
            ],
        ]));
    }

    private function libConfigArray(): array
    {
        return [
            'outputDir'  => 'build/dist',
            'outputName' => 'lib_cwmscripture-{version}.zip',
            'manifest'   => 'cwmscripture.xml',
            'scriptFile' => 'script.php',
            'sources'    => [
                ['from' => 'src', 'to' => 'lib_cwmscripture/src'],
                ['from' => 'sql', 'to' => 'lib_cwmscripture/sql'],
                ['from' => 'language', 'to' => 'lib_cwmscripture/language'],
                ['from' => 'media/lib_cwmscripture', 'to' => 'media/lib_cwmscripture'],
            ],
            'excludes'   => ['.git', '.DS_Store', '.idea', 'node_modules', '.php-cs-fixer.cache'],
            'preBuild'   => [
                'mode' => 'ensure-minified',
                'dirs' => ['media/lib_cwmscripture/js', 'media/lib_cwmscripture/css'],
            ],
        ];
    }

    #[Test]
    public function verifyManifestEntriesPassesWhenEveryListedEntryIsPackaged(): void
    {
        $this->writeFile('example.xml', $this->adminManifest());
        $this->writeFile('admin/access.xml', '<access/>');
        $this->writeFile('admin/src/Foo.php', '<?php');

        $this->expectOutputRegex('/Manifest: 2 listed entries present\./');

        $zipPath = (new PackageBuilder($this->manifestCheckedConfig(), $this->tmpDir))->build();

        $this->assertFileExists($zipPath);
    }

    #[Test]
    public function verifyManifestEntriesDeletesAZipThatLacksAListedEntry(): void
    {
        $this->writeFile('example.xml', $this->adminManifest());
        $this->writeFile('admin/src/Foo.php', '<?php');

        ob_start();

        try {
            (new PackageBuilder($this->manifestCheckedConfig(), $this->tmpDir))->build();
            $this->fail('A zip without admin/access.xml was built.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('admin/access.xml, listed in <administration/files>', $e->getMessage());
        } finally {
            ob_end_clean();
        }

        // Left in dist, a package's prebuilt include would bundle it.
        $this->assertFileDoesNotExist($this->tmpDir . '/build/dist/com_example-1.0.0.zip');
    }

    #[Test]
    public function aSymlinkAboveTheSourceRootIsSkippedNotSliced(): void
    {
        // composer link's shape: the manifest and installer script live at the
        // repository root and are symlinked into admin/. Packaging admin/ named
        // each link by its target, cut at the admin/ root's length: ".php".
        $this->writeManifest('example.xml', '1.0.0');
        $this->writeFile('script.php', '<?php // installer');
        $this->writeFile('admin/services/provider.php', '<?php // provider');
        symlink('../script.php', $this->tmpDir . '/admin/script.php');
        symlink('../example.xml', $this->tmpDir . '/admin/example.xml');

        $builder = new PackageBuilder($this->adminOnlyConfig(), $this->tmpDir);

        $this->expectOutputRegex(
            '/^(?=.*SKIP symlink: admin\/script\.php -> \.\.\/script\.php)(?=.*SKIP symlink: admin\/example\.xml -> \.\.\/example\.xml)/s'
        );

        $entries = $this->zipEntries($builder->build());
        sort($entries);

        // The manifest and script at the root, where the builder puts them, and
        // nothing sliced from the links.
        $this->assertSame(['admin/services/provider.php', 'example.xml', 'script.php'], $entries);
    }

    #[Test]
    public function aSymlinkInsideTheSourceRootIsReportedNotPackagedTwice(): void
    {
        // The same link when the walk starts at the repository root, as
        // LivingWord's build does. It was named by its target, so it rewrote
        // the root manifest's entry and was never reported.
        $this->writeManifest('proclaim.xml', '1.0.0');
        $this->writeFile('admin/src/Example.php', '<?php // class');
        symlink('../proclaim.xml', $this->tmpDir . '/admin/proclaim.xml');
        // Excluded anyway, so not worth a line in every local build's output.
        $this->writeFile('node_modules/tool/cli.js', '// cli');
        mkdir($this->tmpDir . '/node_modules/.bin');
        symlink('../tool/cli.js', $this->tmpDir . '/node_modules/.bin/tool');

        $builder = new PackageBuilder($this->makeProclaimConfig(['build', 'node_modules']), $this->tmpDir);

        $this->expectOutputRegex('/^(?!.*node_modules)(?=.*SKIP symlink: admin\/proclaim\.xml -> \.\.\/proclaim\.xml)/s');

        $entries = $this->zipEntries($builder->build());

        $this->assertSame(1, \count(array_keys($entries, 'proclaim.xml', true)), 'The manifest once, at the root.');
        $this->assertNotContains('admin/proclaim.xml', $entries, 'No second manifest where Joomla also looks.');
        $this->assertContains('admin/src/Example.php', $entries);
    }

    #[Test]
    public function aSymlinkedDirectoryIsReportedNotWalked(): void
    {
        $this->writeManifest('example.xml', '1.0.0');
        $this->writeFile('admin/services/provider.php', '<?php // provider');
        $this->writeFile('shared/helper.php', '<?php // shared');
        symlink('../shared', $this->tmpDir . '/admin/shared');

        $builder = new PackageBuilder($this->adminOnlyConfig(), $this->tmpDir);

        $this->expectOutputRegex('/SKIP symlink: admin\/shared -> \.\.\/shared/');

        foreach ($this->zipEntries($builder->build()) as $entry) {
            $this->assertStringNotContainsString('helper.php', $entry);
        }
    }

    /**
     * A component build that walks admin/ alone, with the manifest and
     * installer script added from the repository root.
     */
    private function adminOnlyConfig(): BuildConfig
    {
        return BuildConfig::fromArray([
            'outputDir'  => 'build/dist',
            'outputName' => 'com_example-{version}.zip',
            'manifest'   => 'example.xml',
            'scriptFile' => 'script.php',
            'sources'    => [['from' => 'admin', 'to' => 'admin']],
        ]);
    }

    private function manifestCheckedConfig(): BuildConfig
    {
        return BuildConfig::fromArray([
            'outputDir'             => 'build/dist',
            'outputName'            => 'com_example-{version}.zip',
            'manifest'              => 'example.xml',
            'sources'               => [['from' => 'admin', 'to' => 'admin']],
            'verifyManifestEntries' => true,
        ]);
    }

    private function adminManifest(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<extension type="component" method="upgrade">
    <name>com_example</name>
    <version>1.0.0</version>
    <administration>
        <files folder="admin">
            <filename>access.xml</filename>
            <folder>src</folder>
        </files>
    </administration>
</extension>
XML;
    }

    private function makeLibConfig(): BuildConfig
    {
        return BuildConfig::fromArray($this->libConfigArray());
    }

    /**
     * Build a Proclaim-shape BuildConfig: walks the project root (`from: '.'`)
     * with strict-mode 4-mode excludes. Tests pass `$excludes` as positional
     * (the most-tweaked field) and `$overrides` for the rest.
     *
     * @param  list<string>          $excludes
     * @param  array<string, mixed>  $overrides
     */
    private function makeProclaimConfig(array $excludes = [], array $overrides = []): BuildConfig
    {
        $base = [
            'outputDir'        => 'build/dist',
            'outputName'       => 'com_proclaim-{version}.zip',
            'manifest'         => 'proclaim.xml',
            'sources'          => [['from' => '.', 'to' => '']],
            'excludes'         => $excludes,
            'excludeMatchMode' => 'strict',
        ];

        return BuildConfig::fromArray(array_merge($base, $overrides));
    }

    /**
     * Run a build in a child PHP process so an `exit()` from a gate can be
     * observed. Returns [exitCode, stderr].
     *
     * @param  array<string, mixed>  $cfgArray
     * @return array{0: int, 1: string}
     */
    private function runBuildInChild(array $cfgArray): array
    {
        $script = <<<'PHP'
<?php
require '%s/src/Build/BuildConfig.php';
require '%s/src/Build/ManifestReader.php';
require '%s/src/Build/PackageBuilder.php';
$cfg = CWM\BuildTools\Build\BuildConfig::fromArray(%s);
$b   = new CWM\BuildTools\Build\PackageBuilder($cfg, '%s');
$b->build();
PHP;

        $cwm    = realpath(__DIR__ . '/../..');
        $code   = sprintf($script, $cwm, $cwm, $cwm, var_export($cfgArray, true), $this->tmpDir);
        $tmpPhp = $this->tmpDir . '/_run.php';
        file_put_contents($tmpPhp, $code);

        $proc = proc_open(
            ['php', $tmpPhp],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (!is_resource($proc)) {
            $this->fail('Could not spawn child PHP for gate test');
        }

        // The descriptor spec opens only fds 1 and 2 — there is no stdin pipe to
        // close (closing the real STDIN would break sibling tests under random
        // execution order).
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $stderr];
    }

    private function writeManifest(string $relPath, string $version): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<extension type="library" method="upgrade">
    <name>CWM Scripture</name>
    <version>$version</version>
    <creationDate>2026-05-09</creationDate>
</extension>
XML;
        $this->writeFile($relPath, $xml);
    }

    private function writeFile(string $relPath, string $content): void
    {
        $abs = $this->tmpDir . '/' . $relPath;
        $dir = dirname($abs);

        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        file_put_contents($abs, $content);
    }

    /**
     * @return list<string>
     */
    private function zipEntries(string $zipPath): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true, "Could not open $zipPath");

        $entries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[] = (string) $zip->getNameIndex($i);
        }

        $zip->close();

        return $entries;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir) ?: [];

        foreach ($entries as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }

            $path = $dir . '/' . $e;

            if (is_link($path) || is_file($path)) {
                @unlink($path);
                continue;
            }

            $this->rrmdir($path);
        }

        @rmdir($dir);
    }
}
