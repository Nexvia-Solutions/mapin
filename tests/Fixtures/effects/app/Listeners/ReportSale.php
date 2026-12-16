<?php

namespace EffectsFixture\Listeners;

use EffectsFixture\Events\OrderPlaced;
use EffectsFixture\Models\SalesReport;
use Illuminate\Contracts\Queue\ShouldQueue;

class ReportSale implements ShouldQueue
{
    public function handle(OrderPlaced $event): void
    {
        SalesReport::create(['order_id' => $event->order->id]);
    }
}
