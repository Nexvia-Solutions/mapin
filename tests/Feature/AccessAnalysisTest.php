<?php

declare(strict_types=1);

use AccessFixture\BookController;
use AccessFixture\LoanController;
use AccessFixture\ReportController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mapin\Functional\DefaultAccessProvider;
use Mapin\Store\SqliteStore;

/**
 * SPEC.md section 4.4: what protects each route. The routes are registered here; the controllers
 * and views come from tests/Fixtures/access.
 */
beforeEach(function () {
    mapinCopyAccessFixtures($this->app);
    config([
        'mapin.paths' => ['app/AccessFixture', 'resources/views/ax'],
        'mapin.functional.menu_providers' => [],
        'mapin.functional.access_providers' => [DefaultAccessProvider::class],
        'mapin.authorization' => [
            'calls' => [
                ['name' => 'userMay', 'checks' => [['kind' => 'permission', 'arg' => 0]]],
                ['name' => 'hasModuleAccess', 'checks' => [['kind' => 'module', 'arg' => 0]]],
                ['name' => 'canPerformAction', 'checks' => [['kind' => 'module', 'arg' => 0, 'action_arg' => 1]]],
            ],
            'authentication_middleware' => ['desk.open'],
            'access_middleware' => ['staff.only'],
            'handler_depth' => 1,
        ],
    ]);

    Route::get('/books', [BookController::class, 'index'])->name('books.index')->middleware('auth');
    Route::get('/books/{id}', [BookController::class, 'show'])->name('books.show');
    Route::post('/books', [BookController::class, 'store'])->name('books.store');
    Route::put('/books/{id}', [BookController::class, 'update'])->name('books.update');
    Route::delete('/books/{id}', [BookController::class, 'destroy'])->name('books.destroy');
    Route::get('/books-export', [BookController::class, 'export'])->name('books.export');
    Route::post('/books-dynamic', [BookController::class, 'dynamic'])->name('books.dynamic');

    Route::post('/books/reopen', [BookController::class, 'reopen'])->name('books.reopen');
    Route::post('/books/peek', [BookController::class, 'peek'])->name('books.peek');

    Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
    Route::post('/loans', [LoanController::class, 'store'])->name('loans.store');
    Route::post('/loans/renew', [LoanController::class, 'renew'])->name('loans.renew');
    Route::delete('/loans/{id}', [LoanController::class, 'destroy'])->name('loans.destroy');

    Route::get('/reports', ReportController::class.'@__invoke')->name('reports.index');
    Route::get('/stats', [ReportController::class, 'publicStats'])->name('stats');
    Route::post('/staff/close', fn () => 'ok')->name('staff.close')->middleware('staff.only');
    Route::post('/mystery', fn () => 'ok')->name('mystery')->middleware(['auth', 'mystery.gate']);
    Route::post('/admin/purge', fn () => 'ok')->name('purge')->middleware(['role:admin', 'can:purge,App\Models\Thing']);
});

afterEach(function () {
    mapinCleanupAccessFixtures($this->app);
});

function accessRecord(string $route): array
{
    Artisan::call('mapin:access', ['route' => $route, '--format' => 'json']);
    $envelope = json_decode(Artisan::output(), true);
    expect($envelope['found'])->toBeTrue();

    return $envelope['result']['route'];
}

/** @return array<int,string> "kind:name" of every blocking control of a record */
function accessControls(array $record): array
{
    return array_map(static fn (array $c): string => $c['kind'].':'.$c['name'], $record['controls']);
}

