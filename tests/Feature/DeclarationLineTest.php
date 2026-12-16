<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mapin\Store\SqliteStore;

/*
 * A method or a function node carries the line where it is declared, like a class node: the line
 * of the declaration, or of its first attribute when it has one. Fixtures in tests/Fixtures/lines.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/lines', $this->app->basePath('app/LinesFixture'));
    config(['mapin.paths' => ['app/LinesFixture'], 'mapin.auto_paths' => false]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/LinesFixture'));
    @unlink(config('mapin.storage'));
});

/** @return array<string, ?int> key => line */
function declarationLines(): array
{
    $pdo = (new SqliteStore(config('mapin.storage')))->pdo();
    $rows = $pdo->query("SELECT key, line FROM nodes WHERE key LIKE '%LinesFixture%' AND type IN ('class', 'method', 'function') ORDER BY key")->fetchAll(PDO::FETCH_KEY_PAIR);

    return array_map(static fn ($line): ?int => $line === null ? null : (int) $line, $rows);
}

it('gives every method and function the line it is declared on', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(declarationLines())->toMatchArray([
        'class:LinesFixture\Totals' => 7,
        'method:LinesFixture\Totals::total' => 9,               // a declaration without a body
        'class:LinesFixture\Ledger' => 12,
        'method:LinesFixture\Ledger::total' => 14,
        'method:LinesFixture\Ledger::legacyTotal' => 19,        // its attribute's line, as a class's
        'method:LinesFixture\Ledger::Balance' => 25,            // the declared casing is kept
        'function:linesfixture\ledger' => 7,
        'function:linesfixture\round_cents' => 13,              // declared inside an if
    ]);
});

it('moves the line when an incremental build sees the method move', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $path = $this->app->basePath('app/LinesFixture/Ledger.php');
    File::put($path, str_replace("final class Ledger implements Totals\n{\n", "final class Ledger implements Totals\n{\n    private float \$opening = 0.0;\n\n", File::get($path)));

    Artisan::call('mapin:build');

    expect(declarationLines())->toMatchArray([
        'method:LinesFixture\Ledger::total' => 16,
        'method:LinesFixture\Ledger::legacyTotal' => 21,
    ]);
});

it('keeps the line of a method that another file only calls', function () {
    File::put($this->app->basePath('app/LinesFixture/Report.php'), "<?php\n\nnamespace LinesFixture;\n\nclass Report\n{\n    public function run(Ledger \$ledger): float\n    {\n        return \$ledger->total();\n    }\n}\n");

    Artisan::call('mapin:build', ['--full' => true]);
    // Only the caller changes: the incremental build resolves its call again and must not wipe the line.
    File::append($this->app->basePath('app/LinesFixture/Report.php'), "\n");
    Artisan::call('mapin:build');

    expect(declarationLines()['method:LinesFixture\Ledger::total'])->toBe(14);
});
