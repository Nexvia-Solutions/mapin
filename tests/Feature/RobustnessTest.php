<?php

declare(strict_types=1);

use Illuminate\Routing\Controller;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/**
 * Mapin is pointed at applications it has never seen, usually with an empty database: a fresh
 * clone, a CI job. Nothing in the app may take the build down. These controllers stand in for the
 * real ones that did (a login controller whose constructor reads a setting from the database).
 */
final class MapinRobustnessExplodingController extends Controller
{
    public function __construct()
    {
        $this->middleware('remember.device');

        throw new RuntimeException('SQLSTATE[HY000]: General error: 1 no such table: settings (Connection: sqlite, SQL: select * from "settings" where "token" = s3cr3t)');
    }

    public function login(): string
    {
        return 'login';
    }

    public function logout(): string
    {
        return 'logout';
    }
}

final class MapinRobustnessGuardedController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:reports.view');
    }

    public function index(): string
    {
        return 'reports';
    }
}

function mapinRouteMeta(SqliteStore $store, string $key): array
{
    $node = $store->findNodeByKey($key);

    return $node === null ? [] : (json_decode((string) $node['meta'], true) ?? []);
}

afterEach(function () {
    @unlink(config('mapin.storage'));
});

it('keeps building when a controller cannot be built to read its middleware', function () {
    Route::get('/login', [MapinRobustnessExplodingController::class, 'login'])->middleware('web');
    Route::post('/logout', [MapinRobustnessExplodingController::class, 'logout'])->middleware('web');
    Route::get('/reports', [MapinRobustnessGuardedController::class, 'index'])->middleware('web');

    $exit = Artisan::call('mapin:build', ['--full' => true, '--json' => true]);
    $report = json_decode(Artisan::output(), true);
    $store = new SqliteStore(config('mapin.storage'));

    expect($exit)->toBe(0);

    $login = mapinRouteMeta($store, 'route:GET /login');
    expect($login['middleware'])->toBe(['web'])
        ->and($login['middleware_incomplete'] ?? false)->toBeTrue();

    $reports = mapinRouteMeta($store, 'route:GET /reports');
    expect($reports['middleware'])->toBe(['web', 'can:reports.view'])
        ->and($reports)->not->toHaveKey('middleware_incomplete');

    $warnings = array_values(array_filter($report['warnings'], fn (string $w) => str_starts_with($w, 'routes: ')));
    expect($warnings)->toHaveCount(1);
    expect($warnings[0])
        ->toContain('MapinRobustnessExplodingController could not be built')
        ->toContain('RuntimeException: SQLSTATE[HY000]: General error: 1 no such table: settings')
        ->toContain('2 routes keep only the middleware declared on the route itself: GET /login, POST /logout')
        ->toContain('HasMiddleware::middleware()')
        ->not->toContain('s3cr3t')
        ->not->toContain('SQL:');

    $stored = $store->pdo()->query("SELECT warning FROM build_warnings WHERE warning LIKE 'routes: %'")->fetchAll(PDO::FETCH_COLUMN);
    expect($stored)->toBe($warnings);
});

it('drops the route warning once the router no longer produces it', function () {
    Route::get('/login', [MapinRobustnessExplodingController::class, 'login']);
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM build_warnings WHERE warning LIKE 'routes: %'")->fetchColumn())->toBe(1);

    Route::setRoutes(new RouteCollection);
    Route::get('/reports', [MapinRobustnessGuardedController::class, 'index']);
    Artisan::call('mapin:build');

    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM build_warnings WHERE warning LIKE 'routes: %'")->fetchColumn())->toBe(0);
});

it('keeps the route warning through a build that did not read the router', function () {
    Route::get('/login', [MapinRobustnessExplodingController::class, 'login']);
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:build', ['--no-boot' => true]);
    $store = new SqliteStore(config('mapin.storage'));

    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM build_warnings WHERE warning LIKE 'routes: %'")->fetchColumn())->toBe(1);
});

it('names a view by the namespace its directory is registered under', function () {
    $base = $this->app->basePath();
    File::copyDirectory(__DIR__.'/../Fixtures/robustness/packages', $base.'/packages');
    File::copyDirectory(__DIR__.'/../Fixtures/robustness/app', $base.'/app/RobustnessFixture');
    $this->app['view']->addNamespace('admin', $base.'/packages/Acme/Admin/src/Resources/views');
    Route::get('/admin/catalog', ['RobustnessFixture\\CatalogController', 'index'])->name('admin.catalog.index');

    try {
        Artisan::call('mapin:build', ['--full' => true]);
        $store = new SqliteStore(config('mapin.storage'));
        $fileOf = function (string $key) use ($store): ?string {
            $stmt = $store->pdo()->prepare('SELECT files.path FROM nodes JOIN files ON files.id = nodes.file_id WHERE nodes.key = ?');
            $stmt->execute([$key]);
            $path = $stmt->fetchColumn();

            return $path === false ? null : $path;
        };

        $views = 'packages/Acme/Admin/src/Resources/views';
        expect($fileOf('view:admin::catalog.index'))->toBe($views.'/catalog/index.blade.php')
            ->and($fileOf('view:admin::catalog.partials.row'))->toBe($views.'/catalog/partials/row.blade.php')
            ->and($store->findNodeByKey('view:packages.Acme.Admin.src.Resources.views.catalog.index'))->toBeNull();

        expect(mapinEdgeExists($store, 'renders', 'method:RobustnessFixture\\CatalogController::index', 'view:admin::catalog.index'))->toBeTrue()
            ->and(mapinEdgeExists($store, 'includes', 'view:admin::catalog.index', 'view:admin::catalog.partials.row'))->toBeTrue()
            ->and(mapinEdgeExists($store, 'includes', 'view:admin::catalog.index', 'view:admin::layouts.master'))->toBeTrue();

        $screen = $store->pdo()->query("SELECT name, meta FROM nodes WHERE type = 'screen'")->fetchAll(PDO::FETCH_ASSOC);
        expect(array_column($screen, 'name'))->toContain('Catalog');
    } finally {
        File::deleteDirectory($base.'/packages');
        File::deleteDirectory($base.'/app/RobustnessFixture');
    }
});
