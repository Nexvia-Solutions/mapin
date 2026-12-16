<?php

namespace EffectsFixture\Events;

use EffectsFixture\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;

class OrderPlaced
{
    use Dispatchable;

    public function __construct(public Order $order) {}
}
