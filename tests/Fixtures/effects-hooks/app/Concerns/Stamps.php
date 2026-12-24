<?php

namespace HooksFixture\Concerns;

use HooksFixture\Models\StampLog;

trait Stamps
{
    public static function bootStamps(): void
    {
        static::saving(function ($model) {
            StampLog::create(['stamped' => true]);
        });
    }
}
