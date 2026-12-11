<?php

declare(strict_types=1);

namespace CWM\BuildTools\Site;

/**
 * Resolves a path that may not exist yet to the form `Linker` will see.
 *
 * `Linker::link()` writes relative links from `realpath()`ed ends. A site path
 * typed through a symlink (macOS `/var` is `/private/var`, and a Sites folder
 * is often linked onto another volume) would otherwise share no ancestor with
 * the real source path, and the mounts would be planned for a layout that does
 * not exist.
 */
final class PathResolver
{
    /**
     * Absolute, symlink-free form of $path. Segments that do not exist yet are
     * kept as written and appended to the resolved deepest parent that does.
     */
    public function canonical(string $path, ?string $cwd = null): string
    {
        if ($path === '') {
            throw new \InvalidArgumentException('Path must not be empty.');
        }

        if ($path[0] !== '/') {
            $path = rtrim($cwd ?? (getcwd() ?: '/'), '/') . '/' . $path;
        }

        $missing = [];
        $probe   = rtrim($path, '/');

        while ($probe !== '' && !file_exists($probe)) {
            array_unshift($missing, basename($probe));
            $probe = \dirname($probe);

            if ($probe === '/') {
                break;
            }
        }

        $real = $probe === '' || $probe === '/' ? '/' : realpath($probe);

        if ($real === false) {
            throw new \InvalidArgumentException(\sprintf('Cannot resolve "%s".', $path));
        }

        $segments = array_filter(
            array_merge(explode('/', $real), $missing),
            static fn (string $s): bool => $s !== '' && $s !== '.'
        );

        $out = [];

        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($out);

                continue;
            }

            $out[] = $segment;
        }

        return '/' . implode('/', $out);
    }

    /**
     * Where a site lives when `--path` is not given.
     *
     * A test site goes in the developer's folder for test sites: $sitesDir (from
     * `CWM_SITES_DIR`), or `~/Sites-Tests`. Its installed copy needs nothing
     * from the project, so one folder can hold every project's test sites, and
     * that is one folder to keep out of backup, sync and real-time scanning. A
     * dev site goes beside the project, where the links `cwm-link` writes resolve.
     *
     * @param  string       $id           The site id.
     * @param  string       $role         `dev` or `test`.
     * @param  string       $projectRoot  Absolute path of the project.
     * @param  string|null  $sitesDir     The folder for test sites; a leading `~/` means $home.
     * @param  string       $home         The developer's home folder.
     */
    public function defaultSitePath(string $id, string $role, string $projectRoot, ?string $sitesDir, string $home): string
    {
        if ($role !== 'test') {
            return \dirname($projectRoot) . '/' . $id;
        }

        $home = rtrim($home, '/');
        $dir  = $sitesDir !== null && $sitesDir !== '' ? $sitesDir : $home . '/Sites-Tests';

        if ($dir === '~' || str_starts_with($dir, '~/')) {
            $dir = $home . substr($dir, 1);
        }

        return rtrim($dir, '/') . '/' . $id;
    }
}
