<?php

namespace Callables\Http;

use Callables\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

/**
 * First-class callable syntax, `name(...)`, in every place a call is read: it makes a Closure, it
 * calls nothing yet, and it has no arguments to read.
 */
class OrderController
{
    public ?Order $last = null;

    public function __construct()
    {
        $this->middleware(...);
    }

    public function index(array $ids): array
    {
        $labels = array_map($this->present(...), $ids);
        usort($labels, self::compare(...));
        usort($labels, static::compare(...));
        $length = strlen(...);
        $format = $this->last->label(...);
        $query = Order::query(...);
        $factory = $this->newOrder(...);
        $factory->save();

        return [$labels, $length, $format, $query];
    }

    public function helpers(): array
    {
        return [
            redirect(...), back(...), __(...), abort(...), abort_if(...), abort_unless(...),
            view(...), config(...), app(...), event(...), dispatch(...), session(...), to_route(...),
            redirect(...)->back(), redirect(...)->to('/orders'),
        ];
    }

    public function facades(Order $order): array
    {
        return [
            Gate::allows(...), Gate::authorize(...), Gate::define(...), $this->authorize(...),
            auth()->user()->can(...), auth()->user()->hasPermissionTo(...),
            redirect()->with(...), redirect()->back()->withErrors(...), response()->json(...),
            ValidationException::withMessages(...), Session::flash(...), session()->flash(...),
            Redirect::back(...), DB::table(...), Order::observe(...), Event::listen(...),
            Mail::to(...), Mail::send(...), $order->update(...), $order->save(...),
            $order->delete(...), Order::create(...), Order::where(...), $order->items(...),
        ];
    }

    public function store(Order $order)
    {
        Gate::authorize('orders.update');
        $order->update(['state' => 'open']);

        return redirect()->back()->with('success', __('orders.saved'));
    }

    private function newOrder(): Order
    {
        return new Order;
    }

    private function present(int $id): string
    {
        return (string) $id;
    }

    private static function compare(string $a, string $b): int
    {
        return $a <=> $b;
    }

    private function middleware(string $name): void {}

    private function authorize(string $ability): void {}
}
