<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Mapin\Query\GitStatus;
use Mapin\Store\SqliteStore;
use Mapin\Support\PackageVersion;

/**
 * What mapin:doctor and the MCP serverInfo say must be something Mapin actually knows (SPEC.md
 * section 1.27): "current" only when it compared two commits, a ratio that means something for the
 * app's own code, and the version that is installed.
 */
function mapinDoctor(): array
{
    Artisan::call('mapin:doctor', ['--json' => true]);

    return json_decode(Artisan::output(), true);
}

beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
    File::deleteDirectory(base_path('.git'));
});

it('says unknown, not current, when it cannot read a HEAD commit to compare against', function () {
    // base_path() has no .git here, the same situation as git refusing a bind-mounted checkout.
    Artisan::call('mapin:build', ['--full' => true]);
    $check = mapinDoctor()['checks']['graph_staleness'];

    expect($check['status'])->toBe('unknown')
        ->and($check['ok'])->toBeTrue('unknown must not fail the exit code')
        ->and($check['detail'])->toContain('cannot compare')
        ->and($check['detail'])->not->toBe('current');
});

it('still says current after a fresh build in a real git repository, with status pass', function () {
    shell_exec('cd '.escapeshellarg(base_path()).' && git init -q && git config user.email test@example.com && git config user.name Test && git commit -q --allow-empty -m init');
    Artisan::call('mapin:build', ['--full' => true]);
    $check = mapinDoctor()['checks']['graph_staleness'];

    expect($check['status'])->toBe('pass')->and($check['detail'])->toBe('current');
});

it('reads HEAD from a linked git worktree, where .git is a file and not a directory', function () {
    $main = sys_get_temp_dir().'/mapin-wt-main-'.bin2hex(random_bytes(4));
    $linked = sys_get_temp_dir().'/mapin-wt-linked-'.bin2hex(random_bytes(4));
    mkdir($main);

    try {
        shell_exec('cd '.escapeshellarg($main).' && git init -q && git config user.email test@example.com && git config user.name Test && git commit -q --allow-empty -m init && git worktree add -q '.escapeshellarg($linked).' -b linked');

        expect(is_file($linked.'/.git'))->toBeTrue('this is what makes a worktree different')
            ->and((new GitStatus)->headCommit($linked))->toMatch('/^[0-9a-f]{40}$/');
    } finally {
        File::deleteDirectory($main);
        File::deleteDirectory($linked);
    }
});

it('computes the unresolved ratio over the project\'s own files and reports the whole-graph one beside it', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $ratio = mapinDoctor()['checks']['unresolved_ratio'];

    expect($ratio['status'])->toBe('pass')
        ->and($ratio)->toHaveKeys(['detail', 'all_files'])
        ->and($ratio['detail'])->toBeFloat()->and($ratio['all_files'])->toBeFloat();
});

it('counts edges and unresolved references from project files only', function () {
    $store = new SqliteStore(sys_get_temp_dir().'/mapin-project-counts-'.bin2hex(random_bytes(6)).'.sqlite');
    $pdo = $store->pdo();
    $pdo->exec("INSERT INTO files (id, path, lang, is_project, hash, extracted_at) VALUES (1, 'app/A.php', 'php', 1, 'h', 'now'), (2, 'vendor/x/B.php', 'php', 0, 'h', 'now')");
    $pdo->exec("INSERT INTO nodes (id, type, name, key, file_id) VALUES (1, 'class', 'A', 'class:A', 1), (2, 'class', 'B', 'class:B', 2)");
    $pdo->exec("INSERT INTO edges (type, from_id, to_id, file_id, line) VALUES ('calls', 1, 2, 1, 1), ('calls', 2, 1, 2, 1), ('calls', 2, 1, 2, 2), ('uses_middleware', 1, 2, NULL, NULL)");
    $pdo->exec("INSERT INTO unresolved (file_id, line, kind) VALUES (1, 1, 'call'), (2, 1, 'call'), (2, 2, 'call')");

    expect($store->projectCounts())->toBe(['edges' => 2, 'unresolved' => 1])
        ->and($store->counts())->toMatchArray(['edges' => 4, 'unresolved' => 3]);
});

it('shows a release tag without its leading v and leaves anything else as it is', function (?string $installed, ?string $shown) {
    expect(PackageVersion::normalize($installed))->toBe($shown);
})->with([
    ['v0.2.5', '0.2.5'],
    ['0.2.5', '0.2.5'],
    ['dev-main', 'dev-main'],
    ['1.0.0+no-version-set', '1.0.0+no-version-set'],
    ['', null],
    [null, null],
]);
