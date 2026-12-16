<?php

declare(strict_types=1);

use AuthUserFixture\Clerk;
use AuthUserFixture\Member;
use AuthUserFixture\PanelController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/*
 * The logged-in user is the app's user model: `auth()->user()`, `Auth::user()` and `$request->user()`
 * (the framework types them as the Authenticatable contract, or not at all) reach the model of the
 * guard they name, from the booted app's auth config, at a confidence below a typed resolution. The
 * request a closure middleware receives untyped is the request. Fixtures in tests/Fixtures/auth-user;
 * the guess without a boot is in tests/Unit/AuthUsersTest.php.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/auth-user/app', $this->app->basePath('app/AuthUserFixture'));
    // The framework's own files that type the user, indexed as vendor (the suite indexes none).
    $framework = dirname((string) (new ReflectionClass(Request::class))->getFileName(), 2);
    foreach (['Http/Request.php', 'Support/Facades/Auth.php', 'Foundation/helpers.php', 'Contracts/Auth/Factory.php',
        'Contracts/Auth/Guard.php', 'Contracts/Auth/StatefulGuard.php', 'Contracts/Auth/Authenticatable.php'] as $file) {
        File::ensureDirectoryExists(dirname($this->app->basePath('auth-vendor/'.$file)));
        File::copy($framework.'/'.$file, $this->app->basePath('auth-vendor/'.$file));
    }
    config([
        'mapin.paths' => ['app/AuthUserFixture'],
        'mapin.vendor_paths' => ['auth-vendor'],
        'mapin.auto_paths' => false,
        'auth.defaults.guard' => 'web',
        'auth.guards.web' => ['driver' => 'session', 'provider' => 'users'],
        'auth.guards.clerks' => ['driver' => 'session', 'provider' => 'clerks'],
        'auth.providers.users' => ['driver' => 'eloquent', 'model' => Member::class],
        'auth.providers.clerks' => ['driver' => 'eloquent', 'model' => Clerk::class],
    ]);

    Route::get('/panel', [PanelController::class, 'index'])->name('panel.index');
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/AuthUserFixture'));
    File::deleteDirectory($this->app->basePath('auth-vendor'));
    @unlink(config('mapin.storage'));
});

/** @return array<int, array{from: string, line: int, resolution: string, confidence: float}> calls that reach a method */
function callsTo(string $method): array
{
    $stmt = (new SqliteStore(config('mapin.storage')))->pdo()->prepare(
        "SELECT f.key AS from_key, e.line, e.resolution, e.confidence FROM edges e
         JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
         WHERE e.type = 'calls' AND t.key = ? ORDER BY e.line",
    );
    $stmt->execute(['method:'.$method]);

    return array_map(static fn (array $row): array => [
        'from' => substr($row['from_key'], strrpos($row['from_key'], '::') + 2),
        'line' => (int) $row['line'],
        'resolution' => $row['resolution'],
        'confidence' => (float) $row['confidence'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

it('types the logged-in user as the default guard model, below a typed resolution', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    // Through a local variable the edge records `local_assign`, at the same confidence.
    expect(callsTo('AuthUserFixture\Member::canSeeLedger'))->toBe([
        ['from' => 'helper', 'line' => 12, 'resolution' => 'auth_user', 'confidence' => 0.8],
        ['from' => '__construct', 'line' => 13, 'resolution' => 'local_assign', 'confidence' => 0.8],
        ['from' => 'fromRequest', 'line' => 17, 'resolution' => 'auth_user', 'confidence' => 0.8],
        ['from' => 'facade', 'line' => 22, 'resolution' => 'auth_user', 'confidence' => 0.8],
        ['from' => 'stored', 'line' => 29, 'resolution' => 'local_assign', 'confidence' => 0.8],
    ]);
});

it('uses the model of the guard the code names, and none for a guard in a variable', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(array_column(callsTo('AuthUserFixture\Clerk::canCloseDrawer'), 'line', null))->toBe([34, 35, 36])
        ->and(array_unique(array_column(callsTo('AuthUserFixture\Clerk::canCloseDrawer'), 'from')))->toBe(['clerk']);
});

it('counts these calls in callers', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:callers', ['key' => 'method:AuthUserFixture\Member::canSeeLedger', '--json' => true]);
    $callers = array_values(array_filter(array_column(json_decode(Artisan::output(), true)['result'], 'key'), static fn (string $key): bool => str_starts_with($key, 'method:')));
    sort($callers);

    expect($callers)->toBe([
        'method:AuthUserFixture\AccountController::facade',
        'method:AuthUserFixture\AccountController::fromRequest',
        'method:AuthUserFixture\AccountController::helper',
        'method:AuthUserFixture\AccountController::stored',
        'method:AuthUserFixture\PanelController::__construct',
    ]);
});

it('reads the request of a closure middleware, so its check of the user protects the routes', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:access', ['route' => 'panel.index', '--format' => 'json']);
    $record = json_decode(Artisan::output(), true)['result']['route'];

    expect(array_map(static fn (array $c): string => $c['kind'].':'.$c['name'].' '.$c['via'], $record['controls']))
        ->toBe(['permission:ledger.view controller_hop_1']);
});
