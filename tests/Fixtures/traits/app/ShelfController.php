<?php

namespace TraitsFixture;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use TraitsFixture\Concerns\GuardsShelves;
use TraitsFixture\Concerns\StampsShelves;

class ShelfController
{
    use AuthorizesRequests;
    use GuardsShelves, StampsShelves;
    use KeepsAudit;

    public function index(): string
    {
        $this->ensureShelfAccess();

        return 'ok';
    }

    public function show(): string
    {
        $this->authorize(self::SHELF_PERMISSION);

        return 'ok';
    }

    public function stamp(): string
    {
        $this->stampShelf();

        return 'ok';
    }

    public function audit(): string
    {
        $this->auditShelf();

        return 'ok';
    }
}
