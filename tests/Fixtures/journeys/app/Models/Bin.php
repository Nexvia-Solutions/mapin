<?php

namespace JourneyFixture\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bin extends Model
{
    protected $fillable = ['name', 'status', 'gross_weight', 'check_date', 'check_note', 'shelf_id'];

    public function moves(): HasMany
    {
        return $this->hasMany(Move::class);
    }

    public function check(float $gross, string $note): void
    {
        $this->gross_weight = $gross;
        $this->check_note = $note;
        $this->check_date = now();
        $this->status = 'checked';
        $this->save();
    }

    public function shelf(): BelongsTo
    {
        return $this->belongsTo(Shelf::class);
    }
}
