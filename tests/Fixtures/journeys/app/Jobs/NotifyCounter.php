<?php

namespace JourneyFixture\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class NotifyCounter implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public int $binId) {}

    public function handle(): void {}
}
