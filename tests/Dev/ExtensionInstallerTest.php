<?php

declare(strict_types=1);

namespace CWM\BuildTools\Tests\Dev;

use CWM\BuildTools\Dev\ExtensionInstaller;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ExtensionInstaller shells out to the bundled Joomla CLI. We can't
 * mock proc_open cleanly, so the strategy is: build a stand-in
 * `cli/joomla.php` script that captures its argv to disk, then assert
 * the captured argv matches the expected shape. That validates both
 * that we used the documented command + flag form and that proc_open
 * received array-form arguments (string-form would lose distinct
 * tokens after shell parsing).
 */
final class ExtensionInstallerTest extends TestCase
{
    private string $tmpDir;
    private string $joomlaRoot;
    private string $capturePath;

    private string $originalPath;

    protected function setUp(): void
    {
        $this->originalPath = (string) getenv('PATH');
        $this->tmpDir      = sys_get_temp_dir() . '/cwm-ext-installer-' . bin2hex(random_bytes(6));
        $this->joomlaRoot  = $this->tmpDir . '/joomla';
        $this->capturePath = $this->tmpDir . '/argv.json';

        mkdir($this->joomlaRoot . '/cli', 0o777, true);

        // Stand-in Joomla CLI that captures its arguments and exits 0
        // unless argv contains "--simulate-failure".
        $stub = <<<'PHP'
        #!/usr/bin/env php
        <?php
        $capturePath = getenv('CWM_TEST_CAPTURE_PATH');
        file_put_contents($capturePath, json_encode($argv) . "\n", FILE_APPEND);

        if (in_array('--simulate-failure', $argv, true)) {
            fwrite(STDERR, "stub: simulated failure\n");
            exit(7);
        }

        echo "stub: extension installed (extension_id=812)\n";
        exit(0);
        PHP;

        file_put_contents($this->joomlaRoot . '/cli/joomla.php', $stub);
    }

    protected function tearDown(): void
    {
        putenv('PATH=' . $this->originalPath);
        putenv('CWM_TEST_NEVER_VISIBLE');
        $this->rrmdir($this->tmpDir);
    }

    #[Test]
    public function install_passes_the_expected_extension_install_command(): void
    {
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');

        putenv('CWM_TEST_CAPTURE_PATH=' . $this->capturePath);

        $result = (new ExtensionInstaller())->install($zipPath, $this->joomlaRoot);

        self::assertTrue($result->ok, "stderr: {$result->stderr}");
        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('extension_id=812', $result->stdout);

        $captured = $this->readCapturedArgv();
        // argv[0] is the stub's own path; argv[1..] is what we passed.
        self::assertSame('extension:install', $captured[1] ?? null);
        self::assertSame('--path=' . $zipPath, $captured[2] ?? null);
        self::assertSame('--no-interaction', $captured[3] ?? null);
    }

    #[Test]
    public function install_uses_named_path_flag_not_positional(): void
    {
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');

        putenv('CWM_TEST_CAPTURE_PATH=' . $this->capturePath);

        (new ExtensionInstaller())->install($zipPath, $this->joomlaRoot);

        $captured = $this->readCapturedArgv();
        // Joomla 5+ requires --path=... (verified against joomla-cms 5.4-dev source).
        // The zip path must NEVER appear as a bare positional argument.
        $positional = array_values(array_filter(
            array_slice($captured, 2),
            static fn (string $a): bool => !str_starts_with($a, '--'),
        ));
        self::assertSame([], $positional, 'No positional args beyond the command name');
    }

    #[Test]
    public function install_does_not_use_legacy_extension_installfile_command(): void
    {
        // Anti-pattern guard: `extension:installfile` doesn't exist in
        // modern Joomla (5.x/6.x). Older tutorials sometimes reference it.
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');

        putenv('CWM_TEST_CAPTURE_PATH=' . $this->capturePath);

        (new ExtensionInstaller())->install($zipPath, $this->joomlaRoot);

        $captured = $this->readCapturedArgv();
        self::assertNotContains('extension:installfile', $captured);
    }

    #[Test]
    public function install_returns_failure_when_joomla_cli_missing(): void
    {
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');

        $result = (new ExtensionInstaller())->install($zipPath, $this->tmpDir . '/no-joomla-here');

        self::assertFalse($result->ok);
        self::assertSame(127, $result->exitCode);
        self::assertStringContainsString('Joomla CLI not found', $result->stderr);
    }

