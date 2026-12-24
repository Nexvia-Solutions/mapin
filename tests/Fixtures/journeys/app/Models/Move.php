<?php

namespace JourneyFixture\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Move extends Model
{
    protected $fillable = ['bin_id', 'shelf_id', 'amount', 'kind', 'status'];

    public function bin(): BelongsTo
    {
        return $this->belongsTo(Bin::class);
    }

    protected static function booted(): void
    {
        static::created(function ($move) {
            if ($move->shelf_id === null) {
                return;
            }
            Shelf::whereKey($move->shelf_id)->increment('stock_level', $move->amount);
        });
    }
}
