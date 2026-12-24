<?php

namespace JourneyFixture\Http;

use JourneyFixture\Models\Shelf;

class ShelfController
{
    public function index()
    {
        $shelves = Shelf::orderBy('name')->get();

        return view('jr.shelves.index', compact('shelves'));
    }
}
