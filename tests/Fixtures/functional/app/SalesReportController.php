<?php

declare(strict_types=1);

namespace FunctionalFixture;

class SalesReportController
{
    public function __invoke(): mixed
    {
        return view('fx.reports.sales');
    }
}
