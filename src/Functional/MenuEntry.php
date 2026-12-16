<?php

declare(strict_types=1);

namespace Mapin\Functional;

/**
 * One entry of the host's navigation menu, as a MenuProvider hands it over. An entry opens
 * something (`route` is a route name, `url` a path or absolute URL), groups other entries
 * (`children`), or both; a header with neither is fine too.
 */
final class MenuEntry
{
    /** @param MenuEntry[] $children */
    public function __construct(
        public readonly string $label,
        public readonly ?string $route = null,
        public readonly ?string $url = null,
        public readonly ?string $icon = null,
        public readonly array $children = [],
    ) {}
}
