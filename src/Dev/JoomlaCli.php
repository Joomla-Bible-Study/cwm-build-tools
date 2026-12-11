<?php

declare(strict_types=1);

namespace CWM\BuildTools\Dev;

/**
 * Builds the command that runs a Joomla site's own CLI, `cli/joomla.php`,
 * either on this machine or inside the site's DDEV container.
 *
 * A DDEV site's configuration.php names its database by the container's own
 * hostname (`db`), which does not resolve on this machine, so Joomla's CLI has
 * to run inside the container. A site counts as a DDEV site when its root holds
 * `.ddev/config.yaml`. `ddev exec`, run from that root, starts in the
 * container's copy of it, {@see self::CONTAINER_ROOT}.
 */
final class JoomlaCli
{
    /** Where DDEV mounts the project root inside its web container. */
    public const CONTAINER_ROOT = '/var/www/html';

    /**
     * @param  string  $siteRoot  Absolute host path of the Joomla site.
     * @param  string  $php       PHP binary for a site that runs on this machine.
     */
    public function __construct(
        private readonly string $siteRoot,
        private readonly string $php = PHP_BINARY,
    ) {
    }

    /**
     * Whether the site runs in a DDEV container.
     */
    public function inContainer(): bool
    {
        return is_file($this->siteRoot . '/.ddev/config.yaml');
    }

    /**
     * The argv that runs `cli/joomla.php` with $arguments.
     *
     * Run it with the site root as the working directory, because `ddev exec`
     * finds its project from there. `ddev exec` hands its command to a shell
     * inside the container, so for a DDEV site the arguments are escaped into
     * one string. On this machine they stay separate argv entries, with no shell.
     *
     * @param  list<string>  $arguments
     *
     * @return list<string>
     */
    public function command(array $arguments): array
    {
        if ($this->inContainer()) {
            return ['ddev', 'exec', $this->shellLine(array_merge(['php', 'cli/joomla.php'], $arguments))];
        }

        return array_merge([$this->php, $this->siteRoot . '/cli/joomla.php'], $arguments);
    }

    /**
     * The argv that runs an arbitrary command inside the site's DDEV container,
     * for example `test -f <path>` to see whether a file has reached it.
     *
     * @param  list<string>  $argv
     *
     * @return list<string>
     */
    public function containerCommand(array $argv): array
    {
        return ['ddev', 'exec', $this->shellLine($argv)];
    }

    /**
     * The path the CLI sees for $hostPath.
     *
     * On this machine, the same path. For a DDEV site, its place under
     * {@see self::CONTAINER_ROOT}, or null when it lies outside the site and so
     * may not be visible inside the container at all.
     */
    public function pathFor(string $hostPath): ?string
    {
        if (!$this->inContainer()) {
            return $hostPath;
        }

        $root = rtrim($this->siteRoot, '/');

        if ($hostPath === $root) {
            return self::CONTAINER_ROOT;
        }

        if (str_starts_with($hostPath, $root . '/')) {
            return self::CONTAINER_ROOT . substr($hostPath, \strlen($root));
        }

        return null;
    }

    /**
     * $argv escaped into one line for the container's shell.
     *
     * @param  list<string>  $argv
     */
    private function shellLine(array $argv): string
    {
        return implode(' ', array_map('escapeshellarg', $argv));
    }
}
