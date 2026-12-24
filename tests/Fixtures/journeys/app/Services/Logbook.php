<?php

namespace JourneyFixture\Services;

use JourneyFixture\Models\Bin;
use JourneyFixture\Models\Move;

/** One place that saves a move, called from two places of the same request. */
class Logbook
{
    public function record(Bin $bin, float $amount, string $kind): Move
    {
        $move = new Move(['bin_id' => $bin->id, 'amount' => $amount, 'kind' => $kind]);
        $move->save();

        return $move;
    }
}