    #[Test]
    public function install_returns_failure_when_zip_missing(): void
    {
        $result = (new ExtensionInstaller())->install($this->tmpDir . '/nope.zip', $this->joomlaRoot);

        self::assertFalse($result->ok);
        self::assertSame(2, $result->exitCode);
        self::assertStringContainsString('Extension zip not found', $result->stderr);
    }

    #[Test]
    public function install_propagates_non_zero_exit_from_joomla_cli(): void
    {
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');

        putenv('CWM_TEST_CAPTURE_PATH=' . $this->capturePath);

        // The stub honours --simulate-failure even though
        // ExtensionInstaller doesn't pass it — so we'll inject it
        // by swapping the stub. Cheapest path is overwriting the stub
        // for this test only.
        file_put_contents(
            $this->joomlaRoot . '/cli/joomla.php',
            "#!/usr/bin/env php\n<?php fwrite(STDERR, \"install adapter: invalid manifest\\n\"); exit(1);\n",
        );

        $result = (new ExtensionInstaller())->install($zipPath, $this->joomlaRoot);

        self::assertFalse($result->ok);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('install adapter: invalid manifest', $result->stderr);
    }

    #[Test]
    public function uninstall_passes_extension_id_as_positional_arg(): void
    {
        putenv('CWM_TEST_CAPTURE_PATH=' . $this->capturePath);

        (new ExtensionInstaller())->uninstall(812, $this->joomlaRoot);

        $captured = $this->readCapturedArgv();
        self::assertSame('extension:remove', $captured[1] ?? null);
        // extension:remove takes the int extension_id as a positional arg
        // (verified in joomla-cms ExtensionRemoveCommand source).
        self::assertSame('812', $captured[2] ?? null);
        self::assertSame('--no-interaction', $captured[3] ?? null);
    }

    #[Test]
    public function a_ddev_site_installs_a_zip_from_outside_it_through_ddev_exec_and_removes_the_copy(): void
    {
        $this->makeDdevSite();
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');

        $result = (new ExtensionInstaller(false, 2, static function (int $s): void {
        }))->install($zipPath, $this->joomlaRoot);

        self::assertTrue($result->ok, "stderr: {$result->stderr}");

        $calls = $this->readCapturedCalls();
        self::assertCount(2, $calls, 'one check that the zip reached the container, then the install');
        self::assertMatchesRegularExpression("#^'test' '-f' '/var/www/html/tmp/cwm-install-[0-9a-f]{8}/example\\.zip'$#", $calls[0]['argv'][2]);
        self::assertSame('exec', $calls[1]['argv'][1]);
        self::assertMatchesRegularExpression(
            "#^'php' 'cli/joomla\\.php' 'extension:install' '--path=/var/www/html/tmp/cwm-install-[0-9a-f]{8}/example\\.zip' '--no-interaction'$#",
            $calls[1]['argv'][2]
        );
        self::assertSame(realpath($this->joomlaRoot), $calls[1]['cwd'], 'ddev runs from the site root, where it finds its project');
        self::assertStringContainsString('installed from /var/www/html/tmp/cwm-install-', $result->stdout, 'the copy existed during the install');
        self::assertSame([], glob($this->joomlaRoot . '/tmp/cwm-install-*') ?: [], 'the copy is removed afterwards');
    }

    #[Test]
    public function a_ddev_site_installs_a_zip_inside_it_from_where_it_is(): void
    {
        $this->makeDdevSite();
        $zipPath = $this->joomlaRoot . '/tmp/inside.zip';
        file_put_contents($zipPath, 'zip-bytes');

        $result = (new ExtensionInstaller(false, 2, static function (int $s): void {
        }))->install($zipPath, $this->joomlaRoot);

        self::assertTrue($result->ok, "stderr: {$result->stderr}");

        $calls = $this->readCapturedCalls();
        self::assertSame(
            "'php' 'cli/joomla.php' 'extension:install' '--path=/var/www/html/tmp/inside.zip' '--no-interaction'",
            end($calls)['argv'][2]
        );
        self::assertFileExists($zipPath, 'a zip the caller placed is not removed');
    }

