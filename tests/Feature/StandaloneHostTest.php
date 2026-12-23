<?php

declare(strict_types=1);

use Fixture\Http\Controllers\BookController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/**
 * The standalone host (SPEC.md section 9.1, host/bin/mapin) runs Mapin on a project without
 * booting it. tests/Fixtures/host-project is an invented project whose bootstrap/, config/,
 * vendor/, .env and app/Console/Commands each throw or point somewhere that does not exist if the
 * host reads them, so a build that finishes is the proof that it did not.
 */
function standaloneHostBinary(): string
{
    return dirname(__DIR__, 2).'/host/bin/mapin';
}

function standaloneHostReady(): bool
{
    return is_file(dirname(__DIR__, 2).'/host/vendor/autoload.php');
}

function standaloneHostProject(): string
{
    $project = sys_get_temp_dir().'/mapin-host-project-'.bin2hex(random_bytes(6));
    File::copyDirectory(dirname(__DIR__).'/Fixtures/host-project', $project);

    return $project;
}

/**
 * @param  list<string>  $args
 * @return array{0:int,1:string,2:string}
 */
function standaloneHostRun(array $args, ?string $cwd = null, string $stdin = ''): array
{
    $process = proc_open(
        [PHP_BINARY, standaloneHostBinary(), ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        // Only what the host needs from the environment: nothing the test runner itself was given
        // (MAPIN_STORAGE, APP_ENV, DB_*) may decide where the graph goes or how the host boots.
        ['PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir()],
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $out, (string) $err];
}

it('builds a project without reading its providers, config, packages, commands or .env', function () {
    $project = standaloneHostProject();

    try {
        [$code, $out, $err] = standaloneHostRun(['--project='.$project, 'build', '--full', '--json']);

        expect($code)->toBe(0, $err)
            ->and($err)->not->toContain('The standalone host');
        $report = json_decode($out, true);
        $store = new SqliteStore($project.'/.mapin/graph.sqlite');
        $paths = $store->pdo()->query('SELECT path FROM files ORDER BY path')->fetchAll(PDO::FETCH_COLUMN);

        // The trap files are PHP the host only parses: listed in the graph is fine, run is not.
        expect($paths)->toContain('src/index.js', 'src/routes.js', 'docs/README.md', 'bootstrap/providers.php')
            ->and($paths)->not->toContain('dist/bundle.js')
            ->and($paths)->not->toContain('.tool-state/copy/src/index.js')
            ->and($report['files_seen'])->toBe(count($paths));
    } finally {
        File::deleteDirectory($project);
    }
})->skip(fn () => ! standaloneHostReady(), 'host dependencies not installed (composer install -d host)');

it('answers queries from the graph it built, wherever --graph puts it, and takes the project from the current folder', function () {
    $project = standaloneHostProject();
    $graph = sys_get_temp_dir().'/mapin-host-graph-'.bin2hex(random_bytes(6)).'/graph.sqlite';

    try {
        [$code, , $err] = standaloneHostRun(['--graph='.$graph, 'build'], $project);
        expect($code)->toBe(0, $err)
            ->and(is_file($graph))->toBeTrue()
            ->and(is_dir($project.'/.mapin'))->toBeFalse();

        [$code, $out, $err] = standaloneHostRun(['--graph='.$graph, 'mapin:find', 'src/routes.js', '--json'], $project);
        expect($code)->toBe(0, $err);
        $found = json_decode($out, true);
        expect($found['found'])->toBeTrue()
            ->and($found['result'][0]['file_path'])->toBe('src/routes.js');
    } finally {
        File::deleteDirectory($project);
        File::deleteDirectory(dirname($graph));
    }
})->skip(fn () => ! standaloneHostReady(), 'host dependencies not installed (composer install -d host)');

it('reads the paths and excludes in mapin.json, and warns about a key it does not know', function () {
    $project = standaloneHostProject();
    file_put_contents($project.'/mapin.json', json_encode(['paths' => ['src'], 'exclude' => ['src/routes.js'], 'later_key' => true]));

    try {
        [$code, , $err] = standaloneHostRun(['--project='.$project, 'build', '--full']);

        expect($code)->toBe(0, $err)
            ->and($err)->toContain('"later_key" is not read by this version');
        $paths = (new SqliteStore($project.'/.mapin/graph.sqlite'))->pdo()
            ->query('SELECT path FROM files ORDER BY path')->fetchAll(PDO::FETCH_COLUMN);
        expect($paths)->toBe(['src/index.js']);
    } finally {
        File::deleteDirectory($project);
    }
})->skip(fn () => ! standaloneHostReady(), 'host dependencies not installed (composer install -d host)');

it('tells an MCP client it is reading a project from its files, not a booted Laravel app', function () {
    $project = standaloneHostProject();
    $initialize = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1'],
    ]]);

    try {
        standaloneHostRun(['--project='.$project, 'build']);
        [$code, $out, $err] = standaloneHostRun(['--project='.$project, 'mcp'], null, $initialize."\n");

        expect($code)->toBe(0, $err);
        $instructions = (string) preg_replace('/\s+/', ' ', json_decode(strtok($out, "\n"), true)['result']['instructions']);
        expect($instructions)->toContain('read from its files without running it')
            ->and($instructions)->not->toContain('Laravel application');
    } finally {
        File::deleteDirectory($project);
    }
})->skip(fn () => ! standaloneHostReady(), 'host dependencies not installed (composer install -d host)');

