<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;
use TraitsFixture\ShelfController;

/*
 * A trait is recorded with its full name however it is written: imported with `use` or in the class's
 * own namespace (a group import is covered in tests/Unit/TraitNamesTest.php). So a call to one of its methods reaches the method, the
 * access analysis follows it, and a constant it declares is found. Fixtures in tests/Fixtures/traits.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/traits/app', $this->app->basePath('app/TraitsFixture'));
    config(['mapin.paths' => ['app/TraitsFixture'], 'mapin.auto_paths' => false]);

    Route::get('/shelves', [ShelfController::class, 'index'])->name('shelves.index');
    Route::get('/shelves/{id}', [ShelfController::class, 'show'])->name('shelves.show');
    Route::post('/shelves/stamp', [ShelfController::class, 'stamp'])->name('shelves.stamp');
    Route::post('/shelves/audit', [ShelfController::class, 'audit'])->name('shelves.audit');
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/TraitsFixture'));
    @unlink(config('mapin.storage'));
});

function traitStore(): PDO
{
    return (new SqliteStore(config('mapin.storage')))->pdo();
}

/** @return string[] */
function traitClassMeta(string $class, string $field): array
{
    $stmt = traitStore()->prepare('SELECT meta FROM nodes WHERE key = ?');
    $stmt->execute(['class:'.$class]);

    return json_decode((string) $stmt->fetchColumn(), true)[$field] ?? [];
}

/** @return string[] "kind:name via" of every blocking control of a route */
function traitControls(string $route): array
{
    Artisan::call('mapin:access', ['route' => $route, '--format' => 'json']);
    $record = json_decode(Artisan::output(), true)['result']['route'];

    return array_map(static fn (array $c): string => $c['kind'].':'.$c['name'].' '.$c['via'], $record['controls']);
}

it('records a trait with its full name, imported or in the same namespace', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(traitClassMeta('TraitsFixture\ShelfController', 'traits'))->toBe([
        'Illuminate\Foundation\Auth\Access\AuthorizesRequests',
        'TraitsFixture\Concerns\GuardsShelves',
        'TraitsFixture\Concerns\StampsShelves',
        'TraitsFixture\KeepsAudit',
    ])->and(traitClassMeta('TraitsFixture\Shelf', 'traits'))->toBe(['Illuminate\Database\Eloquent\SoftDeletes']);

    $edges = traitStore()->query(
        "SELECT t.key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
         WHERE e.type = 'uses_trait' AND f.key = 'class:TraitsFixture\\ShelfController' AND t.key LIKE 'class:TraitsFixture%' ORDER BY t.key",
    )->fetchAll(PDO::FETCH_COLUMN);
    expect($edges)->toBe(['class:TraitsFixture\Concerns\GuardsShelves', 'class:TraitsFixture\Concerns\StampsShelves', 'class:TraitsFixture\KeepsAudit']);
});

it('resolves a call to a trait method to the method, not to the class that uses the trait', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    $targets = traitStore()->query(
        "SELECT t.key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
         WHERE e.type = 'calls' AND f.key = 'method:TraitsFixture\\ShelfController::index'",
    )->fetchAll(PDO::FETCH_COLUMN);

    expect($targets)->toContain('method:TraitsFixture\Concerns\GuardsShelves::ensureShelfAccess')
        ->and($targets)->not->toContain('class:TraitsFixture\ShelfController');
});

it('counts a check in a trait method the handler calls, and finds a constant the trait declares', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(traitControls('shelves.index'))->toBe(['permission:shelves.manage one_hop'])
        ->and(traitControls('shelves.stamp'))->toBe(['permission:shelves.stamp one_hop'])
        ->and(traitControls('shelves.audit'))->toBe(['permission:shelves.audit one_hop'])
        ->and(traitControls('shelves.show'))->toBe(['permission:shelves.view handler']);
});