    #[Test]
    public function a_ddev_site_that_never_sees_the_zip_fails_without_installing_and_removes_the_copy(): void
    {
        $this->makeDdevSite();
        putenv('CWM_TEST_NEVER_VISIBLE=1');
        $zipPath = $this->tmpDir . '/example.zip';
        file_put_contents($zipPath, 'zip-bytes');
        $sleeps = 0;

        $result = (new ExtensionInstaller(false, 2, static function (int $s) use (&$sleeps): void {
            $sleeps++;
        }))->install($zipPath, $this->joomlaRoot);

        self::assertFalse($result->ok);
        self::assertStringContainsString('did not appear inside the site\'s DDEV container within 2 seconds', $result->stderr);
        self::assertSame(2, $sleeps, 'checked three times, a second apart');
        self::assertSame([], array_filter($this->readCapturedCalls(), static fn (array $c): bool => str_contains($c['argv'][2] ?? '', 'extension:install')));
        self::assertSame([], glob($this->joomlaRoot . '/tmp/cwm-install-*') ?: []);
    }

    #[Test]
    public function a_ddev_site_removes_an_extension_through_ddev_exec(): void
    {
        $this->makeDdevSite();

        $result = (new ExtensionInstaller())->uninstall(812, $this->joomlaRoot);

        self::assertTrue($result->ok, "stderr: {$result->stderr}");
        $calls = $this->readCapturedCalls();
        self::assertSame("'php' 'cli/joomla.php' 'extension:remove' '812' '--no-interaction'", $calls[0]['argv'][2]);
        self::assertSame(realpath($this->joomlaRoot), $calls[0]['cwd']);
    }

    /**
     * Turns the stand-in site into a DDEV project, and puts a stand-in `ddev`
     * first on PATH. It records each call; `exec` maps /var/www/html to the
     * working directory, so `test -f` and the install see the real files.
     */
    private function makeDdevSite(): void
    {
        mkdir($this->joomlaRoot . '/.ddev', 0o777, true);
        mkdir($this->joomlaRoot . '/tmp', 0o777, true);
        file_put_contents($this->joomlaRoot . '/.ddev/config.yaml', "name: test\n");

        $bin = $this->tmpDir . '/bin';
        mkdir($bin, 0o777, true);
        $fake = <<<'PHP'
        #!/usr/bin/env php
        <?php
        file_put_contents(getenv('CWM_TEST_CAPTURE_PATH'), json_encode(['argv' => $argv, 'cwd' => getcwd()]) . "\n", FILE_APPEND);
        if (($argv[1] ?? '') !== 'exec') {
            exit(0);
        }
        $line  = $argv[2] ?? '';
        $local = static fn (string $path): string => getcwd() . substr($path, strlen('/var/www/html'));
        if (preg_match("#^'test' '-f' '([^']+)'$#", $line, $m)) {
            exit(getenv('CWM_TEST_NEVER_VISIBLE') ? 1 : (is_file($local($m[1])) ? 0 : 1));
        }
        if (preg_match("#'extension:install' '--path=([^']+)'#", $line, $m)) {
            if (!is_file($local($m[1]))) {
                fwrite(STDERR, "fake ddev: no zip at {$m[1]}\n");
                exit(9);
            }
            echo "fake ddev: installed from {$m[1]}\n";
            exit(0);
        }
        echo "fake ddev: ran {$line}\n";
        exit(0);
        PHP;
        file_put_contents($bin . '/ddev', $fake);
        chmod($bin . '/ddev', 0o755);

        putenv('PATH=' . $bin . PATH_SEPARATOR . $this->originalPath);
        putenv('CWM_TEST_CAPTURE_PATH=' . $this->capturePath);
    }

    /**
     * @return list<array{argv: list<string>, cwd: string}>
     */
    private function readCapturedCalls(): array
    {
        self::assertFileExists($this->capturePath, 'the stand-in ddev should have been called');

        $calls = [];

        foreach (explode("\n", (string) file_get_contents($this->capturePath)) as $line) {
            if (trim($line) !== '') {
                $calls[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return $calls;
    }

    /**
     * @return list<string>
     */
    private function readCapturedArgv(): array
    {
        self::assertFileExists($this->capturePath, 'stub should have captured argv');

        $lines = array_values(array_filter(
            explode("\n", (string) file_get_contents($this->capturePath)),
            static fn (string $l): bool => trim($l) !== '',
        ));
        $last  = end($lines);
        self::assertIsString($last);

        $decoded = json_decode($last, true);
        self::assertIsArray($decoded);

        return array_map(static fn ($a): string => (string) $a, $decoded);
    }

    private function rrmdir(string $path): void
    {
        if (!is_dir($path) && !is_link($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($path);
    }
}
