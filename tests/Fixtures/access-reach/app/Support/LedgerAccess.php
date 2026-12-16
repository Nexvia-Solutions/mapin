<?php

namespace ReachFixture\Support;

class LedgerAccess
{
    public static function ensureExport(): void
    {
        abort_unless(auth()->user()->can('ledgers.export'), 403);
    }
}
