<?php

declare(strict_types=1);

use Fixture\Contracts\PricingEngine;
use Fixture\Http\Controllers\BookController;
use Fixture\Http\Controllers\DashboardController;
use Fixture\Services\StandardPricingEngine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/**
 * A literal URL that no route has as it is, but that a route takes as a parameter
 * (`axios.delete('/books/7')` is `DELETE /books/{book}`), with a route at the URL as it is always
 * winning (tests/Fixtures/js-literal).
 */
beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);

    File::ensureDirectoryExists($this->app->basePath('resources/js'));
    File::copyDirectory(__DIR__.'/../Fixtures/js-literal', $this->app->basePath('resources/js'));

    Route::get('/books/featured', [DashboardController::class, 'index']);
    Route::get('/books/{book}', [DashboardController::class, 'index']);
    Route::put('/books/{book}', [BookController::class, 'store']);
    Route::delete('/books/{book}', [BookController::class, 'store']);
    Route::post('/books/{book}/cover', [BookController::class, 'store']);
    Route::get('/books/{book}/pages/{page}', [DashboardController::class, 'index']);
    Route::get('/settings/general', [DashboardController::class, 'index']);
    Route::get('/exports/{name}.json', [DashboardController::class, 'index']);
    // Takes any one-segment URL: a route made only of parameters says nothing about a call.
    Route::get('/{slug}', [DashboardController::class, 'index']);
    $this->app->bind(PricingEngine::class, StandardPricingEngine::class);

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
    File::deleteDirectory($this->app->basePath('resources/js'));
});

/** @return array<int, string> line => route */
function jsLiteralRequests(): array
{
    $store = new SqliteStore(config('mapin.storage'));
    $stmt = $store->pdo()->prepare(
        "SELECT edges.line, t.key FROM edges JOIN nodes f ON f.id = edges.from_id JOIN nodes t ON t.id = edges.to_id
         WHERE edges.type = 'requests' AND f.key = 'file:resources/js/ids.js' ORDER BY edges.line",
    );
    $stmt->execute();

    return array_map('strval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

it('links a literal URL to the route that takes it as a parameter, by verb', function () {
    $requests = jsLiteralRequests();

    expect($requests[4] ?? null)->toBe('route:GET /books/{book}')
        ->and($requests[12] ?? null)->toBe('route:DELETE /books/{book}')
        ->and($requests[16] ?? null)->toBe('route:PUT /books/{book}')
        ->and($requests[20] ?? null)->toBe('route:POST /books/{book}/cover')
        ->and($requests[24] ?? null)->toBe('route:GET /books/{book}/pages/{page}');
});

it('keeps the route a literal URL names as it is over one that takes a parameter there', function () {
    expect(jsLiteralRequests()[8] ?? null)->toBe('route:GET /books/featured');
});

it('links nothing where no route takes the URL, and never a route made only of parameters', function () {
    $requests = jsLiteralRequests();

    expect($requests)->not->toHaveKey(28)
        ->and($requests)->not->toHaveKey(32)
        ->and($requests)->not->toHaveKey(36);
});

it('never lets a parameter take a last segment that ends like a file, unless the route writes the extension', function () {
    $requests = jsLiteralRequests();

    expect($requests)->not->toHaveKey(40)
        ->and($requests[44] ?? null)->toBe('route:GET /exports/{name}.json');
});

it('gives no request to the calls of a JS test file, unless the list of test files is emptied', function () {
    // A fresh store each time: a full build replaces the file, and an open connection keeps the old one.
    $from = static fn (string $file): int => (int) (new SqliteStore(config('mapin.storage')))->pdo()->query(
        "SELECT COUNT(*) FROM edges JOIN nodes f ON f.id = edges.from_id WHERE edges.type = 'requests' AND f.key = 'file:resources/js/{$file}'",
    )->fetchColumn();

    expect((new SqliteStore(config('mapin.storage')))->findNodeByKey('file:resources/js/ids.test.js'))->not->toBeNull()
        ->and($from('ids.test.js'))->toBe(0)
        ->and($from('__tests__/books.js'))->toBe(0);

    config(['mapin.js.test_files' => []]);
    Artisan::call('mapin:build', ['--full' => true]);

    expect($from('ids.test.js'))->toBe(1)
        ->and($from('__tests__/books.js'))->toBe(1);
});
