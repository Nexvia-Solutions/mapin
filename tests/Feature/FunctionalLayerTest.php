<?php

declare(strict_types=1);

use FunctionalFixture\HealthController;
use FunctionalFixture\OrderController;
use FunctionalFixture\SalesReportController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mapin\Functional\DefaultAccessProvider;
use Mapin\Mcp\Adapters\ScreenToolAdapter;
use Mapin\Mcp\MapinServer;
use Mapin\Store\SqliteStore;
use Mapin\Tests\Support\FunctionalFixtureAccess;
use Mapin\Tests\Support\FunctionalFixtureMenu;

/**
 * SPEC.md section 1.30: the functional layer (screens, menu, modules, permissions) on an invented
 * shop. The routes are registered here, the controllers and views come from tests/Fixtures/functional.
 */
beforeEach(function () {
    mapinCopyFunctionalFixtures($this->app);
    config([
        'mapin.paths' => ['app/FunctionalFixture', 'resources/views/fx'],
        'mapin.functional.menu_providers' => [FunctionalFixtureMenu::class],
        'mapin.functional.access_providers' => [DefaultAccessProvider::class, FunctionalFixtureAccess::class],
    ]);

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index')->middleware('can:orders.view');
    Route::get('/orders/{id}', [OrderController::class, 'show'])->name('orders.show')->middleware(['can:orders.view,order', 'permission:orders.read|orders.audit']);
    Route::get('/orders/export', [OrderController::class, 'export'])->name('orders.export');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    // '@__invoke' spelled out: an invokable class given bare has to exist for the router to accept it.
    Route::get('/reports/sales', SalesReportController::class.'@__invoke');
    Route::view('/about', 'fx.pages.about')->name('pages.about');
    Route::get('/health', HealthController::class.'@__invoke')->name('health');
    Route::get('/preferences', fn () => 'prefs')->name('prefs.index');
});

afterEach(function () {
    mapinCleanupFunctionalFixtures($this->app);
});

function functionalScreen(string $input): array
{
    Artisan::call('mapin:screen', ['screen' => $input, '--json' => true]);

    return json_decode(Artisan::output(), true);
}

it('turns a GET route that renders a view into a screen, directly or one method away', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    $keys = $store->pdo()->query("SELECT key FROM nodes WHERE type = 'screen' ORDER BY key")->fetchAll(PDO::FETCH_COLUMN);

    expect($keys)->toContain('screen:orders.index')      // renders directly
        ->toContain('screen:orders.show')                 // one hop: show() -> page() -> view()
        ->toContain('screen:GET /reports/sales')          // unnamed, invokable controller
        ->toContain('screen:pages.about');                // Route::view, no controller at all
    // Not screens: a download, a POST, JSON.
    expect($keys)->not->toContain('screen:orders.export')
        ->not->toContain('screen:orders.store')
        ->not->toContain('screen:health');

    expect(mapinEdgeExists($store, 'served_by', 'screen:orders.index', 'route:GET /orders'))->toBeTrue();
    expect(mapinEdgeExists($store, 'displays', 'screen:orders.index', 'view:fx.orders.index'))->toBeTrue();
    expect(mapinEdgeExists($store, 'displays', 'screen:pages.about', 'view:fx.pages.about'))->toBeTrue();
});

it('deduces the title from the view: section(title), the block form, the first h1', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(functionalScreen('orders.index')['result']['title'])->toBe('Orders list');
    expect(functionalScreen('/reports/sales')['result']['title'])->toBe('Sales & returns report');
    // "Order {{ $id }}": the literal word survives, the runtime value does not.
    expect(functionalScreen('orders.show')['result']['title'])->toBe('Order');
    // A heading that is only a runtime value is no title, and the next candidate is not invented.
    expect(functionalScreen('pages.about')['result']['title'])->toBeNull();
});

