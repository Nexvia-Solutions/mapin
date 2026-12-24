<?php

namespace JourneyFixture\Models;

use Illuminate\Database\Eloquent\Model;

class Stamp extends Model
{
    protected $guarded = [];

    protected $casts = ['stamped_at' => 'datetime'];
}
