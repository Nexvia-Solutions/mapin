<?php

namespace JourneyFixture\Observers;

use JourneyFixture\Jobs\NotifyKeeper;
use JourneyFixture\Models\Move;
use JourneyFixture\Models\Trail;

class MoveObserver
{
    public function created(Move $move): void
    {
        Trail::create(['what' => 'move.created']);
        NotifyKeeper::dispatch($move->bin_id);
    }
}
