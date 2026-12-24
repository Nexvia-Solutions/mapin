<?php

namespace HooksFixture\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $fillable = ['name', 'balance'];

    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function stampLastEntry(): void
    {
        $this->update(['last_entry_at' => now()]);
    }

    public function settle(): void
    {
        $this->update(['settled_at' => now()]);
    }

    public function bump(float $amount): void
    {
        $this->increment('balance', $amount, ['touched_by' => 'bump']);
    }
}
