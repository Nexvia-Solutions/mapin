<?php

declare(strict_types=1);

namespace Mapin\Functional;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Translation\Translator;
use Mapin\Functional\Contracts\AccessProvider;
use Mapin\Functional\Declared\DeclaredRows;
use Mapin\Functional\Declared\Labels;

/**
 * Permissions (or modules, or roles) the application declares in an array that lists the routes
 * each one covers, read through the mapping in `config('mapin.functional.declared_access')`
 * (SPEC.md section 4.3, "Declared arrays"). One mapping per array:
 *
 *     ['config' => 'acl', 'files' => ['config/acl.php'], 'as' => 'permission',
 *      'key' => 'key', 'label' => 'label', 'route' => 'route', 'parent' => 'dotted',
 *      'children' => 'children', 'when_middleware' => ['admin']]
 *
 * `route` holds one route name or a list; a name with `*` is a pattern (`orders.*`). A declared
 * array is only a requirement on the routes that run the middleware that enforces it, so
 * `when_middleware` names it, and an entry counts only on a route that runs one of them; that
 * middleware is then reported as handled, whether or not the route is in the array. Without
 * `when_middleware` every route the array names counts.
 */
final class DeclaredAccessProvider implements AccessProvider
{
    /** @var list<array{as:string, when:string[], mechanism:string, exact:array<string, list<array{key:string, label:?string, parent:?string}>>, patterns:list<array{pattern:string, entry:array{key:string, label:?string, parent:?string}}>}>|null */
    private ?array $maps = null;

    public function __construct(
        private readonly ?Repository $config = null,
        private readonly ?Translator $translator = null,
        private readonly ?string $root = null,
    ) {}

    public function accessFor(RouteInfo $route): AccessInfo
    {
        $modules = [];
        $permissions = [];
        $roles = [];
        $handled = [];

        foreach ($this->maps() as $map) {
            if ($map['when'] !== []) {
                $enforcing = array_values(array_filter($route->middleware, static fn (string $m): bool => in_array(explode(':', $m, 2)[0], $map['when'], true)));
                if ($enforcing === []) {
                    continue;
                }
                $handled = [...$handled, ...$enforcing];
            }
            if ($route->name === null) {
                continue;
            }
            $entries = $map['exact'][$route->name] ?? [];
            foreach ($map['patterns'] as $pattern) {
                if (fnmatch($pattern['pattern'], $route->name)) {
                    $entries[] = $pattern['entry'];
                }
            }
            foreach ($entries as $entry) {
                match ($map['as']) {
                    'module' => $modules[$entry['key']] ??= new ModuleRef($entry['key'], $entry['label'], $map['mechanism']),
                    'role' => $roles[$entry['key']] ??= new RoleRef($entry['key'], PermissionRef::SOURCE_DECLARED, $map['mechanism']),
                    default => $permissions[$entry['key']] ??= new PermissionRef($entry['key'], PermissionRef::SOURCE_DECLARED, $map['mechanism'], $entry['label'], $entry['parent']),
                };
            }
        }

        return new AccessInfo(array_values($modules), array_values($permissions), array_values($roles), array_values(array_unique($handled)));
    }

    /** @return list<array{as:string, when:string[], mechanism:string, exact:array<string, list<array{key:string, label:?string, parent:?string}>>, patterns:list<array{pattern:string, entry:array{key:string, label:?string, parent:?string}}>}> */
    private function maps(): array
    {
        if ($this->maps !== null) {
            return $this->maps;
        }

        $root = $this->root ?? (function_exists('base_path') ? base_path() : (string) getcwd());
        $locale = $this->config?->get('mapin.functional.locale');
        $labels = Labels::make($this->translator, $root, is_string($locale) && $locale !== '' ? $locale : null);

        $this->maps = [];
        foreach ((array) ($this->config?->get('mapin.functional.declared_access', []) ?? []) as $map) {
            if (! is_array($map)) {
                continue;
            }
            $field = static fn (string $name, ?string $default): ?string => array_key_exists($name, $map) ? (is_string($map[$name]) ? $map[$name] : null) : $default;
            $rows = DeclaredRows::read($map, $this->config, $root);
            $keyById = [];
            foreach ($rows as $row) {
                $keyById[$row['id']] = $row['key'];
            }

            $exact = [];
            $patterns = [];
            foreach ($rows as $row) {
                if ($row['key'] === null) {
                    continue;
                }
                $entry = [
                    'key' => $row['key'],
                    'label' => $labels->of(DeclaredRows::string($row['row'], $field('label', 'label'))),
                    'parent' => $row['parent'] !== null ? $keyById[$row['parent']] : null,
                ];
                foreach (DeclaredRows::strings($row['row'], $field('route', 'route')) as $name) {
                    if (str_contains($name, '*')) {
                        $patterns[] = ['pattern' => $name, 'entry' => $entry];
                    } else {
                        $exact[$name][] = $entry;
                    }
                }
            }

            $as = is_string($map['as'] ?? null) && in_array($map['as'], ['permission', 'module', 'role'], true) ? $map['as'] : 'permission';
            $this->maps[] = [
                'as' => $as,
                'when' => array_values(array_filter((array) ($map['when_middleware'] ?? []), 'is_string')),
                'mechanism' => is_string($map['mechanism'] ?? null) && $map['mechanism'] !== '' ? $map['mechanism'] : 'declared',
                'exact' => $exact,
                'patterns' => $patterns,
            ];
        }

        return $this->maps;
    }
}
