<?php

namespace EffectsFixture\Providers;

use EffectsFixture\Events\OrderPlaced;
use EffectsFixture\Listeners\IssueReceipt;
use EffectsFixture\Listeners\ReportSale;
use EffectsFixture\Models\Order;
use EffectsFixture\Observers\OrderObserver;
use Illuminate\Foundation\Support\Providers\EventServiceProvider;

class EffectsServiceProvider extends EventServiceProvider
{
    protected $listen = [
        OrderPlaced::class => [IssueReceipt::class, ReportSale::class],
    ];

    public function boot(): void
    {
        Order::observe(OrderObserver::class);
    }
}
