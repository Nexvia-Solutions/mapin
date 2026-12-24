<?php

namespace JourneyFixture\Models;

use Illuminate\Database\Eloquent\Model;

class Shelf extends Model
{
    protected $fillable = ['name', 'stock_level', 'status'];

    public function restock(float $amount): void
    {
        $this->increment('stock_level', $amount);
    }
}
