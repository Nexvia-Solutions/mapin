<?php

declare(strict_types=1);

use EffectsFixture\Http\OrderController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/*
 * What happens when a route runs (SPEC.md section 4.8): writes, tables, events and their
 * listeners, jobs, observers, mails, notifications, outbound HTTP, redirects and messages, each
 * with the conditions it runs under. Invented shop in tests/Fixtures/effects.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/effects/app', $this->app->basePath('app/EffectsFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/effects/resources/views', $this->app->basePath('resources/views/eff'));
    config(['mapin.paths' => ['app/EffectsFixture', 'resources/views/eff']]);
    app('translator')->addLines(['orders.saved' => 'Order saved'], 'en');
    app('translator')->addLines(['orders.saved' => 'Pedido guardado'], 'es');

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::put('/orders/{id}', [OrderController::class, 'update'])->name('orders.update');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/EffectsFixture'));
    File::deleteDirectory($this->app->basePath('resources/views/eff'));
    @unlink(config('mapin.storage'));
});

/** @return array<string,mixed> */
function effectsOf(string $route, array $options = []): array
{
    Artisan::call('mapin:effects', ['route' => $route, '--json' => true, ...$options]);

    return json_decode(Artisan::output(), true);
}

/** The conditions of an effect as "kind cond" joined by " > ", "" when it always runs. */
function whenOf(array $effect): string
{
    return implode(' > ', array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $effect['when'] ?? []));
}

/** @return array<string,string> "Model op" => its conditions */
function writesOf(array $result): array
{
    $out = [];
    foreach ($result['writes'] as $w) {
        $name = substr(strrchr($w['model'], '\\'), 1).' '.$w['op'].(isset($w['relation']) ? ' via '.substr(strrchr($w['relation'], '\\'), 1) : '').(($w['mass'] ?? false) ? ' (query)' : '');
        $out[$name] = whenOf($w);
    }

    return $out;
}

it('lists what a save writes, what is on no branch first, then closest to the handler, then past fewer checks', function () {
    $r = effectsOf('orders.store')['result'];

    expect($r['handler'])->toBe('method:EffectsFixture\Http\OrderController::store')
        ->and(writesOf($r))->toBe([
            'Order create' => '',
            'Order sync via Order::tags' => '',
            // One call away: the observer, the sync listener and the payment service.
            'AuditLog create' => '',
            'Receipt create' => '',
            // After the `if` that throws when the gateway fails: a check passed, on no branch.
            'Payment create' => 'else $answer->failed()',
            'OrderItem create via Order::items' => "loop \$request->input('items', [])",
            'Payment delete (query)' => 'catch RuntimeException',
        ])
        ->and(array_column($r['writes'], 'depth'))->toBe([0, 0, 1, 1, 1, 0, 0]);
});

it('marks a write through a relation and a pivot write', function () {
    $r = effectsOf('orders.store')['result'];
    $byOp = array_column($r['writes'], null, 'op');
    $item = array_column($r['writes'], null, 'model')['EffectsFixture\Models\OrderItem'];

    expect($item)->toMatchArray(['op' => 'create', 'relation' => 'EffectsFixture\Models\Order::items'])
        ->and($item)->not->toHaveKey('pivot')
        ->and($byOp['sync'])->toMatchArray(['model' => 'EffectsFixture\Models\Order', 'relation' => 'EffectsFixture\Models\Order::tags', 'pivot' => true]);
});

it('keeps every member of a chain on one line, so X::where()->update() is a write', function () {
    $r = effectsOf('orders.update')['result'];

    expect(writesOf($r))->toBe(['Order update (query)' => ''])
        ->and($r['tables'])->toHaveCount(1)
        ->and($r['tables'][0])->toMatchArray(['table' => 'order_logs', 'op' => 'update'])
        ->and($r['observers'])->toBe([]);
});

it('reads a DB::table write by its outermost call, and a plain read is no effect', function () {
    $store = effectsOf('orders.store')['result'];
    $update = effectsOf('orders.update')['result'];

    expect($store['tables'])->toHaveCount(1)
        ->and($store['tables'][0])->toMatchArray(['table' => 'order_logs', 'op' => 'insert'])
        // update() reads with ->count() on the same table: that is no write.
        ->and(array_column($update['tables'], 'op'))->toBe(['update']);
});

it('follows a sync listener and lists a queued one without following it', function () {
    $r = effectsOf('orders.store')['result'];

    expect($r['events'])->toHaveCount(1)
        ->and($r['events'][0]['event'])->toBe('EffectsFixture\Events\OrderPlaced')
        ->and($r['events'][0]['listeners'])->toBe([
            ['class' => 'EffectsFixture\Listeners\IssueReceipt'],
            ['class' => 'EffectsFixture\Listeners\ReportSale', 'queued' => true],
        ])
        ->and(array_column($r['writes'], 'model'))->toContain('EffectsFixture\Models\Receipt')
        ->and(array_column($r['writes'], 'model'))->not->toContain('EffectsFixture\Models\SalesReport');
});

it('tells a queued job from an event', function () {
    $r = effectsOf('orders.store')['result'];

    expect($r['jobs'])->toHaveCount(1)
        ->and($r['jobs'][0])->toMatchArray(['job' => 'EffectsFixture\Jobs\SyncInventory', 'queued' => true]);
});

