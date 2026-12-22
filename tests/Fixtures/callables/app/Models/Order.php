<?php

namespace Callables\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $table = 'orders';

    public function label(): string
    {
        return (string) $this->id;
    }

    public function items()
    {
        return $this->hasMany(...);
    }
}