it('stops before building when mapin.json cannot be used, and says what to fix', function () {
    $project = standaloneHostProject();
    file_put_contents($project.'/mapin.json', '{"paths": "src"}');

    try {
        [$code, , $err] = standaloneHostRun(['--project='.$project, 'build']);

        expect($code)->toBe(2)
            ->and($err)->toContain('"paths"')
            ->and($err)->toContain('must be a list of strings')
            ->and(is_dir($project.'/.mapin'))->toBeFalse();
    } finally {
        File::deleteDirectory($project);
    }
})->skip(fn () => ! standaloneHostReady(), 'host dependencies not installed (composer install -d host)');

it('says so instead of guessing when the project folder does not exist', function () {
    [$code, , $err] = standaloneHostRun(['--project=/nonexistent/mapin-host-project', 'build']);

    expect($code)->toBe(2)
        ->and($err)->toContain('does not exist')
        ->and($err)->toContain('--project=');
})->skip(fn () => ! standaloneHostReady(), 'host dependencies not installed (composer install -d host)');

describe('mapin.boot set to false', function () {
    beforeEach(function () {
        mapinCopyPhase2Fixtures($this->app);
        Route::get('/books', [BookController::class, 'index'])->name('books.index');
    });

    afterEach(function () {
        mapinCleanupPhase2Fixtures($this->app);
    });

    it('builds as if --no-boot had been given: the routes of the app running Mapin are not the project\'s', function () {
        config(['mapin.boot' => false]);
        Artisan::call('mapin:build', ['--full' => true]);
        $store = new SqliteStore(config('mapin.storage'));

        expect((int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE type = 'route'")->fetchColumn())->toBe(0);

        config(['mapin.boot' => true]);
        Artisan::call('mapin:build', ['--full' => true]);
        $store = new SqliteStore(config('mapin.storage'));

        expect((int) $store->pdo()->query("SELECT COUNT(*) FROM nodes WHERE type = 'route'")->fetchColumn())->toBeGreaterThan(0);
    });

    it('does not fail mapin:doctor for a router it was told not to read', function () {
        config(['mapin.boot' => false]);
        Artisan::call('mapin:build', ['--full' => true]);
        Artisan::call('mapin:doctor', ['--json' => true]);
        $check = json_decode(Artisan::output(), true)['checks']['router_resolves'];

        expect($check['ok'])->toBeTrue()
            ->and($check['detail'])->toContain('standalone host');
    });
});
