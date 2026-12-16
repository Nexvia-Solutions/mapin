<?php

declare(strict_types=1);

namespace Mapin\Functional;

/** What an AccessProvider is told about a route: the facts Mapin already has, not the router object. */
final class RouteInfo
{
    /** @param string[] $middleware the route's middleware as written (`can:edit-orders`, `auth`, ...) */
    public function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly ?string $name,
        public readonly array $middleware,
        public readonly ?string $action,
    ) {}
}
