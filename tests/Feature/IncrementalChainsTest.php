<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mapin\Store\SqliteStore;

/**
 * An incremental build reads a chain an untyped method returns (`return_via`) and a parameter taken
 * by reference (`by_ref`) from the method nodes it stored, and re-resolves the file that leans on
 * them when the file they come from changes (tests/Fixtures/incremental-chains: the foreach and the
 * call by reference are in SweepController, each change is in another file).
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/incremental-chains/app', $this->app->basePath('app/ChainsFixture'));
    config(['mapin.paths' => ['app/ChainsFixture']]);
    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/ChainsFixture'));
});

/** @return array{edges: string[], unresolved: string[]} the whole graph by keys, or one file's part of it */
function chainsGraph(?string $file = null): array
{
    // A fresh store each time: a full build replaces the file, and an open connection keeps the old one.
    $pdo = (new SqliteStore(config('mapin.storage')))->pdo();
    $where = $file === null ? '' : " WHERE fl.path LIKE '%{$file}'";
    $edges = $pdo->query("SELECT e.type||' '||a.key||' > '||b.key||' @'||COALESCE(fl.path, '')||':'||COALESCE(e.line, '')||' '||e.confidence||' '||COALESCE(e.resolution, '')||' '||COALESCE(e.meta, '')
        FROM edges e JOIN nodes a ON a.id = e.from_id JOIN nodes b ON b.id = e.to_id LEFT JOIN files fl ON fl.id = e.file_id{$where}")->fetchAll(PDO::FETCH_COLUMN);
    $unresolved = $pdo->query("SELECT u.kind||' '||fl.path||':'||u.line||' '||COALESCE(u.member, '')||' '||COALESCE(u.expression, '')
        FROM unresolved u JOIN files fl ON fl.id = u.file_id{$where}")->fetchAll(PDO::FETCH_COLUMN);
    sort($edges);
    sort($unresolved);

    return ['edges' => $edges, 'unresolved' => $unresolved];
}

/** What the `update` on the line that has $text in SweepController reaches: a model, or null if unresolved. */
function chainsUpdate(string $text): ?string
{
    $file = base_path('app/ChainsFixture/Http/SweepController.php');
    $line = 1 + (int) array_key_first(array_filter(file($file), static fn (string $l): bool => str_contains($l, $text)));
    $stmt = (new SqliteStore(config('mapin.storage')))->pdo()->prepare("SELECT b.key FROM edges e JOIN nodes b ON b.id = e.to_id JOIN files fl ON fl.id = e.file_id
        WHERE fl.path LIKE '%SweepController.php' AND e.type = 'calls' AND e.line = ? AND e.meta LIKE '%\"member\":\"update\"%'");
    $stmt->execute([$line]);
    $key = $stmt->fetchColumn();

    return is_string($key) ? str_replace('class:ChainsFixture\\Models\\', '', $key) : null;
}

it('builds incrementally the same graph as --full when a chain, a relation or a by-reference parameter changes in another file', function () {
    // Each step: the file it changes, the text it replaces, and what the two updates of the foreach
    // file reach after it (the item of the loop, the variable passed by reference).
    $steps = [
        'the chain the untyped method returns' => ['Models/Account.php', '$this->entries()->whereNull', '$this->notices()->whereNull', ['Notice', 'Entry']],
        'the model of the relation that chain uses, declared in a trait' => ['Models/Concerns/HasEntries.php', 'hasMany(Notice::class)', 'hasMany(Entry::class)', ['Entry', 'Entry']],
        'a parameter that stops being taken by reference' => ['Services/Picker.php', '?Entry &$found', '?Entry $found', ['Entry', null]],
        'and is taken by reference again' => ['Services/Picker.php', '?Entry $found', '?Entry &$found', ['Entry', 'Entry']],
    ];
    expect([chainsUpdate("'open'"), chainsUpdate("'picked'")])->toBe(['Entry', 'Entry']);
    $sweep = chainsGraph('SweepController.php');
    foreach ($steps as $what => [$file, $from, $to, $reached]) {
        $path = base_path('app/ChainsFixture/'.$file);
        $code = (string) file_get_contents($path);
        expect(substr_count($code, $from))->toBe(1, $what);
        file_put_contents($path, str_replace($from, $to, $code));

        Artisan::call('mapin:build');
        expect([chainsUpdate("'open'"), chainsUpdate("'picked'")])->toBe($reached, $what);
        $incremental = chainsGraph();
        $incrementalSweep = chainsGraph('SweepController.php');
        Artisan::call('mapin:build', ['--full' => true]);

        // The same edges and unresolved rows as a full build, and the change did reach the file
        // that leans on it.
        expect($incremental)->toBe(chainsGraph(), $what)
            ->and($incrementalSweep)->not->toBe($sweep, $what);
        $sweep = $incrementalSweep;
    }
});
