<?php

declare(strict_types=1);

namespace Mapin\Functional;

final class AccessInfo
{
    /**
     * @param  ModuleRef[]  $modules
     * @param  PermissionRef[]  $permissions
     */
    public function __construct(
        public readonly array $modules = [],
        public readonly array $permissions = [],
    ) {}
}
