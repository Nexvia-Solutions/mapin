<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** Names its connection with a constant. */
class Memo extends Model
{
    public const STORE = 'archive';

    protected $connection = self::STORE;
}