it('wakes the observer methods a write fires, and follows them', function () {
    $store = effectsOf('orders.store')['result'];
    $destroy = effectsOf('orders.destroy')['result'];

    expect($store['observers'])->toHaveCount(1)
        ->and($store['observers'][0])->toMatchArray(['observer' => 'EffectsFixture\Observers\OrderObserver', 'model' => 'EffectsFixture\Models\Order', 'methods' => ['created']])
        ->and($destroy['observers'][0]['methods'])->toBe(['deleted'])
        // A paid order returns before the delete.
        ->and(writesOf($destroy))->toBe(['Order delete' => "else \$order->status === 'paid'", 'AuditLog create' => "else \$order->status === 'paid'"])
        ->and(array_column($destroy['writes'], 'depth'))->toBe([0, 1]);
});

it('lists mails, notifications and outbound HTTP calls under their conditions', function () {
    $store = effectsOf('orders.store')['result'];
    $destroy = effectsOf('orders.destroy')['result'];

    expect($store['mails'])->toHaveCount(1)
        ->and($store['mails'][0]['class'])->toBe('EffectsFixture\Mail\ReceiptMail')
        ->and(whenOf($store['mails'][0]))->toBe("if \$request->boolean('send_receipt')")
        ->and($store['notifications'][0]['class'])->toBe('EffectsFixture\Notifications\PaymentFailed')
        ->and(whenOf($store['notifications'][0]))->toBe('catch RuntimeException')
        // The charge goes through a service one call away.
        ->and($store['http'][0])->toMatchArray(['client' => 'Http', 'in' => 'method:EffectsFixture\Services\PaymentService::charge'])
        ->and($destroy['http'][0])->toMatchArray(['client' => 'Http', 'method' => 'DELETE']);
});

it('says where a save redirects and what it tells the user', function () {
    $r = effectsOf('orders.store')['result'];

    expect(array_map(static fn (array $e): string => $e['to'].' ['.whenOf($e).']', $r['redirects']))->toBe([
        'route:GET /orders/{order} []',
        'back [catch RuntimeException]',
    ])
        ->and(array_map(static fn (array $e): string => $e['kind'].': '.$e['text'].' ['.whenOf($e).']', $r['messages']))->toBe([
            'success: Order saved []',
            'error: The payment failed: … [catch RuntimeException]',
        ]);
});

it('reads a JSON answer: its message, its status, and whether it is an error', function () {
    $update = effectsOf('orders.update')['result'];
    $destroy = effectsOf('orders.destroy')['result'];

    expect($update['messages'])->toHaveCount(1)
        ->and($update['messages'][0])->toMatchArray(['kind' => 'message', 'text' => 'Order updated'])
        ->and($destroy['messages'][0])->toMatchArray(['kind' => 'error', 'text' => 'A paid order cannot be deleted.', 'status' => 422])
        ->and(whenOf($destroy['messages'][0]))->toBe("if \$order->status === 'paid'")
        ->and($destroy['redirects'][0]['to'])->toBe('route:GET /orders');
});

it('shows a message written as a translation key in the language asked for', function () {
    $r = effectsOf('orders.store', ['--locale' => 'es'])['result'];

    expect(array_column($r['messages'], 'text'))->toContain('Pedido guardado');
});

it('walks only as deep as asked', function () {
    $shallow = effectsOf('orders.store', ['--depth' => 0])['result'];

    expect($shallow['reached'])->toBe(1)
        // The payment is created one call away, in the service; the handler only deletes them.
        ->and(array_keys(writesOf($shallow)))->toContain('Payment delete (query)')
        ->and(array_keys(writesOf($shallow)))->not->toContain('Payment create')
        // The observer and the listener are one hop away too.
        ->and(array_keys(writesOf($shallow)))->not->toContain('AuditLog create')
        ->and($shallow['http'])->toBe([]);
});

it('answers not found for a route the graph does not have', function () {
    $envelope = effectsOf('orders.nothing');

    expect($envelope['found'])->toBeFalse();
});

it('gives a screen an on_save section per route its buttons send, without lines or methods', function () {
    Artisan::call('mapin:skeleton', ['screen' => 'orders.create', '--json' => true]);
    $skeleton = json_decode(Artisan::output(), true)['result'];
    $onSave = array_column($skeleton['on_save'], null, 'route');

    expect($skeleton['schema_version'])->toBe(2)
        ->and(array_keys($onSave))->toBe(['route:POST /orders', 'route:DELETE /orders/{order}'])
        ->and($onSave['route:POST /orders']['jobs'])->toBe([['job' => 'EffectsFixture\Jobs\SyncInventory', 'queued' => true]])
        ->and($onSave['route:DELETE /orders/{order}']['redirects'][0])->toMatchArray(['to' => 'route:GET /orders'])
        ->and(json_encode($skeleton['on_save']))->not->toContain('"line"')
        ->and(json_encode($skeleton['on_save']))->not->toContain('"in"')
        ->and($skeleton['fingerprint']['sections'])->toHaveKey('on_save');
});

it('stores what a method tells the user on the method, outside the symbol index', function () {
    $store = new SqliteStore(config('mapin.storage'));
    $meta = json_decode((string) $store->pdo()->query("SELECT meta FROM nodes WHERE key = 'method:EffectsFixture\\Http\\OrderController::store'")->fetchColumn(), true);

    expect(array_column($meta['messages'], 'kind'))->toBe(['error', 'success'])
        ->and($meta['messages'][1]['text_i18n'])->toBe('{{t:orders.saved}}')
        ->and(array_column($meta['redirects'], 'to'))->toBe(['back']);
});
