<?php

namespace EffectsFixture\Listeners;

use EffectsFixture\Events\OrderPlaced;
use EffectsFixture\Models\Receipt;

class IssueReceipt
{
    public function handle(OrderPlaced $event): void
    {
        Receipt::create(['order_id' => $event->order->id]);
    }
}
