<?php

declare(strict_types=1);

namespace Mapin\Functional;

use Mapin\Functional\Contracts\AccessProvider;

/**
 * The generic provider (SPEC.md section 4.3): reads the route's own middleware and nothing else.
 * `can:ability` (and the class form `Illuminate\Auth\Middleware\Authorize:ability`) becomes a
 * permission with source `can`; `permission:a|b` of the Spatie package, and its class form,
 * becomes one permission per name with source `spatie`. `role:` becomes a role (a role is not a
 * permission); `role_or_permission:` becomes roles with source `spatie_either`, because the list
 * does not say which half the host meant.
 *
 * It reports no module. What a module is differs from one host to the next, so a module comes from
 * a provider the host registers.
 */
final class DefaultAccessProvider implements AccessProvider
{
    public function accessFor(RouteInfo $route): AccessInfo
    {
        $permissions = [];
        $roles = [];
        $handled = [];
        foreach ($route->middleware as $middleware) {
            $middleware = (string) $middleware;
            $colon = strpos($middleware, ':');
            if ($colon === false) {
                continue;
            }
            $name = substr($middleware, 0, $colon);
            $arguments = substr($middleware, $colon + 1);
            $isRole = $name === 'role' || str_ends_with($name, '\\RoleMiddleware');
            $isEither = $name === 'role_or_permission' || str_ends_with($name, '\\RoleOrPermissionMiddleware');

            if ($isRole || $isEither) {
                $handled[] = $middleware;
                foreach (preg_split('/[|,]/', $arguments) ?: [] as $role) {
                    $role = trim($role);
                    if ($role !== '') {
                        $roles[$role] ??= new RoleRef($role, $isEither ? 'spatie_either' : 'spatie');
                    }
                }
            } elseif ($name === 'can' || str_ends_with($name, '\\Authorize')) {
                $handled[] = $middleware;
                // `can:ability,Model`: only the first argument is the ability, the rest is the model.
                $ability = trim(explode(',', $arguments)[0]);
                if ($ability !== '') {
                    $permissions[$ability] ??= new PermissionRef($ability, PermissionRef::SOURCE_CAN);
                }
            } elseif ($name === 'permission' || str_ends_with($name, '\\PermissionMiddleware')) {
                $handled[] = $middleware;
                foreach (preg_split('/[|,]/', $arguments) ?: [] as $permission) {
                    $permission = trim($permission);
                    if ($permission !== '') {
                        $permissions[$permission] ??= new PermissionRef($permission, PermissionRef::SOURCE_SPATIE);
                    }
                }
            }
        }

        return new AccessInfo([], array_values($permissions), array_values($roles), $handled);
    }
}
