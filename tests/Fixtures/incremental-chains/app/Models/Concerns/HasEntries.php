<?php

namespace ChainsFixture\Models\Concerns;

use ChainsFixture\Models\Entry;
use ChainsFixture\Models\Notice;
use Illuminate\Database\Eloquent\Relations\HasMany;

trait HasEntries
{
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class);
    }

    public function notices(): HasMany
    {
        return $this->hasMany(Notice::class);
    }
}
