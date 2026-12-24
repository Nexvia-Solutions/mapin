<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    /** The inverse of Store::tags(), on the same pivot by convention. */
    public function stores()
    {
        return $this->belongsToMany(Store::class);
    }
}
