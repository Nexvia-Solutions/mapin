<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/*
 * A mention that starts with `//` is a code comment or the host part of a URL, never a path of
 * the application. Trimmed to `/` it used to link to the home route (and `http://login...` to
 * `/login`).
 */
beforeEach(function () {
    File::ensureDirectoryExists($this->app->basePath('docs'));
    File::put($this->app->basePath('docs/slashes.md'), implode("\n", [
        '# Comments',
        '',
        'Commented-out code still starts with `//` in three controllers.',
        '',
        '# Access',
        '',
        'Open http://login.example.test/ in the browser, or the CDN copy at //cdn.example.test/app.js.',
        '',
        '# Real routes',
        '',
        'The home page is `/` and the form posts to /login.',
        '',
    ]));

    Route::get('/', fn () => 'home');
    Route::get('/login', fn () => 'login');
    Route::post('/login', fn () => 'login');

    Artisan::call('mapin:build', ['--full' => true]);
    $this->store = new SqliteStore(config('mapin.storage'));
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('docs'));
    @unlink(config('mapin.storage'));
});

it('does not read a // comment as the home route', function () {
    expect(mapinEdgeExists($this->store, 'documents', 'section:docs/slashes.md#comments', 'route:GET /'))->toBeFalse();
});

it('does not read the host part of a URL as a route', function () {
    $edges = $this->store->pdo()->query(
        "SELECT COUNT(*) FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'documents' AND f.key = 'section:docs/slashes.md#access'",
    )->fetchColumn();

    // Not even as an ambiguous candidate list: `//login` used to offer both /login routes.
    $unresolved = $this->store->pdo()->query("SELECT COUNT(*) FROM unresolved WHERE kind = 'documents' AND expression LIKE '//%'")->fetchColumn();

    expect((int) $edges)->toBe(0)
        ->and((int) $unresolved)->toBe(0);
});

it('still links real route mentions, the bare / included', function () {
    expect(mapinEdgeExists($this->store, 'documents', 'section:docs/slashes.md#real-routes', 'route:GET /'))->toBeTrue();

    $ambiguous = $this->store->pdo()->query("SELECT COUNT(*) FROM unresolved WHERE kind = 'documents' AND expression = '/login'")->fetchColumn();
    expect((int) $ambiguous)->toBe(1);
});

it('answers no route for a URI that starts with //', function () {
    expect($this->store->findRoutesByUri('//'))->toBe([])
        ->and($this->store->findRoutesByUri('//login'))->toBe([])
        ->and($this->store->findRoutesByUri('/login'))->toHaveCount(2);
});
