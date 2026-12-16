<?php

declare(strict_types=1);

namespace Mapin\Access;

/** One access control read from one call site (SPEC.md section 4.4). */
final class AccessCheck
{
    public const KIND_PERMISSION = 'permission';

    public const KIND_MODULE = 'module';

    public const KIND_ROLE = 'role';

    /** The ability is computed at runtime and no literal could be read. */
    public const KIND_DYNAMIC = 'dynamic';

    /** `Gate::define('name', ...)`: a declaration, not a check. */
    public const KIND_DEFINE = 'define';

    /** `$this->middleware('alias')` in a controller: a route middleware the router never sees. */
    public const KIND_MIDDLEWARE = 'middleware';

    /**
     * @param  string  $kind  one of the KIND_ constants
     * @param  string  $name  the permission, module, role or middleware; the printed expression for a dynamic one
     * @param  string  $mechanism  `authorize`, `gate`, `can`, `spatie_permission`, `spatie_role`, `controller_middleware` or `custom:<name>`
     * @param  string[]  $only  controller middleware only: the methods it is limited to
     * @param  string[]  $except  controller middleware only: the methods it skips
     * @param  string[]  $reads  lowercase classes whose constants were consulted to read the ability, so a change to one of them reads this call again
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly string $mechanism,
        public readonly int $line,
        public readonly ?string $action = null,
        public readonly ?string $model = null,
        public readonly array $only = [],
        public readonly array $except = [],
        public readonly array $reads = [],
    ) {}
}
