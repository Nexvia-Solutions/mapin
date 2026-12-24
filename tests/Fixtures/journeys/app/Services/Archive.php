<?php

namespace JourneyFixture\Services;

use JourneyFixture\Models\Bin;

/** A read four calls away from the screen that ends up showing it. */
class Archive
{
    public function one()
    {
        return $this->two();
    }

    public function two()
    {
        return $this->three();
    }

    public function three()
    {
        return $this->four();
    }

    public function four()
    {
        return Bin::where('status', 'checked')->get();
    }
}
