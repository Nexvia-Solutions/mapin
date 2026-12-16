<?php

namespace EffectsFixture\Services;

use EffectsFixture\Models\Order;
use EffectsFixture\Models\Payment;
use Illuminate\Support\Facades\Http;

class PaymentService
{
    public function charge(Order $order): Payment
    {
        $answer = Http::withToken('x')->post('https://payments.example.test/charges', ['amount' => $order->total]);
        if ($answer->failed()) {
            throw new \RuntimeException('declined');
        }

        return Payment::create(['order_id' => $order->id, 'amount' => $order->total]);
    }
}
