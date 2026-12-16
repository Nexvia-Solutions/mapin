<?php

declare(strict_types=1);

namespace FunctionalFixture;

class OrderController
{
    public function index(): mixed
    {
        return view('fx.orders.index');
    }

    public function show(int $id): mixed
    {
        // Reaches its view one method away, the way a controller that shares a renderer does.
        return $this->page('fx.orders.show', $id);
    }

    public function export(): mixed
    {
        return response()->streamDownload(static fn () => print 'csv', 'orders.csv');
    }

    public function store(): mixed
    {
        return redirect()->route('orders.index');
    }

    private function page(string $view, int $id): mixed
    {
        return view('fx.orders.show', ['id' => $id]);
    }
}
