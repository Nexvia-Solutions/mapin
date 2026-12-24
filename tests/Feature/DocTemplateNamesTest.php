<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mapin\Store\SqliteStore;

/**
 * A name a docblock declares with `@template` stands for a type given elsewhere, not for a class:
 * a docblock type made only of templates gives no type, so a call on it stays unresolved instead of
 * reaching a class that does not exist, or a class of the same name (tests/Fixtures/doc-templates).
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/doc-templates/app', $this->app->basePath('app/DocTemplates'));
    config(['mapin.paths' => ['app/DocTemplates']]);
    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/DocTemplates'));
});

/** What the `ping()` on the line marked `// $mark` reaches, or `unresolved`. */
function templatePing(string $file, string $mark): string
{
    $path = base_path('app/DocTemplates/'.$file);
    $line = 1 + (int) array_key_first(array_filter(file($path), static fn (string $l): bool => str_ends_with(rtrim($l), '// '.$mark)));
    $pdo = (new SqliteStore(config('mapin.storage')))->pdo();
    $edge = $pdo->prepare("SELECT n.key FROM edges e JOIN nodes n ON n.id = e.to_id JOIN files f ON f.id = e.file_id WHERE f.path LIKE ? AND e.line = ? AND e.type = 'calls' AND e.meta LIKE '%\"member\":\"ping\"%'");
    $edge->execute(['%'.$file, $line]);
    $key = $edge->fetchColumn();
    if (is_string($key)) {
        return $key;
    }
    $unresolved = $pdo->prepare("SELECT COUNT(*) FROM unresolved u JOIN files f ON f.id = u.file_id WHERE f.path LIKE ? AND u.line = ? AND u.member = 'ping'");
    $unresolved->execute(['%'.$file, $line]);

    return (int) $unresolved->fetchColumn() > 0 ? 'unresolved' : 'nothing';
}

it('reads no class in a template name of the class, of a method, or of an inline var', function () {
    $file = 'Http/BoxController.php';

    // The class's TValue holds in its methods and properties, even though the box imports a class
    // TValue; pick()'s TPick and reduce()'s TCarry hold in those methods only.
    expect(templatePing($file, 'first'))->toBe('unresolved')
        ->and(templatePing($file, 'current'))->toBe('unresolved')
        ->and(templatePing($file, 'pick'))->toBe('unresolved')
        ->and(templatePing($file, 'reduce'))->toBe('unresolved')
        ->and(templatePing('Boxes/Box.php', 'inline var'))->toBe('unresolved');

    // Outside pick(), TPick is the class the box imports. A `??` whose left side is only a
    // template takes its right side, instead of the class TValue the box imports.
    expect(templatePing($file, 'made'))->toBe('method:DocTemplates\Things\TPick::ping')
        ->and(templatePing($file, 'coalesce'))->toBe('method:DocTemplates\Things\TPick::ping');

    // No node for a class that does not exist.
    $keys = (new SqliteStore(config('mapin.storage')))->pdo()->query("SELECT key FROM nodes WHERE key LIKE '%TKey%' OR key LIKE '%TCarry%' OR key LIKE '%Boxes\\TValue%' OR key LIKE '%Boxes\\TPick%'")->fetchAll(PDO::FETCH_COLUMN);
    expect($keys)->toBe([]);
});
