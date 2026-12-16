<?php

declare(strict_types=1);

namespace Mapin\Support;

/**
 * Which directories hold the application's own code, beyond the configured `paths`. An app that
 * keeps its modules in `packages/` or `Modules/` declares them in its composer.json autoload, and
 * its views wherever it calls `loadViewsFrom()`. With only the default paths, Mapin indexed 37 of
 * the 3,417 files of one such app and said nothing about it (found 2026-12-15).
 */
final class ProjectPaths
{
    /** Never added on their own: dependencies, seeders and factories, and tests are not the running app. */
    private const SKIPPED_PREFIXES = ['vendor/', 'node_modules/', 'database/', 'tests/', 'storage/'];

    /**
     * Directories and files the root composer.json autoloads (`psr-4`, `psr-0`, `classmap`,
     * `files`), relative to the project. `autoload-dev` is left out.
     *
     * @return string[]
     */
    public static function fromComposer(string $root): array
    {
        $file = rtrim($root, '/').'/composer.json';
        $json = is_file($file) ? file_get_contents($file) : false;
        $composer = is_string($json) ? json_decode($json, true) : null;
        $autoload = is_array($composer) && is_array($composer['autoload'] ?? null) ? $composer['autoload'] : [];

        $paths = [];
        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach ((array) ($autoload[$standard] ?? []) as $dirs) {
                foreach ((array) $dirs as $dir) {
                    $paths[] = (string) $dir;
                }
            }
        }
        foreach (['classmap', 'files'] as $list) {
            foreach ((array) ($autoload[$list] ?? []) as $path) {
                $paths[] = (string) $path;
            }
        }

        $result = [];
        foreach ($paths as $path) {
            $path = self::normalize($path);
            if ($path === null || ! file_exists(rtrim($root, '/').'/'.$path)) {
                continue;
            }
            $result[] = $path;
        }

        return array_values(array_unique($result));
    }

    /**
     * The configured paths, then every candidate that none of them already covers, each once.
     *
     * @param  string[]  $configured
     * @param  string[]  $candidates
     * @return string[]
     */
    public static function merge(array $configured, array $candidates): array
    {
        $result = [];
        foreach ([...$configured, ...$candidates] as $path) {
            $path = self::normalize((string) $path, keepSkipped: in_array($path, $configured, true));
            if ($path === null || self::covered($path, $result)) {
                continue;
            }
            // A candidate that contains paths already listed replaces them, so nothing is walked twice.
            $result = array_values(array_filter($result, static fn (string $kept) => ! str_starts_with($kept.'/', $path.'/')));
            $result[] = $path;
        }

        return $result;
    }

    /** @param  string[]  $paths */
    private static function covered(string $path, array $paths): bool
    {
        foreach ($paths as $kept) {
            if ($path === $kept || str_starts_with($path, $kept.'/')) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $path, bool $keepSkipped = false): ?string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = (string) preg_replace('#^(\./)+#', '', $path);
        $path = rtrim($path, '/');
        if ($path === '' || $path === '.' || str_starts_with($path, '/') || str_contains($path, '..')) {
            // The project root itself, or something outside it: never a path to add on its own.
            return null;
        }
        if (! $keepSkipped) {
            foreach (self::SKIPPED_PREFIXES as $prefix) {
                if (str_starts_with($path.'/', $prefix)) {
                    return null;
                }
            }
        }

        return $path;
    }
}
