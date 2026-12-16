<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use ReachFixture\EarlyController;
use ReachFixture\LedgerController;
use ReachFixture\PlainController;
use ReachFixture\ReportController;
use ReachFixture\StaticController;

/*
 * How far the access analysis reaches from a route: a check two helpers away (a trait helper that
 * aborts on what another one returns), a static helper of another class, a declared check whose own
 * body is not another check, a branch that only decides what a helper answers, and the controller's
 * constructor: a closure middleware with `only` and
 * `except`, and a check written in the constructor itself, which counts only when the constructor
 * runs after the route's middleware. Fixtures in tests/Fixtures/access-reach.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/access-reach/app', $this->app->basePath('app/ReachFixture'));
    config([
        'mapin.paths' => ['app/ReachFixture'],
        'mapin.auto_paths' => false,
        'mapin.authorization.calls' => [['name' => 'hasLedgerAccess', 'checks' => [['kind' => 'module', 'arg' => 0]]]],
    ]);

    Route::get('/ledgers', [LedgerController::class, 'index'])->name('ledgers.index');
    Route::get('/ledgers/export', [LedgerController::class, 'export'])->name('ledgers.export');
    Route::post('/ledgers/seal', [LedgerController::class, 'seal'])->name('ledgers.seal');
    Route::get('/ledgers/audit', [LedgerController::class, 'audit'])->name('ledgers.audit');
    Route::post('/ledgers/close', [LedgerController::class, 'close'])->name('ledgers.close');
    Route::post('/ledgers/lock', [LedgerController::class, 'lock'])->name('ledgers.lock');
    Route::post('/ledgers/reopen', [LedgerController::class, 'reopen'])->name('ledgers.reopen');
    Route::post('/ledgers/archive', [LedgerController::class, 'archive'])->name('ledgers.archive');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/reports/ping', [ReportController::class, 'ping'])->name('reports.ping');
    Route::get('/plain', [PlainController::class, 'index'])->name('plain.index');
    Route::get('/static', [StaticController::class, 'index'])->name('static.index');
    Route::get('/early', [EarlyController::class, 'index'])->name('early.index');
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/ReachFixture'));
    @unlink(config('mapin.storage'));
});

/** @return array{controls: string[], weak: string[]} "kind:name via" of a route's controls */
function reach(string $route): array
{
    Artisan::call('mapin:access', ['route' => $route, '--format' => 'json']);
    $record = json_decode(Artisan::output(), true)['result']['route'];
    $line = static fn (array $c): string => $c['kind'].':'.$c['name'].' '.$c['via'];

    return ['controls' => array_map($line, $record['controls']), 'weak' => array_map($line, $record['weak'])];
}

it('keeps a check strict two helpers away when the inner call is made inside abort_if', function () {
    config(['mapin.authorization.handler_depth' => 2]);
    Artisan::call('mapin:build', ['--full' => true]);

    expect(reach('ledgers.index'))->toBe(['controls' => ['permission:ledgers.manage hop_2'], 'weak' => []]);
});

it('follows a static helper of another class', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(reach('ledgers.export'))->toBe(['controls' => ['permission:ledgers.export one_hop'], 'weak' => []]);
});

it('does not read the body of a declared check as another check', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(reach('ledgers.archive'))->toBe(['controls' => ['module:ledgers handler'], 'weak' => []]);
});

it('reads a branch that only decides what a helper answers like the answer itself', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(reach('ledgers.audit'))->toBe(['controls' => [], 'weak' => ['role:auditor one_hop']])
        ->and(reach('ledgers.close'))->toBe(['controls' => ['role:auditor one_hop'], 'weak' => []])
        ->and(reach('ledgers.lock'))->toBe(['controls' => ['permission:ledgers.lock one_hop'], 'weak' => []])
        ->and(reach('ledgers.reopen'))->toBe(['controls' => ['role:controller one_hop'], 'weak' => []])
        // A branch that aborts guards from inside the helper, whatever the helper returns.
        ->and(reach('ledgers.seal'))->toBe(['controls' => ['role:auditor one_hop'], 'weak' => []]);
});

it('reads a closure middleware of the constructor for the methods it applies to', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(reach('reports.index'))->toBe(['controls' => ['permission:reports.view controller'], 'weak' => []])
        ->and(reach('reports.export'))->toBe(['controls' => ['permission:reports.view controller', 'permission:reports.export controller_hop_1'], 'weak' => []])
        ->and(reach('reports.ping'))->toBe(['controls' => [], 'weak' => []]);
});

it('counts a check written in the constructor only when the constructor runs after the middleware', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(reach('plain.index')['controls'])->toBe(['permission:plain.view controller'])
        ->and(reach('static.index')['controls'])->toBe(['permission:static.view controller'])
        ->and(reach('early.index')['controls'])->toBe([]);
});
