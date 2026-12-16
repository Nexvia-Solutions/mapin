<?php

declare(strict_types=1);

namespace Mapin\Tests\Support;

use Mapin\Functional\AccessInfo;
use Mapin\Functional\Contracts\AccessProvider;
use Mapin\Functional\ModuleRef;
use Mapin\Functional\RouteInfo;

/** Module by URI prefix, like a host that keeps a prefix-to-module map. */
final class FunctionalFixtureAccess implements AccessProvider
{
    public function accessFor(RouteInfo $route): AccessInfo
    {
        return str_starts_with($route->uri, 'orders') ? new AccessInfo([new ModuleRef('orders', 'Orders')]) : new AccessInfo;
    }
}
