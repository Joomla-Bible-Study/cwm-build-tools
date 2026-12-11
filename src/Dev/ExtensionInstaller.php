<?php

declare(strict_types=1);

namespace CWM\BuildTools\Dev;

/**
 * Result of an ExtensionInstaller operation. `exitCode` 0 means the
 * Joomla CLI exited cleanly; any non-zero is a failed install.
 *
 * `stdout` is captured for surfacing the installed extension id when
 * Joomla logs it; `stderr` carries the failure cause.
 */
final class InstallResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
    ) {
    }
}

/**
 * Install (or upgrade) a built Joomla extension zip into a Joomla site by
 * shelling out to Joomla's bundled CLI. Distinct from JoomlaInstaller,
 * which installs Joomla itself.
 *
 * Modern Joomla (5.x / 6.x) exposes:
 *   php <joomlaRoot>/cli/joomla.php extension:install --path=<zip>
 * Note the named `--path=` flag — there is no positional form and no
 * `extension:installfile` command (that name only existed in older
 * tutorials; it never shipped in J5+).
 *
 * Upgrade-over-existing is handled by the same `extension:install` call:
 * Installer::setupInstall() detects an existing element by manifest
 * (type, element, folder, client) and routes the call to the adapter's
 * update() path automatically. There is no separate `extension:update`
 * CLI command in J5/J6 — only `core:update` for Joomla itself.
 *
 * `proc_open` is invoked in array-arg form so no shell interprets the
 * arguments. This is a project-wide guardrail (see CLAUDE.md): shell
 * metacharacters in the zip path or Joomla root must NEVER be expanded.
 *
 * A DDEV site (one with `.ddev/config.yaml` at its root) runs the CLI inside
 * its container through `ddev exec`, because its configuration.php names a
 * database host only the container can resolve. See {@see JoomlaCli}. A zip
 * outside the site is copied into a folder of its own under the site's `tmp/`
 * first, where the container can read it, and the folder is removed afterwards.
 */
final class ExtensionInstaller
{
    /**
     * @param  bool                    $verbose               Echo each command and its output.
     * @param  int                     $containerWaitSeconds  How long a zip copied into a DDEV site may take to reach the container.
     * @param  (\Closure(int): void)|null  $sleep             Waits between checks; injectable so tests need not sleep.
     */
    public function __construct(
        private readonly bool $verbose = false,
        private readonly int $containerWaitSeconds = 30,
        private readonly ?\Closure $sleep = null,
    ) {
    }

    /**
     * Install (or upgrade-over-existing) the zip at $zipPath into the
     * Joomla site at $joomlaRoot. Returns an InstallResult describing
     * the outcome — callers decide whether to bail or continue.
     */
    public function install(string $zipPath, string $joomlaRoot): InstallResult
    {
        $cliEntry = $joomlaRoot . '/cli/joomla.php';

        if (!is_file($cliEntry)) {
            return new InstallResult(
                ok: false,
                exitCode: 127,
                stdout: '',
                stderr: "Joomla CLI not found at {$cliEntry}",
            );
        }

        if (!is_file($zipPath)) {
            return new InstallResult(
                ok: false,
                exitCode: 2,
                stdout: '',
                stderr: "Extension zip not found at {$zipPath}",
            );
        }

        $cli = new JoomlaCli($joomlaRoot, PHP_BINARY);

        if (!$cli->inContainer()) {
            return $this->run($cli->command(['extension:install', '--path=' . $zipPath, '--no-interaction']));
        }

        // A zip outside the site goes into a folder of its own under tmp/. Joomla's
        // extension:install deletes tmp/<archive name> when it finishes and unpacks
        // beside the archive, so in its own folder the copy is never Joomla's to
        // delete, and the unpacked files stay inside the site.
        $stagedDir = null;
        $path      = $cli->pathFor($zipPath);

        if ($path === null) {
            $stagedDir = $joomlaRoot . '/tmp/cwm-install-' . bin2hex(random_bytes(4));
            $staged    = $stagedDir . '/' . basename($zipPath);

            if (!is_dir($joomlaRoot . '/tmp') || !@mkdir($stagedDir, 0o755) || !@copy($zipPath, $staged)) {
                $this->removeTree($stagedDir);

                return new InstallResult(
                    ok: false,
                    exitCode: 1,
                    stdout: '',
                    stderr: "Could not copy {$zipPath} into {$joomlaRoot}/tmp, where the site's DDEV container can read it.",
                );
            }

            $path = (string) $cli->pathFor($staged);
        }

        try {
            if (!$this->reachesContainer($cli, $joomlaRoot, $path)) {
                return new InstallResult(
                    ok: false,
                    exitCode: 1,
                    stdout: '',
                    stderr: "{$path} did not appear inside the site's DDEV container within {$this->containerWaitSeconds} seconds. "
                        . "If the project uses Mutagen, run `ddev mutagen sync` in {$joomlaRoot} and try again.",
                );
            }

            return $this->run($cli->command(['extension:install', '--path=' . $path, '--no-interaction']), $joomlaRoot);
        } finally {
            if ($stagedDir !== null) {
                $this->removeTree($stagedDir);
            }
        }
    }

