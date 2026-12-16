<?php

namespace ReachFixture;

use ReachFixture\Concerns\ChecksLedgers;
use ReachFixture\Support\LedgerAccess;

class LedgerController
{
    use ChecksLedgers;

    public function index(): string
    {
        $this->authorizeLedgers();

        return 'ledgers';
    }

    public function export(): string
    {
        LedgerAccess::ensureExport();

        return 'export';
    }

    public function archive(): string
    {
        abort_unless($this->member()->hasLedgerAccess('ledgers'), 403);

        return 'archive';
    }

    private function member(): Member
    {
        return auth()->user();
    }
}
