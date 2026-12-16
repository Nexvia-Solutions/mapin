<?php

declare(strict_types=1);

namespace Mapin\Functional;

final class AccessInfo
{
    /**
     * @param  ModuleRef[]  $modules
     * @param  PermissionRef[]  $permissions
     * @param  RoleRef[]  $roles
     * @param  string[]  $handledMiddleware  middleware (as written on the route) this provider interpreted, even when it found nothing to report: a route whose only unknown middleware are all handled is not "unclassified"
     */
    public function __construct(
        public readonly array $modules = [],
        public readonly array $permissions = [],
        public readonly array $roles = [],
        public readonly array $handledMiddleware = [],
    ) {}
}