it('writes check edges with the mechanism: authorize, Gate, can, Spatie, Blade and the host\'s own calls', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));

    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::index', 'permission:books.view'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::show', 'permission:books.view'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::store', 'permission:books.create'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::guardEditor', 'permission:books.edit'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::dynamic', 'permission:(dynamic)'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_role', 'method:AccessFixture\ReportController::__invoke', 'role:admin'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_role', 'method:AccessFixture\ReportController::__invoke', 'role:librarian'))->toBeTrue();
    // The host's declared calls, one with an action.
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\ReportController::__invoke', 'permission:reports.view'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\LoanController::requireAccess', 'module:loans'))->toBeTrue();
    // A declaration is not a check.
    expect(mapinEdgeExists($store, 'defines_permission', 'method:AccessFixture\AccessRules::boot', 'permission:books.orphan'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\AccessRules::boot', 'permission:books.orphan'))->toBeFalse();

    // Blade: @can, @canany, @role compile to calls on the Gate and the user; the template's file is the asker.
    expect(mapinEdgeExists($store, 'checks_permission', 'file:resources/views/ax/books/show.blade.php', 'permission:books.edit'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_role', 'file:resources/views/ax/books/show.blade.php', 'role:librarian'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'file:resources/views/ax/partials/actions.blade.php', 'permission:books.create'))->toBeTrue();
    expect(mapinEdgeExists($store, 'checks_permission', 'file:resources/views/ax/partials/actions.blade.php', 'permission:books.delete'))->toBeTrue();

    $mechanisms = $store->pdo()->query(
        "SELECT json_extract(e.meta, '\$.mechanism'), json_extract(e.meta, '\$.guard') FROM edges e JOIN nodes f ON f.id = e.from_id
         JOIN nodes t ON t.id = e.to_id WHERE f.key = 'method:AccessFixture\\BookController::index' AND t.key = 'permission:books.view'",
    )->fetch(PDO::FETCH_NUM);
    expect($mechanisms)->toBe(['authorize', 'strict']);
    $guard = fn (string $from, string $to): ?string => $store->pdo()->query(
        "SELECT json_extract(e.meta, '\$.guard') FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
         WHERE f.key = '{$from}' AND t.key = '{$to}'",
    )->fetchColumn() ?: null;
    // An `if` around the check, an abort_unless around it, and a value that is only stored.
    expect($guard('method:AccessFixture\BookController::show', 'permission:books.view'))->toBe('branch');
    expect($guard('method:AccessFixture\BookController::guardEditor', 'permission:books.edit'))->toBe('strict');
    expect($guard('method:AccessFixture\BookController::export', 'permission:books.export'))->toBe('value');
});

it('says what protects each route, from the middleware, the handler and one method away', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $index = accessRecord('books.index');
    expect($index['protected'])->toBeTrue()
        ->and(accessControls($index))->toBe(['permission:books.view'])
        ->and($index['controls'][0]['via'])->toBe('handler')
        ->and($index['controls'][0]['file'])->toBe('app/AccessFixture/BookController.php');
    // `auth` is authentication, not an access control, and is not reported as unclassified.
    expect($index['unclassified_middleware'])->toBe([]);

    // One hop: update() calls guardEditor(), which holds the check.
    $update = accessRecord('books.update');
    expect($update['protected'])->toBeTrue()
        ->and(accessControls($update))->toBe(['permission:books.edit'])
        ->and($update['controls'][0]['via'])->toBe('one_hop');

    expect(accessControls(accessRecord('books.store')))->toBe(['permission:books.create']);
    expect(accessControls(accessRecord('books.show')))->toBe(['permission:books.view']);

    // Middleware: `can:` and `role:` are read by the generic provider.
    $purge = accessRecord('purge');
    expect(accessControls($purge))->toContain('permission:purge', 'role:admin')
        ->and($purge['controls'][0]['via'])->toBe('middleware');
});

it('does not count a route as protected when nothing asks, or when the check is only a value', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $destroy = accessRecord('books.destroy');
    expect($destroy['protected'])->toBeFalse()->and($destroy['controls'])->toBe([]);

    $export = accessRecord('books.export');
    expect($export['protected'])->toBeFalse()
        ->and($export['weak'])->toHaveCount(1)
        ->and($export['weak'][0]['name'])->toBe('books.export');

    $stats = accessRecord('stats');
    expect($stats['protected'])->toBeFalse();

    // A check whose ability is a runtime value still stops the request: it is counted, as dynamic.
    $dynamic = accessRecord('books.dynamic');
    expect($dynamic['protected'])->toBeTrue()
        ->and($dynamic['controls'][0]['kind'])->toBe('dynamic')
        ->and($dynamic['controls'][0]['name'])->toContain('ability');
});

it('counts the check of a helper that only returns a boolean when the caller acts on it', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $reopen = accessRecord('books.reopen');
    expect($reopen['protected'])->toBeTrue()
        ->and(accessControls($reopen))->toBe(['permission:books.reopen'])
        ->and($reopen['controls'][0]['guard'])->toBe('strict')
        ->and($reopen['controls'][0]['via'])->toBe('one_hop');

    // The answer is stored and never used to stop anything: still weak.
    $peek = accessRecord('books.peek');
    expect($peek['protected'])->toBeFalse()->and($peek['weak'])->toHaveCount(1);
});

