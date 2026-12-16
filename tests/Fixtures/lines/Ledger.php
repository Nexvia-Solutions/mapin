<?php

declare(strict_types=1);

namespace LinesFixture;

interface Totals
{
    public function total(): float;
}

final class Ledger implements Totals
{
    public function total(): float
    {
        return 0.0;
    }

    #[\Deprecated]
    public static function legacyTotal(): float
    {
        return 0.0;
    }

    public function Balance(): float
    {
        return $this->total();
    }
}
