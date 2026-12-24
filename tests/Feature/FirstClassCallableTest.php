<?php

declare(strict_types=1);

use Callables\Http\OrderController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;
use PhpParser\Node\ArgPlaceholder;

/*
 * `$this->present(...)`, `self::compare(...)`, `strlen(...)` (first-class callable syntax) and
 * `$this->pad(?, 2)` (partial application) make a Closure: nothing is called where they are
 * written, and their argument list holds a placeholder. They used to stop the whole build (SPEC.md
 * section 3.3). Invented shop in tests/Fixtures/callables.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/callables/app', $this->app->basePath('app/Callables'));
    config(['mapin.paths' => ['app/Callables']]);
    Route::post('/callables/orders', [OrderController::class, 'store'])->name('callables.store');
    Route::get('/callables/facades', [OrderController::class, 'facades'])->name('callables.facades');
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/Callables'));
    @unlink(config('mapin.storage'));
});

/** @return list<array{type: string, from: string, to: string, meta: array<string, mixed>}> */
function callableEdges(): array
{
    $rows = (new SqliteStore(config('mapin.storage')))->pdo()->query(
        "SELECT e.type, f.key AS from_key, t.key AS to_key, e.meta FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id WHERE f.key LIKE '%Callables%'",
    )->fetchAll(PDO::FETCH_ASSOC);

    return array_map(static fn (array $r): array => ['type' => $r['type'], 'from' => $r['from_key'], 'to' => $r['to_key'], 'meta' => json_decode((string) $r['meta'], true) ?? []], $rows);
}

/** @return array<string, mixed> */
function callableMethodMeta(string $method): array
{
    $meta = (new SqliteStore(config('mapin.storage')))->pdo()
        ->query("SELECT meta FROM nodes WHERE key = 'method:Callables\\Http\\OrderController::{$method}'")->fetchColumn();

    return json_decode((string) $meta, true) ?? [];
}

it('builds a project that makes Closures out of methods, static methods and functions', function () {
    expect(Artisan::call('mapin:build', ['--full' => true, '--json' => true]))->toBe(0);
    $report = json_decode(Artisan::output(), true);

    expect($report['warnings'])->toBe([])
        ->and($report['files_seen'])->toBe(3);
});

it('keeps a Closure made out of a method as a reference, marked callable', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $edges = callableEdges();
    $from = static fn (string $method, string $to): array => array_values(array_filter($edges, static fn (array $e): bool => $e['type'] === 'calls'
        && $e['from'] === 'method:Callables\Http\OrderController::'.$method && $e['to'] === $to));

    // `$this->present(...)`, `self::compare(...)`, `static::compare(...)`: callers and impact see them.
    expect($from('index', 'method:Callables\Http\OrderController::present')[0]['meta'])->toBe(['member' => 'present', 'callable' => true])
        ->and(array_column(array_column($from('index', 'method:Callables\Http\OrderController::compare'), 'meta'), 'callable'))->toBe([true, true])
        ->and($from('index', 'method:Callables\Models\Order::label')[0]['meta']['callable'])->toBeTrue();

    // A Closure passed to the container as a factory is the same reference.
    $factory = array_values(array_filter($edges, static fn (array $e): bool => $e['type'] === 'calls' && $e['to'] === 'method:Callables\Providers\CallablesServiceProvider::makeOrder'));
    expect($factory[0]['meta']['callable'])->toBeTrue();

    // What a Closure returns when it is called is not what the variable holding it is.
    expect(array_filter($edges, static fn (array $e): bool => $e['from'] === 'method:Callables\Http\OrderController::index'
        && $e['to'] === 'class:Callables\Models\Order' && ($e['meta']['member'] ?? null) === 'save'))->toBe([]);

    // A real call next to them is not marked.
    $write = array_values(array_filter($edges, static fn (array $e): bool => $e['from'] === 'method:Callables\Http\OrderController::store' && $e['to'] === 'class:Callables\Models\Order'));
    expect($write[0]['meta'])->toMatchArray(['member' => 'update'])->not->toHaveKey('callable');
});

it('reads nothing a Closure would do where it is made', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $edges = callableEdges();

    // `back(...)`, `redirect(...)->to(...)`, `__(...)`, `abort(...)`: no redirect, message or abort.
    expect(array_intersect_key(callableMethodMeta('helpers'), array_flip(['redirects', 'messages'])))->toBe([]);

    // `Gate::authorize(...)`, `$this->authorize(...)`, `can(...)`: no check; the real one in store() is read.
    $checks = array_values(array_filter($edges, static fn (array $e): bool => in_array($e['type'], ['checks_permission', 'checks_role', 'defines_permission'], true)));
    expect(array_unique(array_column($checks, 'from')))->toBe(['method:Callables\Http\OrderController::store']);

    // `Order::observe(...)`, `Event::listen(...)`, `DB::table(...)`, `dispatch(...)`, `view(...)`: nothing.
    expect(array_filter($edges, static fn (array $e): bool => in_array($e['type'], ['observes', 'listens', 'touches_table', 'dispatches', 'renders', 'links_route'], true)))->toBe([]);

    // store() still says what it answers with.
    expect(callableMethodMeta('store')['messages'][0]['text'])->toBe('orders.saved');
});

it('does not count a Closure made out of a write as a write of the route', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    Artisan::call('mapin:effects', ['route' => 'callables.facades', '--json' => true]);
    $facades = json_decode(Artisan::output(), true)['result'];
    Artisan::call('mapin:effects', ['route' => 'callables.store', '--json' => true]);
    $store = json_decode(Artisan::output(), true)['result'];

    expect($facades['writes'])->toBe([])
        ->and(array_column($store['writes'], 'op'))->toBe(['update']);
});

it('reads partial application the same way', function () {
    if (! class_exists(ArgPlaceholder::class)) {
        $this->markTestSkipped('this nikic/php-parser does not parse partial application');
    }
    File::put($this->app->basePath('app/Callables/Http/Partial.php'), <<<'PHP'
        <?php

        namespace Callables\Http;

        use Illuminate\Support\Facades\Gate;

        class Partial
        {
            public function run(): array
            {
                return [$this->pad(?, 2), self::wrap('x', ?), Gate::allows(?, 'orders'), str_pad(?, 3), back(?)];
            }

            private function pad(string $text, int $width): string
            {
                return $text;
            }

            private static function wrap(string $left, string $right): string
            {
                return $left.$right;
            }
        }
        PHP);

    expect(Artisan::call('mapin:build', ['--full' => true, '--json' => true]))->toBe(0);
    expect(json_decode(Artisan::output(), true)['warnings'])->toBe([]);

    $edges = array_values(array_filter(callableEdges(), static fn (array $e): bool => $e['from'] === 'method:Callables\Http\Partial::run'));
    $byTarget = array_column($edges, 'meta', 'to');
    expect($byTarget['method:Callables\Http\Partial::pad']['callable'])->toBeTrue()
        ->and($byTarget['method:Callables\Http\Partial::wrap']['callable'])->toBeTrue()
        ->and(array_filter($edges, static fn (array $e): bool => str_starts_with($e['type'], 'checks_')))->toBe([]);
});
