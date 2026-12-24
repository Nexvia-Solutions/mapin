<?php

namespace ChainsFixture\Models;

use ChainsFixture\Models\Concerns\HasEntries;
use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    use HasEntries;

    public function openEntries()
    {
        return $this->entries()->whereNull('closed_at');
    }
}
