<?php

namespace JourneyFixture\Services;

use JourneyFixture\Models\Bin;

class BinReport
{
    public function rows()
    {
        return Bin::whereDate('check_date', today())->get();
    }
}
