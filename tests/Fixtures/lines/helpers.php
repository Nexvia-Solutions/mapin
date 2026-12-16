<?php

declare(strict_types=1);

namespace LinesFixture;

function ledger(): Ledger
{
    return new Ledger;
}

if (! function_exists('LinesFixture\\round_cents')) {
    function round_cents(float $amount): float
    {
        return round($amount, 2);
    }
}
