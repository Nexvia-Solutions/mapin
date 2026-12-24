<?php

namespace JourneyFixture\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bin extends Model
{
    protected $fillable = ['name', 'status', 'counted_total', 'closed_at', 'closing_note'];

    public function moves(): HasMany
    {
        return $this->hasMany(Move::class);
    }

    public function close(float $counted, string $note): void
    {
        $this->counted_total = $counted;
        $this->closing_note = $note;
        $this->closed_at = now();
        $this->status = 'closed';
        $this->save();
    }
}
