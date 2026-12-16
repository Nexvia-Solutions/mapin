<?php

declare(strict_types=1);

use FunctionalFixture\OrderController;
use FunctionalFixture\SalesReportController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Functional\DefaultAccessProvider;
use Mapin\Store\SqliteStore;

/*
 * A menu and an ACL the application declares as arrays (SPEC.md section 4.3, "Declared arrays"),
 * read through a mapping: from the booted config when the key holds the array, from the files the
 * mapping names otherwise. The shop is invented: controllers and views from
 * tests/Fixtures/functional, the arrays from tests/Fixtures/declared.
 */
beforeEach(function () {
    mapinCopyFunctionalFixtures($this->app);
    File::copyDirectory(__DIR__.'/../Fixtures/declared', $this->app->basePath('declared'));
    config([
        'mapin.paths' => ['app/FunctionalFixture', 'resources/views/fx'],
        'mapin.functional.menu_providers' => [],
        'mapin.functional.access_providers' => [DefaultAccessProvider::class],
        'mapin.functional.declared_menus' => [['config' => 'shop.menu', 'files' => ['declared/navigation.php'], 'label' => 'name', 'sort' => 'sort']],
        'mapin.functional.declared_access' => [['config' => 'shop.acl', 'files' => ['declared/permissions.php'], 'label' => 'name', 'when_middleware' => ['staff']]],
    ]);
    app('translator')->addLines([
        'shop.menu.sales' => 'Sales',
        'shop.menu.orders' => 'Orders',
        'shop.menu.dashboard' => 'Dashboard',
        'shop.acl.sales' => 'Sales',
        'shop.acl.orders' => 'Orders',
    ], 'en');

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index')->middleware('staff');
    Route::get('/orders/{id}', [OrderController::class, 'show'])->name('orders.show')->middleware('staff:manager');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware('staff');
    Route::get('/reports/sales', SalesReportController::class.'@__invoke')->middleware('staff');
    Route::view('/about', 'fx.pages.about')->name('pages.about');
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('declared'));
    mapinCleanupFunctionalFixtures($this->app);
});

function declaredStore(): SqliteStore
{
    Artisan::call('mapin:build', ['--full' => true]);

    return new SqliteStore(config('mapin.storage'));
}

/** @return string[] "from -> to" for every edge of one type */
function declaredEdges(SqliteStore $store, string $type): array
{
    $rows = $store->pdo()->query(
        "SELECT f.key || ' -> ' || t.key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id WHERE e.type = '{$type}' ORDER BY 1",
    )->fetchAll(PDO::FETCH_COLUMN);

    return array_values(array_map('strval', $rows));
}

it('reads the menu from the files when the config has no such key, in sort order, labels translated', function () {
    $store = declaredStore();
    $items = $store->pdo()->query("SELECT key, json_extract(meta, '$.order') FROM nodes WHERE type = 'menu_item' ORDER BY key")->fetchAll(PDO::FETCH_KEY_PAIR);

    expect($items)->toBe(['menu:dashboard' => 1, 'menu:mail' => 3, 'menu:sales' => 2, 'menu:sales/orders' => 1, 'menu:sales/sales-report' => 2])
        ->and(declaredEdges($store, 'opens'))->toBe([
            'menu:dashboard -> screen:pages.about',
            'menu:sales -> screen:orders.index',
            'menu:sales/orders -> screen:orders.index',
            'menu:sales/sales-report -> screen:GET /reports/sales',
        ])
        ->and(declaredEdges($store, 'child_of'))->toContain('menu:sales/orders -> menu:sales');
});

it('prefers the booted config when the key holds the array', function () {
    config(['shop.menu' => [['key' => 'only', 'name' => 'Only entry', 'route' => 'orders.index']]]);
    $store = declaredStore();

    expect($store->pdo()->query("SELECT key FROM nodes WHERE type = 'menu_item'")->fetchAll(PDO::FETCH_COLUMN))->toBe(['menu:only-entry']);
});

it('gives each screen the permissions the ACL lists for its route, only where the enforcing middleware runs', function () {
    $store = declaredStore();

    expect(declaredEdges($store, 'requires_permission'))->toContain(
        'screen:orders.index -> permission:sales',
        'screen:orders.index -> permission:sales.orders',
        'screen:orders.show -> permission:sales.orders',
        'screen:orders.show -> permission:sales.orders.view',
    )
        // `pages.*` names the about page, but no `staff` middleware runs there to enforce it.
        ->and(array_filter(declaredEdges($store, 'requires_permission'), static fn (string $e): bool => str_starts_with($e, 'screen:pages.about')))->toBe([]);
});

it('keeps the label and the parent of a declared permission, and links it to its parent', function () {
    $store = declaredStore();
    $meta = json_decode((string) $store->pdo()->query("SELECT meta FROM nodes WHERE key = 'permission:sales.orders'")->fetchColumn(), true);

    expect($meta)->toMatchArray(['source' => 'declared', 'label' => 'Orders', 'parent' => 'sales'])
        ->and(declaredEdges($store, 'child_of'))->toContain('permission:sales.orders -> permission:sales', 'permission:sales.orders.view -> permission:sales.orders');
});

it('reports the enforcing middleware as handled, also on a route the ACL does not list', function () {
    $store = declaredStore();
    $routes = array_column(json_decode((string) $store->getMeta('access_report'), true)['routes'], null, 'route');

    expect($routes['route:POST /orders']['unclassified_middleware'])->toBe([])
        ->and($routes['route:POST /orders']['protected'])->toBeFalse()
        ->and($routes['route:GET /orders/{id}']['unclassified_middleware'])->toBe([])
        ->and($routes['route:GET /orders/{id}']['protected'])->toBeTrue();
});

it('writes the permission tree once however many builds run', function () {
    declaredStore();
    Artisan::call('mapin:build');
    $store = new SqliteStore(config('mapin.storage'));

    expect(array_filter(declaredEdges($store, 'child_of'), static fn (string $e): bool => str_starts_with($e, 'permission:')))->toHaveCount(2);
});

it('reads the same array as modules when the mapping says so', function () {
    config(['mapin.functional.declared_access' => [['files' => ['declared/permissions.php'], 'label' => 'name', 'as' => 'module', 'when_middleware' => 'staff']]]);
    $store = declaredStore();

    expect(declaredEdges($store, 'belongs_to_module'))->toContain('screen:orders.index -> module:sales')
        ->and($store->pdo()->query("SELECT name FROM nodes WHERE key = 'module:sales.orders'")->fetchColumn())->toBe('Orders');
});

it('reads nothing without a mapping', function () {
    config(['mapin.functional.declared_menus' => [], 'mapin.functional.declared_access' => []]);
    $store = declaredStore();

    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE type IN ('menu_item', 'permission')")->fetchColumn())->toBe(0);
});
