<?php

namespace JourneyFixture\Http;

use JourneyFixture\Services\Archive;
use JourneyFixture\Services\BinReport;

class ReportController
{
    public function daily()
    {
        $rows = app(BinReport::class)->rows();

        return view('jr.reports.daily', compact('rows'));
    }

    public function archive()
    {
        $rows = app(Archive::class)->one();

        return view('jr.reports.archive', compact('rows'));
    }
}
