<?php

declare(strict_types=1);

namespace Mapin\Functional;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Translation\Translator;
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Functional\Contracts\MenuProvider;
use Mapin\Functional\Declared\DeclaredRows;
use Mapin\Functional\Declared\Labels;

/**
 * A menu the application declares in an array, read through the mapping in
 * `config('mapin.functional.declared_menus')` (SPEC.md section 4.3, "Declared arrays"). Mapin
 * still guesses no menu: with no mapping this returns nothing. One mapping per array:
 *
 *     ['config' => 'menu.admin', 'files' => ['config/menu.php'],
 *      'key' => 'key', 'label' => 'label', 'route' => 'route', 'url' => 'url', 'icon' => 'icon',
 *      'sort' => null, 'parent' => 'dotted', 'children' => 'children']
 *
 * `config` or `files` says where the array is; every other field has the default shown. Siblings
 * keep the declared order unless the mapping names a `sort` field.
 */
final class DeclaredMenuProvider implements MenuProvider
{
    public function __construct(
        private readonly ?Repository $config = null,
        private readonly ?Translator $translator = null,
    ) {}

    public function menu(ExtractionContext $ctx): array
    {
        $labels = Labels::make($this->translator, $ctx->projectRoot, $this->locale());
        $entries = [];
        foreach ((array) ($this->config?->get('mapin.functional.declared_menus', []) ?? []) as $map) {
            if (is_array($map)) {
                $entries = [...$entries, ...$this->tree($map, $ctx->projectRoot, $labels)];
            }
        }

        return $entries;
    }

    /**
     * @param  array<string,mixed>  $map
     * @return MenuEntry[]
     */
    private function tree(array $map, string $root, Labels $labels): array
    {
        $rows = DeclaredRows::read($map, $this->config, $root);
        $children = [];
        foreach ($rows as $row) {
            $children[$row['parent'] ?? -1][] = $row;
        }

        $field = static fn (string $name, ?string $default): ?string => array_key_exists($name, $map) ? (is_string($map[$name]) ? $map[$name] : null) : $default;
        $labelField = $field('label', 'label');
        $routeField = $field('route', 'route');
        $urlField = $field('url', 'url');
        $iconField = $field('icon', 'icon');
        $sortField = $field('sort', null);

        $build = function (int $parent) use (&$build, $children, $labels, $labelField, $routeField, $urlField, $iconField, $sortField): array {
            $siblings = $children[$parent] ?? [];
            if ($sortField !== null) {
                // usort is stable since PHP 8.0: equal sort values keep the declared order.
                usort($siblings, static fn (array $a, array $b): int => (float) ($a['row'][$sortField] ?? 0) <=> (float) ($b['row'][$sortField] ?? 0));
            }
            $entries = [];
            foreach ($siblings as $row) {
                $label = $labels->of(DeclaredRows::string($row['row'], $labelField)) ?? $row['key'];
                if ($label === null) {
                    continue;
                }
                $entries[] = new MenuEntry(
                    $label,
                    route: DeclaredRows::string($row['row'], $routeField),
                    url: DeclaredRows::string($row['row'], $urlField),
                    icon: DeclaredRows::string($row['row'], $iconField),
                    children: $build($row['id']),
                );
            }

            return $entries;
        };

        return $build(-1);
    }

    private function locale(): ?string
    {
        $locale = $this->config?->get('mapin.functional.locale');

        return is_string($locale) && $locale !== '' ? $locale : null;
    }
}
