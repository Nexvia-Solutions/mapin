<?php

namespace JourneyFixture\Services;

use JourneyFixture\Models\Bin;

class BinReport
{
    public function rows()
    {
        return Bin::whereDate('closed_at', today())->get();
    }
}
