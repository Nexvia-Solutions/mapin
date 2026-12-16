<?php

declare(strict_types=1);

namespace ConstantsFixture;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class BaseDesk
{
    use AuthorizesRequests;

    protected const AUDIT = 'desk.audit';
}
