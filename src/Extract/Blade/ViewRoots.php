<?php

declare(strict_types=1);

namespace Mapin\Extract\Blade;

/**
 * Where an application's views live and the name each place gives them. A Blade file is named by
 * where it sits: `resources/views/orders/index.blade.php` is `orders.index`, and a file under a
 * directory a package registered with `loadViewsFrom($path, 'admin')` is `admin::...`, which is
 * how the code that renders it spells it. Without the second half, a view under
 * `packages/Acme/Admin/src/Resources/views/` got a name made of its path, nothing that rendered
 * `admin::` ever reached it, and the screen it belongs to had no fields (found 2026-12-15 on a
 * real open-source app whose views are all namespaced).
 */
final class ViewRoots
{
    /** What a build with no booted view finder assumes: the Laravel default, and nothing else. */
    public const DEFAULT = ['resources/views' => ''];

    /**
     * Reads the booted view finder: its plain paths (config('view.paths')) give names with no
     * prefix, its hints (`loadViewsFrom`) give `namespace::`. Paths outside the project are left
     * out. When two entries point at the same directory the first one wins: plain paths before
     * hints, hints in namespace order, so the answer does not depend on provider boot order.
     *
     * @return array<string,string> directory relative to the project => name prefix, longest first
     */
    public static function fromFinder(object $finder, string $root): array
    {
        $entries = [];
        if (method_exists($finder, 'getPaths')) {
            foreach ((array) $finder->getPaths() as $path) {
                $entries[] = [(string) $path, ''];
            }
        }
        if (method_exists($finder, 'getHints')) {
            $hints = (array) $finder->getHints();
            ksort($hints);
            foreach ($hints as $namespace => $paths) {
                foreach ((array) $paths as $path) {
                    $entries[] = [(string) $path, $namespace.'::'];
                }
            }
        }

        $rootReal = realpath($root);
        $roots = [];
        foreach ($entries as [$path, $prefix]) {
            $real = realpath($path);
            if ($rootReal === false || $real === false || ! str_starts_with($real.'/', rtrim($rootReal, '/').'/')) {
                continue;
            }
            $relative = trim(substr($real, strlen(rtrim($rootReal, '/'))), '/');
            if ($relative === '' || isset($roots[$relative])) {
                continue;
            }
            $roots[$relative] = $prefix;
        }

        return self::sorted($roots === [] ? self::DEFAULT : $roots);
    }

    /**
     * @param  array<string,string>  $roots
     * @return array<string,string>
     */
    public static function sorted(array $roots): array
    {
        uksort($roots, static fn (string $a, string $b) => [strlen($b), $a] <=> [strlen($a), $b]);

        return $roots;
    }

    /**
     * The view name of a Blade file: the deepest root it sits under decides the prefix. A file
     * under none keeps the name made of its whole path, as before.
     *
     * @param  array<string,string>  $roots  as fromFinder() returns them
     */
    public static function nameFor(string $relativePath, array $roots): string
    {
        $path = $relativePath;
        $prefix = '';
        foreach ($roots as $dir => $rootPrefix) {
            if (str_starts_with($relativePath, $dir.'/')) {
                $path = substr($relativePath, strlen($dir) + 1);
                $prefix = $rootPrefix;
                break;
            }
        }
        $path = (string) preg_replace('/\.blade\.php$/', '', $path);

        return $prefix.str_replace('/', '.', $path);
    }
}
