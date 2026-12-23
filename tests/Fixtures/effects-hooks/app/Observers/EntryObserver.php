<?php

namespace HooksFixture\Observers;

use HooksFixture\Models\Entry;
use HooksFixture\Models\ObserverLog;

class EntryObserver
{
    public function created(Entry $entry): void
    {
        ObserverLog::create(['what' => 'created']);
    }

    public function updated(Entry $entry): void
    {
        ObserverLog::create(['what' => 'updated']);
    }

    public function saved(Entry $entry): void
    {
        ObserverLog::create(['what' => 'saved']);
    }
}
