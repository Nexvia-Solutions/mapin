<?php

namespace JourneyFixture\Http;

use JourneyFixture\Models\Stamp;

/** Three screens of stamps: one shows the code, one the date, one only counts them. */
class StampController
{
    public function index()
    {
        return view('jr.stamps.index', ['stamps' => Stamp::latest()->get()]);
    }

    public function dates()
    {
        return view('jr.stamps.dates', ['stamps' => Stamp::orderBy('id')->get()]);
    }

    public function count()
    {
        return view('jr.stamps.count', ['total' => Stamp::count()]);
    }
}
