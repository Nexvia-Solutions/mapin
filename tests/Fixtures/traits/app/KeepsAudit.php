<?php

namespace TraitsFixture;

use Illuminate\Support\Facades\Gate;

trait KeepsAudit
{
    protected function auditShelf(): void
    {
        Gate::authorize('shelves.audit');
    }
}