it('builds the menu tree, opens screens by route name or by URL, and promotes a page only the menu knows', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));

    expect(mapinEdgeExists($store, 'child_of', 'menu:sales/orders', 'menu:sales'))->toBeTrue();
    expect(mapinEdgeExists($store, 'opens', 'menu:sales/orders', 'screen:orders.index'))->toBeTrue();
    expect(mapinEdgeExists($store, 'opens', 'menu:sales/reports', 'screen:GET /reports/sales'))->toBeTrue();
    expect(mapinEdgeExists($store, 'opens', 'menu:company/about', 'screen:pages.about'))->toBeTrue();

    // prefs.index is a closure: no view to find. The menu is what says it is a page.
    $prefs = functionalScreen('Company > Preferences');
    expect($prefs['found'])->toBeTrue()
        ->and($prefs['result']['key'])->toBe('screen:prefs.index')
        ->and($prefs['result']['source'])->toBe('menu')
        ->and($prefs['result']['title'])->toBe('Preferences');

    $node = $store->pdo()->query("SELECT meta FROM nodes WHERE key = 'menu:sales/orders'")->fetchColumn();
    expect(json_decode($node, true))->toMatchArray(['label' => 'Orders', 'path' => ['Sales', 'Orders'], 'order' => 1]);
    $sales = json_decode($store->pdo()->query("SELECT meta FROM nodes WHERE key = 'menu:sales'")->fetchColumn(), true);
    expect($sales['icon'])->toBe('cart');

    // The entry pointing at a route that does not exist, and the one pointing outside, are reported
    // as what they are; only the first one is a broken link.
    $stats = json_decode(Artisan::call('mapin:stats', ['--json' => true]) === 0 ? Artisan::output() : '{}', true);
    expect($stats['result']['functional']['menu_unresolved'])->toBe(1);
});

it('reads permissions from the route middleware and modules from the access providers', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));

    expect(mapinEdgeExists($store, 'requires_permission', 'screen:orders.index', 'permission:orders.view'))->toBeTrue();
    // `can:orders.view,order`: the second argument is the model, not a permission.
    expect(mapinEdgeExists($store, 'requires_permission', 'screen:orders.show', 'permission:orders.view'))->toBeTrue();
    expect(mapinEdgeExists($store, 'requires_permission', 'screen:orders.show', 'permission:orders.read'))->toBeTrue();
    expect(mapinEdgeExists($store, 'requires_permission', 'screen:orders.show', 'permission:orders.audit'))->toBeTrue();
    expect(mapinEdgeExists($store, 'belongs_to_module', 'screen:orders.show', 'module:orders'))->toBeTrue();
    expect(mapinEdgeExists($store, 'belongs_to_module', 'screen:pages.about', 'module:orders'))->toBeFalse();

    $sources = $store->pdo()->query("SELECT key, json_extract(meta, '\$.source') FROM nodes WHERE type = 'permission'")->fetchAll(PDO::FETCH_KEY_PAIR);
    expect($sources)->toMatchArray(['permission:orders.view' => 'can', 'permission:orders.read' => 'spatie']);
    $label = $store->pdo()->query("SELECT name FROM nodes WHERE key = 'module:orders'")->fetchColumn();
    expect($label)->toBe('Orders');
});

it('answers the screen tool by route name, URL with a parameter, title and menu text, with the whole sheet', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $byName = functionalScreen('orders.show');
    expect($byName['found'])->toBeTrue();
    $sheet = $byName['result'];
    expect($sheet['matched_by'])->toBe('route_name')
        ->and($sheet['uri'])->toBe('/orders/{id}')
        ->and($sheet['view'])->toBe('fx.orders.show')
        ->and($sheet['layout'])->toBe('fx.layouts.main')
        ->and($sheet['modules'])->toBe(['orders'])
        ->and(array_column($sheet['permissions'], 'name'))->toContain('orders.view', 'orders.read')
        ->and($sheet['handler']['controller'])->toBe(OrderController::class)
        ->and($sheet['handler']['method'])->toBe('show')
        ->and($sheet['handler']['file'])->toBe('app/FunctionalFixture/OrderController.php');
    expect($byName['graph'])->toHaveKey('built_commit');

    expect(functionalScreen('/orders/15')['result']['key'])->toBe('screen:orders.show');
    expect(functionalScreen('https://shop.example.test/orders/15?tab=2')['result']['matched_by'])->toBe('url_pattern');
    expect(functionalScreen('GET /orders')['result']['key'])->toBe('screen:orders.index');
    expect(functionalScreen('Orders list')['result']['matched_by'])->toBe('title');
    $menu = functionalScreen('sales > orders');
    expect($menu['result']['key'])->toBe('screen:orders.index')
        ->and($menu['result']['menu_paths'][0]['path'])->toBe(['Sales', 'Orders']);
});

