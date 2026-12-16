<?php

declare(strict_types=1);

namespace Mapin\Functional\Declared;

use Illuminate\Contracts\Config\Repository;

/**
 * The rows of one declared array (a menu, an ACL, a module map), read the way its mapping says
 * (SPEC.md section 4.3, "Declared arrays"). The array is read from the booted configuration when
 * the mapping names a `config` key that holds one, which also catches what several packages merge
 * into the same key; otherwise from the `files` it names, parsed as literal arrays without running
 * them.
 *
 * Every row gets its parent from, in this order: the row it is nested in (`children`), a field that
 * holds the parent's key (`parent` => 'field_name'), or, by default (`parent` => 'dotted'), the
 * longest dotted prefix of its key that is the key of another row: `sales.orders` is a child of
 * `sales`. `parent` => null turns the last two off.
 */
final class DeclaredRows
{
    /**
     * @param  array<string,mixed>  $map
     * @return list<array{id:int, key:?string, parent:?int, row:array<array-key,mixed>}> in declared order
     */
    public static function read(array $map, ?Repository $config, string $root): array
    {
        return self::flatten(self::source($map, $config, $root), $map);
    }

    /**
     * @param  array<string,mixed>  $map
     * @return array<array-key, mixed>
     */
    private static function source(array $map, ?Repository $config, string $root): array
    {
        if (is_string($map['config'] ?? null) && $map['config'] !== '' && $config !== null) {
            $value = $config->get($map['config']);
            if (is_array($value) && $value !== []) {
                return $value;
            }
        }

        $data = [];
        $realRoot = realpath($root);
        foreach ((array) ($map['files'] ?? []) as $pattern) {
            if (! is_string($pattern) || $pattern === '' || str_starts_with($pattern, '/') || str_contains($pattern, '..')) {
                continue;
            }
            $files = glob(rtrim($root, '/').'/'.$pattern) ?: [];
            sort($files);
            foreach ($files as $file) {
                // A link inside the project can point anywhere: what is read is where it lands.
                $real = realpath($file);
                if ($realRoot === false || $real === false || ! str_starts_with($real, rtrim($realRoot, '/').'/')) {
                    continue;
                }
                foreach (LiteralArrayFile::read($real) ?? [] as $key => $value) {
                    if (is_int($key)) {
                        $data[] = $value;
                    } else {
                        $data[$key] = $value;
                    }
                }
            }
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string,mixed>  $map
     * @return list<array{id:int, key:?string, parent:?int, row:array<array-key,mixed>}>
     */
    private static function flatten(array $data, array $map): array
    {
        $keyField = (string) ($map['key'] ?? 'key');
        $childrenField = array_key_exists('children', $map) ? $map['children'] : 'children';
        $parentRule = array_key_exists('parent', $map) ? $map['parent'] : 'dotted';

        /** @var list<array{id:int, key:?string, parent:?int, nested:bool, row:array<array-key,mixed>}> $rows */
        $rows = [];
        $walk = function (array $items, ?int $parent) use (&$walk, &$rows, $keyField, $childrenField): void {
            foreach ($items as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $key = $row[$keyField] ?? (is_string($index) ? $index : null);
                $id = count($rows);
                $rows[] = [
                    'id' => $id,
                    'key' => is_scalar($key) && (string) $key !== '' ? (string) $key : null,
                    'parent' => $parent,
                    'nested' => $parent !== null,
                    'row' => $row,
                ];
                if (is_string($childrenField) && is_array($row[$childrenField] ?? null)) {
                    $walk($row[$childrenField], $id);
                }
            }
        };
        $walk($data, null);

        $idByKey = [];
        foreach ($rows as $row) {
            if ($row['key'] !== null) {
                $idByKey[$row['key']] ??= $row['id'];
            }
        }
        foreach ($rows as $i => $row) {
            if ($row['nested'] || $row['key'] === null || $parentRule === null) {
                continue;
            }
            $rows[$i]['parent'] = $parentRule === 'dotted'
                ? self::dottedParent($row['key'], $idByKey)
                : self::fieldParent($row, (string) $parentRule, $idByKey);
        }

        return array_map(static fn (array $r): array => ['id' => $r['id'], 'key' => $r['key'], 'parent' => $r['parent'], 'row' => $r['row']], $rows);
    }

    /** @param array<string,int> $idByKey */
    private static function dottedParent(string $key, array $idByKey): ?int
    {
        $prefix = $key;
        while (($dot = strrpos($prefix, '.')) !== false) {
            $prefix = substr($prefix, 0, $dot);
            if (isset($idByKey[$prefix])) {
                return $idByKey[$prefix];
            }
        }

        return null;
    }

    /**
     * @param  array{id:int, key:?string, parent:?int, nested:bool, row:array<array-key,mixed>}  $row
     * @param  array<string,int>  $idByKey
     */
    private static function fieldParent(array $row, string $field, array $idByKey): ?int
    {
        $parent = $row['row'][$field] ?? null;
        $id = is_scalar($parent) ? ($idByKey[(string) $parent] ?? null) : null;

        return $id !== $row['id'] ? $id : null;
    }

    /**
     * A field of a row as a non-empty string (the first one, when it holds a list), or null.
     *
     * @param  array<array-key, mixed>  $row
     */
    public static function string(array $row, ?string $field): ?string
    {
        if ($field === null) {
            return null;
        }
        $value = $row[$field] ?? null;
        if (is_array($value)) {
            $value = $value[array_key_first($value)] ?? null;
        }

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * Every non-empty string in a field that may hold one or a list.
     *
     * @param  array<array-key, mixed>  $row
     * @return string[]
     */
    public static function strings(array $row, ?string $field): array
    {
        if ($field === null) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($v): ?string => is_scalar($v) && (string) $v !== '' ? (string) $v : null, (array) ($row[$field] ?? [])),
            static fn (?string $v): bool => $v !== null,
        ));
    }
}
