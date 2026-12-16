<?php

namespace ReachFixture\Concerns;

trait ChecksLedgers
{
    protected function authorizeLedgers(): void
    {
        abort_if(! $this->mayManageLedgers(), 403);
    }

    protected function mayManageLedgers(): bool
    {
        return auth()->user()->can('ledgers.manage');
    }
}
