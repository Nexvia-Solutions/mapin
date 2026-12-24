<?php

namespace TableWritesFixture\Models;

use Illuminate\Database\Eloquent\Model;

/** Gets its connection from a trait. */
class Plan extends Model
{
    use OnCentral;
}
