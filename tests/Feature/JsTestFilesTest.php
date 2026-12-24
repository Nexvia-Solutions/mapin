<?php

declare(strict_types=1);

use Fixture\Http\Controllers\BookController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/**
 * One list says which JS files are tests (`mapin.js.test_files`, SPEC.md sections 4.7 and 4.9):
 * the same files carry the `test` mark and give their HTTP calls no `requests` edge
 * (tests/Fixtures/js-test-files: the same call under `test/`, `latest/` and `contest/`).
 */
beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);
    File::ensureDirectoryExists($this->app->basePath('resources/js'));
    File::copyDirectory(__DIR__.'/../Fixtures/js-test-files', $this->app->basePath('resources/js'));
    Route::delete('/books/{book}', [BookController::class, 'store']);
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
    File::deleteDirectory($this->app->basePath('resources/js'));
});

/** @return array{test: bool, requests: int} */
function jsTestFile(string $folder): array
{
    // A fresh store each time: a full build replaces the file, and an open connection keeps the old one.
    $store = new SqliteStore(config('mapin.storage'));
    $key = "file:resources/js/{$folder}/books.js";
    $meta = json_decode((string) ($store->findNodeByKey($key)['meta'] ?? 'null'), true);
    $stmt = $store->pdo()->prepare("SELECT COUNT(*) FROM edges JOIN nodes f ON f.id = edges.from_id WHERE edges.type = 'requests' AND f.key = ?");
    $stmt->execute([$key]);

    return ['test' => ($meta['test'] ?? false) === true, 'requests' => (int) $stmt->fetchColumn()];
}

it('marks a file under a test folder and gives its call no request, but not one under latest/ or contest/', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(jsTestFile('test'))->toBe(['test' => true, 'requests' => 0])
        ->and(jsTestFile('latest'))->toBe(['test' => false, 'requests' => 1])
        ->and(jsTestFile('contest'))->toBe(['test' => false, 'requests' => 1]);
});

it('decides the mark and the request from the same configured list', function () {
    config(['mapin.js.test_files' => ['latest/']]);
    Artisan::call('mapin:build', ['--full' => true]);

    expect(jsTestFile('latest'))->toBe(['test' => true, 'requests' => 0])
        ->and(jsTestFile('test'))->toBe(['test' => false, 'requests' => 1])
        ->and(jsTestFile('contest'))->toBe(['test' => false, 'requests' => 1]);

    config(['mapin.js.test_files' => []]);
    Artisan::call('mapin:build', ['--full' => true]);

    expect(jsTestFile('test'))->toBe(['test' => false, 'requests' => 1])
        ->and(jsTestFile('latest'))->toBe(['test' => false, 'requests' => 1]);
});
