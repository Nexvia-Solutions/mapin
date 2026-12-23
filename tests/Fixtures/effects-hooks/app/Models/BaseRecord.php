<?php

namespace HooksFixture\Models;

use Illuminate\Database\Eloquent\Model;

abstract class BaseRecord extends Model
{
    protected static function booted(): void
    {
        // static:: registers it for the class being booted: every child gets it.
        static::created(fn ($record) => RecordLog::create(['kind' => 'created']));
    }
}
