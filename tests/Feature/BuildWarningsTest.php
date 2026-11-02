<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Mapin\Store\SqliteStore;

/**
 * mapin:misses's sibling for the other kind of signal a build already produces and used to lose -
 * see SPEC.md 1.22. Reuses the blade-compiler fixture's own broken.blade.php (already exercised in
 * BladeCompilerTest.php for the graceful-degradation path itself) as a real, reliable way to
 * trigger a genuine build warning, rather than inventing a second broken fixture just for this.
 */
beforeEach(function () {
    mapinCopyBladeCompilerFixtures($this->app);
    config(['mapin.paths' => ['app/BladeCompilerFixture', 'resources/views/blade-compiler']]);
});

afterEach(function () {
    mapinCleanupBladeCompilerFixtures($this->app);
    File::delete($this->app->basePath('docs/mapin-warnings.jsonl'));
});

it('records a build warning once, and the same warning recurring on a later build does not duplicate it', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    $store = new SqliteStore(config('mapin.storage'));
    $warnings = $store->unexportedBuildWarnings();
    expect($warnings)->toHaveCount(1);
    expect($warnings[0]['warning'])->toContain('broken.blade.php');

    // broken.blade.php is still there, untouched - a second full build hits the exact same
    // problem again. Recording it a second time must not create a second row.
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);
    expect($store->unexportedBuildWarnings())->toHaveCount(1);
});

it('mapin:warnings exports unexported warnings to a JSONL file in the host project, then reports nothing new on the next run', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    $this->artisan('mapin:warnings', ['--json' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('"exported": 1');

    $path = $this->app->basePath('docs/mapin-warnings.jsonl');
    expect(file_exists($path))->toBeTrue();

    $lines = array_filter(explode("\n", (string) file_get_contents($path)));
    expect($lines)->toHaveCount(1);
    $decoded = json_decode($lines[array_key_first($lines)], true);
    expect($decoded['warning'])->toContain('broken.blade.php');

    // Second run: the same warning is still in the database (and will keep recurring on every
    // build until broken.blade.php is fixed), but already marked exported - no duplicate line.
    $this->artisan('mapin:warnings', ['--json' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('"exported": 0');

    $linesAfter = array_filter(explode("\n", (string) file_get_contents($path)));
    expect($linesAfter)->toHaveCount(1);
});

it('removes a warning in the build that shows its file was fixed, exported or not', function (bool $exportFirst) {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);
    if ($exportFirst) {
        $this->artisan('mapin:warnings', ['--json' => true])->assertExitCode(0);
    }
    $store = new SqliteStore(config('mapin.storage'));
    $rows = static fn () => (int) $store->pdo()->query('SELECT COUNT(*) FROM build_warnings')->fetchColumn();
    expect($rows())->toBe(1);

    file_put_contents($this->app->basePath('resources/views/blade-compiler/broken.blade.php'), "<p>fixed</p>\n");
    $this->artisan('mapin:build')->assertExitCode(0);

    expect($rows())->toBe(0);
})->with(['already exported' => true, 'never exported' => false]);

it('keeps the warning of a file that is still broken through an incremental build that does not touch it', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);
    $this->artisan('mapin:warnings', ['--json' => true])->assertExitCode(0);

    // A different file changes, so a build really runs, but broken.blade.php is not parsed again.
    file_put_contents($this->app->basePath('resources/views/blade-compiler/order-summary.blade.php'), "<p>changed</p>\n");
    $this->artisan('mapin:build')->assertExitCode(0);

    $store = new SqliteStore(config('mapin.storage'));
    $kept = $store->pdo()->query('SELECT warning FROM build_warnings')->fetchAll(PDO::FETCH_COLUMN);
    expect($kept)->toHaveCount(1)->and($kept[0])->toContain('broken.blade.php');
});

it('removes the warning of a file that was deleted', function () {
    $this->artisan('mapin:build', ['--full' => true])->assertExitCode(0);

    unlink($this->app->basePath('resources/views/blade-compiler/broken.blade.php'));
    $this->artisan('mapin:build')->assertExitCode(0);

    $store = new SqliteStore(config('mapin.storage'));
    expect((int) $store->pdo()->query('SELECT COUNT(*) FROM build_warnings')->fetchColumn())->toBe(0);
});

it('leaves a warning that names no file alone', function () {
    $store = new SqliteStore(config('mapin.storage'));
    $store->recordBuildWarnings(['Mapin: LLM extraction failed for section:docs/a.md#x: timeout']);

    expect($store->pruneResolvedBuildWarnings([], [], []))->toBe(0)
        ->and(count($store->unexportedBuildWarnings()))->toBe(1);
});
