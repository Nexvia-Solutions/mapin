<?php

namespace Callables\Providers;

use Callables\Models\Order;
use Illuminate\Support\ServiceProvider;

class CallablesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(...);
        $this->app->singleton(Order::class, $this->makeOrder(...));
        $this->app->when(...);
    }

    public function boot(): void
    {
        Order::observe(...);
    }

    private function makeOrder(): Order
    {
        return new Order;
    }
}
