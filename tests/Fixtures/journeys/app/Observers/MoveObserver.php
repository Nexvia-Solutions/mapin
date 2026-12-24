<?php

namespace JourneyFixture\Observers;

use JourneyFixture\Jobs\NotifyCounter;
use JourneyFixture\Models\Move;
use JourneyFixture\Models\Trail;

class MoveObserver
{
    public function created(Move $move): void
    {
        Trail::create(['what' => 'move.created']);
        NotifyCounter::dispatch($move->bin_id);
    }
}
