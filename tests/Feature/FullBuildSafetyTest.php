<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mapin\Store\Schema;
use Mapin\Store\SqliteStore;
use Mapin\Tests\Support\ExplodingExtractor;

/**
 * SPEC.md 1.28. `mapin:build --full` used to delete the graph file before it knew whether the build
 * would finish, taking with it the three things a rebuild cannot give back: the queries that found
 * nothing, the files that failed to compile, and the build history. It died on a project too big for
 * its memory limit and left no graph at all.
 */
beforeEach(function () {
    File::ensureDirectoryExists($this->app->basePath('app/MapinFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/app', $this->app->basePath('app/MapinFixture'));
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/MapinFixture'));
    foreach (['', '-wal', '-shm', '.building', '.building-wal', '.building-shm'] as $suffix) {
        @unlink(config('mapin.storage').$suffix);
    }
});

function mapinCount(SqliteStore $store, string $table): int
{
    return (int) $store->pdo()->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
}

it('carries the misses, warnings and build history of the old graph into a full rebuild, ids and export marks included', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    $store = new SqliteStore(config('mapin.storage'));
    $store->recordQueryMiss('find', ['name' => 'Nope'], []);
    $store->recordQueryMiss('find', ['name' => 'NopeToo'], []);
    $store->pdo()->exec("UPDATE query_misses SET exported_at = '2026-01-02T00:00:00+00:00' WHERE id = 1");
    // No "file.php: " prefix, so pruning leaves it alone: it is not about a file that can be fixed.
    $store->recordBuildWarnings(['LLM extraction failed: timeout']);
    $store->pdo()->exec("UPDATE build_warnings SET first_seen_at = '2026-01-01T00:00:00+00:00', exported_at = '2026-01-03T00:00:00+00:00'");
    $buildsBefore = mapinCount($store, 'builds');
    $lastBuildBefore = (int) $store->lastBuild()['id'];
    unset($store);

    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    $store = new SqliteStore(config('mapin.storage'));
    $misses = $store->pdo()->query('SELECT id, exported_at FROM query_misses ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    expect($misses)->toBe([
        ['id' => 1, 'exported_at' => '2026-01-02T00:00:00+00:00'],
        ['id' => 2, 'exported_at' => null],
    ]);

    $warning = $store->pdo()->query('SELECT warning, first_seen_at, exported_at FROM build_warnings')->fetchAll(PDO::FETCH_ASSOC);
    expect($warning)->toBe([[
        'warning' => 'LLM extraction failed: timeout',
        'first_seen_at' => '2026-01-01T00:00:00+00:00',
        'exported_at' => '2026-01-03T00:00:00+00:00',
    ]]);

    expect(mapinCount($store, 'builds'))->toBe($buildsBefore + 1);
    $last = $store->lastBuild();
    expect($last['mode'])->toBe('full')
        ->and((int) $last['id'])->toBeGreaterThan($lastBuildBefore);
    // The graph itself is the new one, not the old one carried over.
    expect(mapinCount($store, 'nodes'))->toBeGreaterThan(0);
});

it('leaves the live graph exactly as it was when a full build fails halfway, and leaves no half-built file', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);
    $path = config('mapin.storage');

    $store = new SqliteStore($path);
    $store->recordQueryMiss('find', ['name' => 'Nope'], []);
    $nodes = mapinCount($store, 'nodes');
    $builds = mapinCount($store, 'builds');
    expect($nodes)->toBeGreaterThan(0);
    unset($store);

    config(['mapin.extractors' => [ExplodingExtractor::class]]);
    expect(fn () => Artisan::call('mapin:build', ['--full' => true]))->toThrow(RuntimeException::class, 'exploded on');

    $store = new SqliteStore($path);
    expect(mapinCount($store, 'nodes'))->toBe($nodes)
        ->and(mapinCount($store, 'builds'))->toBe($builds)
        ->and(mapinCount($store, 'query_misses'))->toBe(1);
    foreach (['.building', '.building-wal', '.building-shm'] as $suffix) {
        expect(file_exists($path.$suffix))->toBeFalse();
    }
});

it('still builds when the first full build has nothing to carry over', function () {
    expect(file_exists(config('mapin.storage')))->toBeFalse();

    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    $store = new SqliteStore(config('mapin.storage'));
    expect(mapinCount($store, 'nodes'))->toBeGreaterThan(0)
        ->and(mapinCount($store, 'builds'))->toBe(1);
});

it('throws away what an earlier crashed build left behind and builds anyway', function () {
    $path = config('mapin.storage');
    file_put_contents($path.'.building', 'not a database, whatever a killed build left');
    file_put_contents($path.'.building-wal', 'stale journal');

    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    expect(file_exists($path.'.building'))->toBeFalse()
        ->and(file_exists($path.'.building-wal'))->toBeFalse();
    expect(mapinCount(new SqliteStore($path), 'nodes'))->toBeGreaterThan(0);
});

it('does not leave the old graph\'s journal next to the new file', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    // A stale -wal here would be replayed into the file that replaced the one it belongs to.
    $pdo = new PDO('sqlite:'.config('mapin.storage'));
    expect($pdo->query('PRAGMA integrity_check')->fetchColumn())->toBe('ok');
});

it('keeps the history when the schema version changes and the graph is reset', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);
    $store = new SqliteStore(config('mapin.storage'));
    $store->recordQueryMiss('find', ['name' => 'Nope'], []);
    $store->pdo()->exec("UPDATE query_misses SET exported_at = '2026-01-02T00:00:00+00:00'");
    $buildsBefore = mapinCount($store, 'builds');
    // An older schema: a version number that is not the current one, and a column the current
    // schema does not have.
    $store->pdo()->exec("UPDATE meta SET value = '1' WHERE key = 'schema_version'");
    $store->pdo()->exec('ALTER TABLE query_misses ADD COLUMN obsolete TEXT');
    unset($store);

    $store = new SqliteStore(config('mapin.storage'));

    expect(mapinCount($store, 'nodes'))->toBe(0);
    expect($store->pdo()->query('SELECT exported_at FROM query_misses')->fetchAll(PDO::FETCH_COLUMN))
        ->toBe(['2026-01-02T00:00:00+00:00']);
    expect(mapinCount($store, 'builds'))->toBe($buildsBefore);
    expect($store->pdo()->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn())
        ->toBe((string) Schema::CURRENT_VERSION);
});

it('reads history from a graph without creating one, and treats a file that is not a database as empty', function () {
    $missing = sys_get_temp_dir().'/mapin-history-'.bin2hex(random_bytes(6)).'.sqlite';
    expect(SqliteStore::readHistory($missing))->toBe([])
        ->and(file_exists($missing))->toBeFalse();

    file_put_contents($missing, 'this is not sqlite');
    try {
        expect(SqliteStore::readHistory($missing))->toBe([]);
    } finally {
        @unlink($missing);
    }
});
