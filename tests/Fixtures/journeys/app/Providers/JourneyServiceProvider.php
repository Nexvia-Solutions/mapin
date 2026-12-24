<?php

namespace JourneyFixture\Providers;

use Illuminate\Support\ServiceProvider;
use JourneyFixture\Models\Move;
use JourneyFixture\Observers\MoveObserver;

class JourneyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Move::observe(MoveObserver::class);
    }
}
