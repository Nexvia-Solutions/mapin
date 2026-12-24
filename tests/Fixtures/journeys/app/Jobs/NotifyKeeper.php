<?php

namespace JourneyFixture\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class NotifyKeeper implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public int $binId) {}

    public function handle(): void {}
}