    /**
     * Delete $dir and everything in it. A link is removed, never followed, so a
     * link inside cannot lead the deletion out of the folder.
     */
    private function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }

        if (!is_dir($dir)) {
            return;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $this->removeTree($dir . '/' . $entry);
        }

        @rmdir($dir);
    }

    /**
     * Remove an installed extension by its integer extension_id. Joomla's
     * `extension:remove` takes the numeric id (NOT name), and the `locked`
     * column blocks removal of core extensions with exit code 4.
     */
    public function uninstall(int $extensionId, string $joomlaRoot): InstallResult
    {
        $cliEntry = $joomlaRoot . '/cli/joomla.php';

        if (!is_file($cliEntry)) {
            return new InstallResult(
                ok: false,
                exitCode: 127,
                stdout: '',
                stderr: "Joomla CLI not found at {$cliEntry}",
            );
        }

        $cli = new JoomlaCli($joomlaRoot, PHP_BINARY);

        return $this->run(
            $cli->command(['extension:remove', (string) $extensionId, '--no-interaction']),
            $cli->inContainer() ? $joomlaRoot : null
        );
    }

    /**
     * Whether $path, a container path, can be seen inside the site's DDEV
     * container yet. A zip copied in on this machine shows up at once on a plain
     * mount, but only after a sync when the project uses Mutagen.
     */
    private function reachesContainer(JoomlaCli $cli, string $joomlaRoot, string $path): bool
    {
        $sleep = $this->sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };

        for ($waited = 0; $waited <= $this->containerWaitSeconds; $waited++) {
            if ($this->run($cli->containerCommand(['test', '-f', $path]), $joomlaRoot)->ok) {
                return true;
            }

            if ($waited < $this->containerWaitSeconds) {
                $sleep(1);
            }
        }

        return false;
    }

    /**
     * Run a command via proc_open in array-arg form (no shell). Captures
     * stdout/stderr separately so a caller can show the failure cause
     * without burying it in the success log.
     *
     * @param  list<string>  $argv
     * @param  string|null   $cwd   Working directory; a DDEV site's root, so `ddev` finds its project.
     */
    private function run(array $argv, ?string $cwd = null): InstallResult
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes   = [];
        $process = proc_open($argv, $descriptors, $pipes, $cwd);

        if (!is_resource($process)) {
            return new InstallResult(
                ok: false,
                exitCode: 1,
                stdout: '',
                stderr: 'Failed to spawn process: ' . implode(' ', $argv),
            );
        }

        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit = proc_close($process);

        if ($this->verbose) {
            echo "+ " . implode(' ', $argv) . "\n";

            if ($stdout !== '') {
                echo $stdout;
            }

            if ($stderr !== '') {
                fwrite(\STDERR, $stderr);
            }
        }

        return new InstallResult(
            ok: $exit === 0,
            exitCode: $exit,
            stdout: $stdout,
            stderr: $stderr,
        );
    }
}
