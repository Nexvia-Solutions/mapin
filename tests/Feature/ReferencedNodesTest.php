<?php

declare(strict_types=1);

use Fixture\Http\Controllers\DashboardController;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/**
 * Nodes that a file only references (a view it renders, a table it writes, a route it links to)
 * belong to whoever declares them. Resolving a reference must never take that away: not the
 * declaring file of a view, and not the edges other files already have to a route.
 */
beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
});

function mapinNodeFile(SqliteStore $store, string $key): ?string
{
    $stmt = $store->pdo()->prepare('SELECT files.path FROM nodes LEFT JOIN files ON files.id = nodes.file_id WHERE nodes.key = ?');
    $stmt->execute([$key]);
    $path = $stmt->fetchColumn();

    return $path === false ? null : $path;
}

it('keeps the file of a view that a controller renders', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));

    expect(mapinEdgeExists($store, 'renders', 'method:'.DashboardController::class.'::index', 'view:dashboard.index'))->toBeTrue();
    expect(mapinNodeFile($store, 'view:dashboard.index'))->toBe('resources/views/dashboard/index.blade.php');
});

it('keeps the file of a rendered view through an incremental build of the controller', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $controller = $this->app->basePath('app/MapinFixture/Http/Controllers/DashboardController.php');
    file_put_contents($controller, file_get_contents($controller)."\n// touched\n");

    Artisan::call('mapin:build');
    $store = new SqliteStore(config('mapin.storage'));

    expect(mapinNodeFile($store, 'view:dashboard.index'))->toBe('resources/views/dashboard/index.blade.php');
});

it('keeps links to a route from files an incremental build did not touch', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    $from = 'method:'.DashboardController::class.'::bookIndexLink';
    expect(mapinEdgeExists($store, 'links_route', $from, 'route:GET /dashboard'))->toBeTrue();
    $routeIdBefore = $store->findNodeByKey('route:GET /dashboard')['id'] ?? null;

    $unrelated = $this->app->basePath('app/MapinFixture/Services/ShippingCalculator.php');
    file_put_contents($unrelated, file_get_contents($unrelated)."\n// touched\n");
    Artisan::call('mapin:build', ['--json' => true]);
    $report = json_decode(Artisan::output(), true);

    expect($report['files_changed'])->toBe(1);
    expect(mapinEdgeExists($store, 'links_route', $from, 'route:GET /dashboard'))->toBeTrue('DashboardController.php did not change, so its link must still be there');
    expect($store->findNodeByKey('route:GET /dashboard')['id'] ?? null)->toBe($routeIdBefore);
});

it('drops a route that is gone, and the links to it with it', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    expect($store->findNodeByKey('route:GET /dashboard'))->not->toBeNull();

    Route::setRoutes(new RouteCollection);
    Route::get('/home', [DashboardController::class, 'index'])->name('home');
    Artisan::call('mapin:build');

    expect($store->findNodeByKey('route:GET /dashboard'))->toBeNull();
    expect($store->findNodeByKey('route:GET /home'))->not->toBeNull();
    expect(mapinEdgeExists($store, 'links_route', 'method:'.DashboardController::class.'::bookIndexLink', 'route:GET /dashboard'))->toBeFalse();
});
