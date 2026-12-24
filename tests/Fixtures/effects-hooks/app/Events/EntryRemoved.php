<?php

namespace HooksFixture\Events;

use HooksFixture\Models\Entry;

class EntryRemoved
{
    public function __construct(public Entry $entry) {}
}
