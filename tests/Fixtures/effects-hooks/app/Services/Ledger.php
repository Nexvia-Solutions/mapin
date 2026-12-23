<?php

namespace HooksFixture\Services;

use HooksFixture\Models\Entry;

class Ledger
{
    public function record(int $accountId, float $amount, ?string $kind = null): Entry
    {
        return Entry::create(['account_id' => $accountId, 'amount' => $amount, 'kind' => $kind]);
    }

    public function fee(Entry $entry): void
    {
        $this->record($entry->account_id, -1, 'fee');
    }
}
