<?php

namespace JourneyFixture\Console;

use Illuminate\Console\Command;
use JourneyFixture\Models\Bin;

class CountBins extends Command
{
    protected $signature = 'bins:count';

    public function handle(): int
    {
        $this->info((string) Bin::where('status', 'open')->count());

        return 0;
    }
}
