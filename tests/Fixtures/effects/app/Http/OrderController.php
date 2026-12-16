<?php

namespace EffectsFixture\Http;

use EffectsFixture\Events\OrderPlaced;
use EffectsFixture\Jobs\SyncInventory;
use EffectsFixture\Mail\ReceiptMail;
use EffectsFixture\Models\Order;
use EffectsFixture\Models\Payment;
use EffectsFixture\Notifications\PaymentFailed;
use EffectsFixture\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class OrderController
{
    public function __construct(private PaymentService $payments) {}

    public function store(Request $request)
    {
        $order = Order::create(['customer_id' => $request->input('customer_id'), 'total' => 0]);
        foreach ($request->input('items', []) as $item) {
            $order->items()->create($item);
        }
        $order->tags()->sync($request->input('tags', []));

        if ($request->boolean('send_receipt')) {
            Mail::to($request->user())->send(new ReceiptMail($order));
        }
        event(new OrderPlaced($order));
        SyncInventory::dispatch($order);
        DB::table('order_logs')->insert(['order_id' => $order->id]);

        try {
            $this->payments->charge($order);
        } catch (\RuntimeException $e) {
            Payment::where('order_id', $order->id)->delete();
            $request->user()->notify(new PaymentFailed);

            return back()->with('error', 'The payment failed: '.$e->getMessage());
        }

        return redirect()->route('orders.show', $order)->with('success', __('orders.saved'));
    }

    public function update(Request $request, int $id)
    {
        Order::where('id', $id)->update(['status' => $request->input('status')]);
        DB::table('order_logs')->where('order_id', $id)->update(['seen' => true]);
        $count = DB::table('order_logs')->where('order_id', $id)->count();

        return response()->json(['message' => 'Order updated', 'logs' => $count]);
    }

    public function destroy(Order $order)
    {
        if ($order->status === 'paid') {
            return response()->json(['success' => false, 'message' => 'A paid order cannot be deleted.'], 422);
        }
        $order->delete();
        Http::delete('https://payments.example.test/orders/'.$order->id);

        return to_route('orders.index');
    }

    public function create()
    {
        return view('eff.orders.create');
    }

    public function show(Order $order): string
    {
        return 'order';
    }

    public function index(): string
    {
        return 'orders';
    }
}
