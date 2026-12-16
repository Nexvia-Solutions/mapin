<?php

namespace EffectsFixture\Observers;

use EffectsFixture\Models\AuditLog;
use EffectsFixture\Models\Order;

class OrderObserver
{
    public function created(Order $order): void
    {
        AuditLog::create(['action' => 'order.created', 'order_id' => $order->id]);
    }

    public function deleted(Order $order): void
    {
        AuditLog::create(['action' => 'order.deleted', 'order_id' => $order->id]);
    }
}
