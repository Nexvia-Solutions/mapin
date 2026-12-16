<?php

namespace EffectsFixture\Jobs;

use EffectsFixture\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SyncInventory implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public Order $order) {}

    public function handle(): void {}
}
