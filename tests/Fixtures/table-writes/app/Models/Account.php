<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** On the default connection, table `accounts` by convention. */
class Account extends Model
{
    protected $fillable = ['name', 'credit', 'credit_note'];
}
