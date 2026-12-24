<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** Decides its connection when it runs. */
class Branch extends Model
{
    public function getConnectionName()
    {
        return config('shop.branch_connection');
    }
}
