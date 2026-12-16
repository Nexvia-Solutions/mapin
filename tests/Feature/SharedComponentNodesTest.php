<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mapin\Store\SqliteStore;

/**
 * A Blade component is used by many views and owned by none: the view that stops using it must not
 * take the component, and the edges of the views that still do, down with it.
 */
beforeEach(function () {
    File::ensureDirectoryExists(base_path('resources/views/shared'));
    file_put_contents(base_path('resources/views/shared/a.blade.php'), '<x-alert type="x" />');
    file_put_contents(base_path('resources/views/shared/b.blade.php'), '<x-alert type="y" />');
    file_put_contents(base_path('resources/views/shared/c.blade.php'), '<p>nothing</p>');
    config(['mapin.paths' => ['resources/views/shared']]);
});

afterEach(function () {
    File::deleteDirectory(base_path('resources/views/shared'));
    @unlink(config('mapin.storage'));
});

function componentUsers(): array
{
    $store = new SqliteStore(config('mapin.storage'));

    return $store->pdo()->query("SELECT f.key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes c ON c.id = e.to_id WHERE e.type = 'uses_component' AND c.key = 'component:alert' ORDER BY f.key")->fetchAll(PDO::FETCH_COLUMN);
}

it('keeps a component alive for the views that still use it when the last one to mention it stops', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    expect(componentUsers())->toBe(['view:shared.a', 'view:shared.b']);

    // b was the last to be read, so it used to own the node. It stops using the component.
    file_put_contents(base_path('resources/views/shared/b.blade.php'), '<p>none now</p>');
    Artisan::call('mapin:build');

    expect(componentUsers())->toBe(['view:shared.a']);
});

it('keeps the edges of views that did not change when another file changes, and the component owns no file', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    file_put_contents(base_path('resources/views/shared/c.blade.php'), '<p>other text</p>');
    Artisan::call('mapin:build');
    $store = new SqliteStore(config('mapin.storage'));

    expect(componentUsers())->toBe(['view:shared.a', 'view:shared.b'])
        ->and($store->pdo()->query("SELECT file_id FROM nodes WHERE key = 'component:alert'")->fetchColumn())->toBeNull();
});

it('removes the component once nobody uses it', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    file_put_contents(base_path('resources/views/shared/a.blade.php'), '<p>a</p>');
    file_put_contents(base_path('resources/views/shared/b.blade.php'), '<p>b</p>');
    Artisan::call('mapin:build');
    $store = new SqliteStore(config('mapin.storage'));

    expect((int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE key = 'component:alert'")->fetchColumn())->toBe(0);
});

it('releases the file a component was owned by in a graph built before', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $store = new SqliteStore(config('mapin.storage'));
    $store->pdo()->exec("UPDATE nodes SET file_id = (SELECT id FROM files WHERE path LIKE '%b.blade.php') WHERE key = 'component:alert'");
    file_put_contents(base_path('resources/views/shared/b.blade.php'), '<p>none</p>');
    Artisan::call('mapin:build');

    expect(componentUsers())->toBe(['view:shared.a']);
});