it('applies a controller\'s own middleware, only and except included, and its parent\'s', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    // can:loans.manage is `only(['store', 'renew'])`.
    expect(accessControls(accessRecord('loans.store')))->toContain('permission:loans.manage');
    expect(accessControls(accessRecord('loans.renew')))->toContain('permission:loans.manage');
    expect(accessControls(accessRecord('loans.index')))->not->toContain('permission:loans.manage');
    // `loans.audit` is unknown and applies to everything but index; `desk.open` is the parent's, only on renew, declared as authentication.
    expect(accessRecord('loans.store')['unclassified_middleware'])->toBe(['loans.audit']);
    expect(accessRecord('loans.index')['unclassified_middleware'])->toBe([]);
    expect(accessRecord('loans.renew')['unclassified_middleware'])->toBe(['loans.audit']);

    // destroy() asks for the module and an action through the host's own calls, one hop away.
    $destroy = accessRecord('loans.destroy');
    expect($destroy['protected'])->toBeTrue()
        ->and(accessControls($destroy))->toContain('module:loans')
        ->and(array_values(array_filter(array_column($destroy['controls'], 'action'))))->toBe(['delete']);
});

it('classifies middleware: declared access middleware protects, unknown middleware is listed and does not', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $close = accessRecord('staff.close');
    expect($close['protected'])->toBeTrue()
        ->and($close['controls'][0]['kind'])->toBe('middleware')
        ->and($close['controls'][0]['mechanism'])->toBe('middleware:staff.only');

    $mystery = accessRecord('mystery');
    expect($mystery['protected'])->toBeFalse()
        ->and($mystery['unclassified_middleware'])->toBe(['mystery.gate']);
});

it('keeps what a view checks apart from what protects the route', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $show = accessRecord('books.show');
    $ui = array_map(static fn (array $c): string => $c['kind'].':'.$c['name'], $show['ui']);
    expect($ui)->toContain('permission:books.edit', 'role:librarian')
        ->and(accessControls($show))->not->toContain('permission:books.edit');

    // The partial the page includes is part of the page.
    $index = accessRecord('books.index');
    expect(array_column($index['ui'], 'name'))->toContain('books.create', 'books.delete');
});

it('lists unprotected routes that change data, filtered, in csv and as numbers in stats', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    Artisan::call('mapin:access', ['--unprotected' => true, '--writes' => true, '--format' => 'json']);
    $list = json_decode(Artisan::output(), true)['result'];
    $uris = array_column($list['routes'], 'uri');
    expect($uris)->toContain('/books/{id}', '/mystery')
        ->not->toContain('/books')                  // POST /books has Gate::authorize
        ->not->toContain('/stats');                  // a GET is not a write
    expect($list['unclassified_middleware'])->toHaveKey('mystery.gate');
    expect($list['summary']['write_unprotected'])->toBeGreaterThan(0);

    Artisan::call('mapin:access', ['--prefix' => 'books', '--format' => 'csv']);
    $csv = Artisan::output();
    expect($csv)->toContain('route,methods,uri')->and($csv)->toContain('permission')->and($csv)->toContain('books.edit');

    Artisan::call('mapin:stats', ['--json' => true]);
    $stats = json_decode(Artisan::output(), true)['result']['functional'];
    expect($stats['access']['routes'])->toBeGreaterThan(10)
        ->and($stats['access']['write_unprotected'])->toBe($list['summary']['write_unprotected']);
});

it('shows access in the screen sheet and counts a screen with a handler check as having a permission', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    Artisan::call('mapin:screen', ['screen' => 'books.index', '--json' => true]);
    $sheet = json_decode(Artisan::output(), true)['result'];
    expect(array_column($sheet['permissions'], 'name'))->toBe(['books.view'])
        ->and($sheet['permissions'][0]['mechanisms'])->toBe(['authorize']);

    Artisan::call('mapin:stats', ['--json' => true]);
    $coverage = json_decode(Artisan::output(), true)['result']['functional']['coverage'];
    expect($coverage['screens_with_permission'])->toBeGreaterThanOrEqual(2);
});

it('keeps the check edges through an incremental build, and drops a permission nothing uses any more', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::store', 'permission:books.create'))->toBeTrue();

    // Touch an unrelated file: the layer is rebuilt, the code-level edges must survive.
    file_put_contents(base_path('app/AccessFixture/AccessRules.php'), file_get_contents(base_path('app/AccessFixture/AccessRules.php'))."\n// touched\n");
    Artisan::call('mapin:build');
    $store = new SqliteStore(config('mapin.storage'));
    expect(mapinEdgeExists($store, 'checks_permission', 'method:AccessFixture\BookController::store', 'permission:books.create'))->toBeTrue();
    expect(accessRecord('books.store')['protected'])->toBeTrue();

    // Remove the only definition of books.orphan: its node goes with the last edge that pointed at it.
    $rules = base_path('app/AccessFixture/AccessRules.php');
    file_put_contents($rules, str_replace("        Gate::define('books.orphan', fn (\$user) => false);\n", '', (string) file_get_contents($rules)));
    Artisan::call('mapin:build');
    $store = new SqliteStore(config('mapin.storage'));
    expect($store->findNodeByKey('permission:books.orphan'))->toBeNull();
});
