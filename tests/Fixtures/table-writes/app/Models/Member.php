<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** Declares its connection. */
class Member extends Model
{
    protected $connection = 'central';
}
