<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** A second model on the same table, on the same (default) connection. */
class ArchivedAccount extends Model
{
    protected $table = 'accounts';
}
