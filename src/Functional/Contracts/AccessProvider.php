<?php

declare(strict_types=1);

namespace Mapin\Functional\Contracts;

use Mapin\Functional\AccessInfo;
use Mapin\Functional\RouteInfo;

/**
 * Says which module(s) and permission(s) a screen's route asks for (SPEC.md section 4.3). Mapin
 * runs every configured provider for every screen and merges what they return, so a host adds its
 * own rules next to the generic one instead of replacing it.
 *
 * Same limit as MenuProvider: no business logic, no queries against the host database.
 */
interface AccessProvider
{
    public function accessFor(RouteInfo $route): AccessInfo;
}
