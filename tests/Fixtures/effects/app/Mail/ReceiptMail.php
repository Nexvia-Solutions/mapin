<?php

namespace EffectsFixture\Mail;

use EffectsFixture\Models\Order;
use Illuminate\Mail\Mailable;

class ReceiptMail extends Mailable
{
    public function __construct(public Order $order) {}
}
