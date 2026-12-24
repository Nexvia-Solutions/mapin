<?php

namespace HooksFixture\Listeners;

use HooksFixture\Events\EntryRemoved;
use HooksFixture\Models\Notice;

class NotifyRemoval
{
    public function handle(EntryRemoved $event): void
    {
        Notice::create(['text' => 'removed']);
    }
}
