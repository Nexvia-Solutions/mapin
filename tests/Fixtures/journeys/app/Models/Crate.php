<?php

namespace JourneyFixture\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Crate extends Model
{
    protected $fillable = ['label', 'shelf_id', 'quantity', 'status'];

    public function shelf(): BelongsTo
    {
        return $this->belongsTo(Shelf::class);
    }

    protected static function booted(): void
    {
        // One write, called from two places in the hook, each under its own condition.
        static::updated(function (Crate $crate) {
            if ($crate->wasChanged('shelf_id')) {
                $crate->shelf->restock($crate->quantity);
            } else {
                $crate->shelf->restock($crate->quantity - (float) $crate->getOriginal('quantity'));
            }
        });
    }
}
