<?php

namespace JourneyFixture\Http;

use JourneyFixture\Models\Bin;
use JourneyFixture\Services\Archive;
use JourneyFixture\Services\BinReport;

class ReportController
{
    public function daily()
    {
        $rows = app(BinReport::class)->rows();

        return view('jr.reports.daily', compact('rows'));
    }

    // The view reads each bin's moves off the bin: no query on moves here.
    public function moves()
    {
        $bins = Bin::orderBy('name')->get();

        return view('jr.reports.moves', compact('bins'));
    }

    // The moves are only counted, by name.
    public function counts()
    {
        $bins = Bin::withCount('moves')->orderBy('name')->get();

        return view('jr.reports.counts', compact('bins'));
    }

    // Names "moves" only as a word, not as the relation.
    public function labels()
    {
        $bins = Bin::orderBy('name')->get();

        return view('jr.reports.labels', compact('bins'));
    }

    // Loads the shelf of each bin, sorts by a word after that call, and gives the view and a flash
    // something called "moves": of the relations, it names only the shelf.
    public function stock()
    {
        $bins = Bin::with('shelf')->orderBy('name')->get()->sortBy('moves');
        if ($bins->isEmpty()) {
            return redirect()->route('bins.index')->with('moves', 'There are no bins yet: add one first.');
        }

        return view('jr.reports.stock', compact('bins'))->with('moves', $bins->count());
    }

    public function archive()
    {
        $rows = app(Archive::class)->one();

        return view('jr.reports.archive', compact('rows'));
    }
}
