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
 * JS calls whose URL the file builds itself: template literals, `+` chains, constants of the same
 * file and clients made with `axios.create()`, matched to routes by shape and verb
 * (tests/Fixtures/js-built).
 */
beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);

    File::ensureDirectoryExists($this->app->basePath('resources/js'));
    File::copyDirectory(__DIR__.'/../Fixtures/js-built', $this->app->basePath('resources/js'));

    Route::get('/books', [DashboardController::class, 'index']);
    Route::post('/books', [BookController::class, 'store']);
    Route::get('/books/featured', [DashboardController::class, 'index']);
    Route::get('/books/{book}', [DashboardController::class, 'index']);
    Route::put('/books/{book}', [BookController::class, 'store']);
    Route::delete('/books/{book}', [BookController::class, 'store']);
    // A POST on the book itself, like a toggle: a POST that spoofs PUT or DELETE must not land here.
    Route::post('/books/{book}', [BookController::class, 'store']);
    Route::post('/books/{book}/cover', [BookController::class, 'store']);
    Route::get('/books/{book}/pages/{page}', [DashboardController::class, 'index']);
    Route::get('/settings/general', [DashboardController::class, 'index']);
    Route::get('/settings/billing', [DashboardController::class, 'index']);
    $this->app->bind(PricingEngine::class, StandardPricingEngine::class);

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
    File::deleteDirectory($this->app->basePath('resources/js'));
});

/** @return array<int, array{line: int, route: string, meta: array<string, mixed>}> */
function jsRequests(SqliteStore $store, string $file): array
{
    $stmt = $store->pdo()->prepare(
        "SELECT edges.line, t.key AS route, edges.meta FROM edges JOIN nodes f ON f.id = edges.from_id JOIN nodes t ON t.id = edges.to_id
         WHERE edges.type = 'requests' AND f.key = ? ORDER BY edges.line, t.key",
    );
    $stmt->execute(['file:resources/js/'.$file]);

    return array_map(static fn (array $r): array => [
        'line' => (int) $r['line'],
        'route' => (string) $r['route'],
        'meta' => json_decode((string) $r['meta'], true) ?? [],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** @return string[] "line route" for every requests edge of the file */
function jsRequestLines(SqliteStore $store, string $file): array
{
    return array_map(static fn (array $r): string => $r['line'].' '.$r['route'], jsRequests($store, $file));
}

it('matches a template literal to the route of the same shape and verb', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'books.js');

    expect($lines)->toContain('8 route:GET /books/{book}')
        ->toContain('12 route:PUT /books/{book}')
        ->toContain('16 route:DELETE /books/{book}')
        ->toContain('20 route:GET /books/{book}/pages/{page}');
});

it('leaves the query string out of the URL', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'books.js');

    expect($lines)->toContain('24 route:GET /books')
        ->toContain('28 route:GET /books');
});

it('reads a constant of the same file, alone or as the start of a template literal', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'books.js');

    expect($lines)->toContain('32 route:GET /books')
        ->toContain('36 route:POST /books/{book}/cover');
});

it('reads nothing when the URL starts with something the file does not spell out', function () {
    $store = new SqliteStore(config('mapin.storage'));
    $lines = jsRequestLines($store, 'books.js');

    expect(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '40 ')))->toBe([]);
    $rows = $store->pdo()->query("SELECT COUNT(*) FROM unresolved WHERE kind = 'requests' AND line = 40")->fetchColumn();
    expect((int) $rows)->toBe(0);
});

it('never lets a runtime part stand for a literal segment of a route', function () {
    $store = new SqliteStore(config('mapin.storage'));
    $lines = jsRequestLines($store, 'books.js');

    expect(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '44 ')))->toBe([]);
    $rows = $store->pdo()->query("SELECT COUNT(*) FROM unresolved WHERE kind = 'requests' AND line = 44")->fetchColumn();
    expect((int) $rows)->toBe(0);
});

it('pairs the branches of a URL and a verb chosen by the same condition', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'books.js');
    $save = array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '53 ')));

    expect($save)->toBe(['53 route:POST /books', '53 route:PUT /books/{book}']);
});

it('takes the verb a POST asks for with _method, branch by branch', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'books.js');

    expect(array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '93 '))))
        ->toBe(['93 route:POST /books', '93 route:PUT /books/{book}']);
    expect(array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '97 '))))
        ->toBe(['97 route:DELETE /books/{book}']);

    // `payment_method_id` is not `_method`: the call stays a POST.
    $edges = jsRequests(new SqliteStore(config('mapin.storage')), 'books.js');
    $store = array_values(array_filter($edges, static fn (array $e): bool => $e['line'] === 101));
    expect($store[0]['route'])->toBe('route:POST /books');
    expect($store[0]['meta']['verb'])->toBe('POST');
});

it('reads the verb past nested calls in the options and from an options constant', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'books.js');

    expect($lines)->toContain('60 route:POST /books')
        ->toContain('67 route:POST /books');
});

it('treats options it cannot read as an unknown verb, matched by the URL alone', function () {
    $store = new SqliteStore(config('mapin.storage'));

    expect(jsRequestLines($store, 'books.js'))->toContain('71 route:GET /books/featured');

    $row = $store->pdo()->query("SELECT expression, member, candidates FROM unresolved WHERE kind = 'requests' AND line = 75")->fetch(PDO::FETCH_ASSOC);
    expect($row)->not->toBeFalse();
    expect($row['expression'])->toBe('/books/{}');
    expect($row['member'])->toBeNull();
    expect(json_decode((string) $row['candidates'], true))->toEqualCanonicalizing([
        'route:GET /books/{book}', 'route:PUT /books/{book}', 'route:DELETE /books/{book}', 'route:POST /books/{book}',
    ]);
});

it('records what the call wrote next to the URL it matched', function () {
    $edges = jsRequests(new SqliteStore(config('mapin.storage')), 'books.js');
    $cover = array_values(array_filter($edges, static fn (array $e): bool => $e['line'] === 36));

    expect($cover[0]['meta'])->toBe(['verb' => 'POST', 'url' => '/books/{}/cover', 'source' => '`${BOOKS}/${id}/cover`']);
});

it('follows clients made with axios.create, imported or re-exported, and nothing else', function () {
    $lines = jsRequestLines(new SqliteStore(config('mapin.storage')), 'catalog.js');

    expect($lines)->toBe([
        '9 route:POST /books',
        '13 route:GET /books/{book}',
        '17 route:DELETE /books/{book}',
    ]);
});
