<?php

namespace TraitsFixture\Concerns;

trait GuardsShelves
{
    protected const SHELF_PERMISSION = 'shelves.view';

    protected function ensureShelfAccess(): void
    {
        abort_unless(auth()->user()->can('shelves.manage'), 403);
    }
}