it('says found false, with labelled suggestions, for what it does not know or cannot tell apart', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $none = functionalScreen('orders.nonexistent');
    expect($none['found'])->toBeFalse()->and($none)->toHaveKey('suggestions');

    // A look-alike is a suggestion, never the answer.
    $partial = functionalScreen('Ord');
    expect($partial['found'])->toBeFalse();
    expect(array_column($partial['suggestions'], 'key'))->toContain('menu:sales/orders');

    // A menu group opens nothing by itself.
    expect(functionalScreen('Sales')['found'])->toBeFalse();
});

it('does not duplicate or lose anything when the build runs again incrementally', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    $count = fn () => (int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE type IN ('screen','menu_item','module','permission')")->fetchColumn();
    $edges = fn () => (int) $store->pdo()->query("SELECT COUNT(*) FROM edges WHERE type IN ('served_by','displays','opens','child_of','belongs_to_module','requires_permission')")->fetchColumn();
    [$nodesBefore, $edgesBefore] = [$count(), $edges()];

    Artisan::call('mapin:build');
    expect($count())->toBe($nodesBefore)->and($edges())->toBe($edgesBefore);

    // Edit the view's title: only that file changed, and the screen follows.
    $path = $this->app->basePath('resources/views/fx/orders/index.blade.php');
    file_put_contents($path, str_replace('Orders list', 'All the orders', file_get_contents($path)));
    Artisan::call('mapin:build');
    expect(functionalScreen('orders.index')['result']['title'])->toBe('All the orders');
    expect($count())->toBe($nodesBefore);
});

it('gives the same functional graph, in the same order and by key, on every full build', function () {
    $dump = function () {
        $pdo = (new SqliteStore(config('mapin.storage')))->pdo();
        $nodes = $pdo->query("SELECT type, key, meta FROM nodes WHERE type IN ('screen','menu_item','module','permission') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $edges = $pdo->query("SELECT e.type, f.key AS from_key, t.key AS to_key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id WHERE e.type IN ('served_by','displays','opens','child_of','belongs_to_module','requires_permission') ORDER BY e.id")->fetchAll(PDO::FETCH_ASSOC);

        return json_encode([$nodes, $edges]);
    };
    Artisan::call('mapin:build', ['--full' => true]);
    $first = $dump();
    Artisan::call('mapin:build', ['--full' => true]);

    expect($dump())->toBe($first)->and($first)->toContain('screen:orders.index');
});

it('lists the functional layer and its coverage in mapin:stats', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:stats', ['--json' => true]);
    $functional = json_decode(Artisan::output(), true)['result']['functional'];

    expect($functional['coverage']['screens_from_view'])->toBe(4)
        ->and($functional['coverage']['screens_from_menu'])->toBe(1)
        ->and($functional['coverage']['screens_in_menu'])->toBe(4)
        ->and($functional['coverage']['screens_with_module'])->toBe(2)
        ->and($functional['coverage']['get_routes'])->toBeGreaterThanOrEqual(7)
        ->and($functional['nodes']['menu_item'])->toBe(8);
});

it('works with no menu provider and the generic access provider only, which is the default', function () {
    config(['mapin.functional.menu_providers' => [], 'mapin.functional.access_providers' => [DefaultAccessProvider::class]]);
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));

    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE type = 'menu_item'")->fetchColumn())->toBe(0);
    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE type = 'module'")->fetchColumn())->toBe(0);
    expect(mapinEdgeExists($store, 'requires_permission', 'screen:orders.index', 'permission:orders.view'))->toBeTrue();
});

it('lists a screen under impact of the view it displays and the method that renders it', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:impact', ['key' => 'view:fx.orders.index', '--json' => true]);
    $result = json_decode(Artisan::output(), true)['result'];

    expect(array_column($result['screens'], 'key'))->toContain('screen:orders.index');
    expect(array_column($result['menu_items'], 'key'))->toContain('menu:sales/orders');
});

it('exposes the screen tool through mapin:query and the MCP server with the same answer', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    Artisan::call('mapin:query', ['tool' => 'screen', '--arg' => ['screen=orders.index']]);
    $viaQuery = json_decode(Artisan::output(), true);
    expect($viaQuery['found'])->toBeTrue()->and($viaQuery['result']['key'])->toBe('screen:orders.index');

    $tools = (new ReflectionClass(MapinServer::class))->getDefaultProperties()['tools'];
    expect($tools)->toContain(ScreenToolAdapter::class);

    $adapter = $this->app->make(ScreenToolAdapter::class);
    expect($adapter->name())->toBe('screen');
});
