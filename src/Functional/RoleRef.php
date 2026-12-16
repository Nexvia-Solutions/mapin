<?php

declare(strict_types=1);

namespace Mapin\Functional;

/** A role a route asks for (SPEC.md section 4.4). A role is not a permission, so it has its own node type. */
final class RoleRef
{
    /**
     * @param  string  $source  `spatie` for `role:`, `spatie_either` for `role_or_permission:` (the name may be a role or a permission), or whatever a host's provider reports
     * @param  string  $mechanism  what declared it, as written in the matrix (`middleware` by default)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $source = 'spatie',
        public readonly string $mechanism = 'middleware',
    ) {}
}
