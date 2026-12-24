<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\BuildFeatures;
use Mapin\Store\SqliteStore;
use TableWritesFixture\Http\CreditController;
use TableWritesFixture\Http\ListController;

/*
 * Writes through the query builder (SPEC.md sections 4.8 and 4.11): the columns DB::table() writes
 * name, the connection a query and a model use, and the screens that see a table write through
 * the models of that table on the same connection. Invented accounts, members, regions and plans
 * in tests/Fixtures/table-writes.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/table-writes/app', $this->app->basePath('app/TableWritesFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/table-writes/resources/views', $this->app->basePath('resources/views/tw'));
    config(['mapin.paths' => ['app/TableWritesFixture', 'resources/views/tw']]);

    foreach (['grant', 'bulk', 'merge', 'bump', 'central', 'local', 'dynamic', 'regions', 'plans', 'branches', 'memos', 'rename'] as $write) {
        Route::post("/credit/{$write}", [CreditController::class, $write])->name("credit.{$write}");
    }
    foreach (['accounts', 'archive', 'raw', 'centralAccounts', 'members', 'localMembers', 'regions', 'plans', 'branches', 'memos'] as $list) {
        Route::get("/lists/{$list}", [ListController::class, $list])->name("lists.{$list}");
    }

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/TableWritesFixture'));
    File::deleteDirectory($this->app->basePath('resources/views/tw'));
    @unlink(config('mapin.storage'));
});

/** @return array<string,mixed> the one table write of a route */
function tableWriteOf(string $route): array
{
    Artisan::call('mapin:effects', ['route' => $route, '--json' => true]);
    $tables = json_decode(Artisan::output(), true)['result']['tables'];
    expect($tables)->toHaveCount(1);

    return array_intersect_key($tables[0], array_flip(['table', 'op', 'columns', 'columns_unknown', 'connection', 'connection_unknown']));
}

/** @return array<string,mixed> the one seen_in group of a route's journey */
function tableGroupOf(string $route): array
{
    Artisan::call('mapin:journey', ['start' => $route, '--json' => true]);
    $groups = json_decode(Artisan::output(), true)['result']['seen_in'];
    expect($groups)->toHaveCount(1);

    return $groups[0];
}

/** @return string[] the screens a group shows, sorted */
function screensOf(array $group): array
{
    $screens = array_column($group['shown'], 'screen');
    sort($screens);

    return $screens;
}

/** @return array<string, array<string,mixed>> the limits of a group by kind */
function groupLimits(array $group): array
{
    return array_column($group['limits'] ?? [], null, 'kind');
}

it('reads the columns a query-builder write names, and says when they are made at run time', function () {
    expect(tableWriteOf('credit.grant'))->toBe(['table' => 'accounts', 'op' => 'update', 'columns' => ['credit', 'credit_note']])
        ->and(tableWriteOf('credit.bulk'))->toBe(['table' => 'accounts', 'op' => 'insert', 'columns_unknown' => true])
        ->and(tableWriteOf('credit.merge'))->toBe(['table' => 'accounts', 'op' => 'updateOrInsert', 'columns' => ['code', 'balance'], 'columns_unknown' => true])
        ->and(tableWriteOf('credit.bump'))->toBe(['table' => 'accounts', 'op' => 'increment', 'columns' => ['visits']])
        ->and(tableWriteOf('credit.plans'))->toBe(['table' => 'plans', 'op' => 'upsert', 'connection' => 'central', 'columns' => ['code', 'price']]);
});

it('reads the connection of DB::connection(), and keeps one made at run time unknown', function () {
    expect(tableWriteOf('credit.central'))->toBe(['table' => 'members', 'op' => 'update', 'connection' => 'central', 'columns' => ['tier']])
        ->and(tableWriteOf('credit.local'))->toBe(['table' => 'members', 'op' => 'update', 'columns' => ['tier']])
        ->and(tableWriteOf('credit.dynamic'))->toBe(['table' => 'accounts', 'op' => 'delete', 'connection_unknown' => true]);
});

it('keeps the connection a model declares, and marks one that is no literal', function () {
    $store = new SqliteStore(config('mapin.storage'));
    $meta = static fn (string $class): array => json_decode((string) $store->pdo()->query("SELECT meta FROM nodes WHERE key = 'class:TableWritesFixture\\Models\\{$class}'")->fetchColumn(), true);

    expect($meta('Member'))->toMatchArray(['connection' => 'central'])
        ->and($meta('CentralModel'))->toMatchArray(['connection' => 'central'])
        ->and($meta('OnCentral'))->toMatchArray(['connection' => 'central'])
        ->and($meta('Memo'))->toMatchArray(['connection_unknown' => true])
        ->and($meta('Account'))->not->toHaveKey('connection')
        ->and($meta('Region'))->not->toHaveKey('connection');
});

it('sees a query-builder write through every model of the table on its connection, and says when two share it', function () {
    $group = tableGroupOf('credit.grant');

    expect($group)->toMatchArray(['table' => 'accounts', 'models' => ['TableWritesFixture\Models\Account', 'TableWritesFixture\Models\ArchivedAccount']])
        ->and($group)->not->toHaveKey('connection')
        // The raw read on the default connection counts; the one on `central` is another table.
        ->and(screensOf($group))->toBe(['screen:lists.accounts', 'screen:lists.archive', 'screen:lists.raw']);

    Artisan::call('mapin:journey', ['start' => 'credit.grant']);
    expect(Artisan::output())->toContain('accounts update [credit, credit_note]')
        ->toContain('2 models map this table and the screens of each count: TableWritesFixture\Models\Account, TableWritesFixture\Models\ArchivedAccount');
});

it('crosses a write on a named connection only with the models and queries on that connection', function () {
    $central = tableGroupOf('credit.central');
    $local = tableGroupOf('credit.local');

    expect($central)->toMatchArray(['table' => 'members', 'connection' => 'central', 'models' => ['TableWritesFixture\Models\Member']])
        ->and(screensOf($central))->toBe(['screen:lists.members'])
        ->and($local)->not->toHaveKey('models')
        ->and(screensOf($local))->toBe(['screen:lists.localMembers'])
        ->and(groupLimits($local)['models_on_another_connection'])->toMatchArray(['table' => 'members', 'connection' => null, 'models' => ['TableWritesFixture\Models\Member' => 'central']]);
});

it('reads the connection a model gets from its parent or a trait', function () {
    expect(tableGroupOf('credit.regions'))->toMatchArray(['models' => ['TableWritesFixture\Models\Region']])
        ->and(screensOf(tableGroupOf('credit.regions')))->toBe(['screen:lists.regions'])
        ->and(tableGroupOf('credit.plans'))->toMatchArray(['models' => ['TableWritesFixture\Models\Plan']])
        ->and(screensOf(tableGroupOf('credit.plans')))->toBe(['screen:lists.plans']);
});

it('does not cross a model whose connection it cannot read, and says why', function () {
    $branches = tableGroupOf('credit.branches');
    $memos = tableGroupOf('credit.memos');

    expect($branches)->not->toHaveKey('models')
        ->and(groupLimits($branches)['connection_unknown'])->toMatchArray(['model' => 'TableWritesFixture\Models\Branch', 'why' => 'method', 'class' => 'TableWritesFixture\Models\Branch'])
        ->and(screensOf($branches))->toBe([])
        ->and(groupLimits($memos)['connection_unknown'])->toMatchArray(['model' => 'TableWritesFixture\Models\Memo', 'why' => 'value']);

    Artisan::call('mapin:journey', ['start' => 'credit.branches']);
    expect(Artisan::output())->toContain('TableWritesFixture\Models\Branch is not crossed with the queries on branches: TableWritesFixture\Models\Branch decides its connection in getConnectionName()');
    Artisan::call('mapin:journey', ['start' => 'credit.local']);
    expect(Artisan::output())->toContain('on another connection, not counted: TableWritesFixture\Models\Member (central)');
});

it('counts no screen for a write on a connection made at run time', function () {
    $group = tableGroupOf('credit.dynamic');

    expect(screensOf($group))->toBe([])
        ->and(groupLimits($group)['write_connection_unknown'])->toMatchArray(['table' => 'accounts']);
});

it('sees a model write through the queries on its table on its own connection only', function () {
    expect(screensOf(tableGroupOf('credit.rename')))->toContain('screen:lists.raw')
        ->not->toContain('screen:lists.centralAccounts');
});

it('says in words that a graph built before this version needs a full build, in the answer and in doctor', function () {
    $store = new SqliteStore(config('mapin.storage'));
    Artisan::call('mapin:effects', ['route' => 'credit.grant', '--json' => true]);
    expect(json_decode(Artisan::output(), true)['graph'])->not->toHaveKey('full_build');

    // An older Mapin wrote no list; an incremental build does not write it either.
    $store->pdo()->exec("DELETE FROM meta WHERE key = '".BuildFeatures::META_KEY."'");
    Artisan::call('mapin:build');
    Artisan::call('mapin:effects', ['route' => 'credit.grant', '--json' => true]);
    $graph = json_decode(Artisan::output(), true)['graph'];
    expect($graph['full_build']['missing'])->toBe(['table_writes', 'pivots'])
        ->and($graph['full_build']['advice'])->toContain('Run mapin:build --full')
        ->and($graph['full_build']['advice'])->toContain('the columns of a DB::table() write')
        ->and($graph['full_build']['advice'])->toContain('the pivot table of a many-to-many');

    Artisan::call('mapin:journey', ['start' => 'credit.grant']);
    expect(Artisan::output())->toContain('Note: This graph was built before Mapin kept');
    // Until then a table is not crossed with its models: the journey answers as it did.
    $old = tableGroupOf('credit.grant');
    expect($old)->not->toHaveKey('models')
        ->and(screensOf($old))->toBe(['screen:lists.raw']);
    Artisan::call('mapin:doctor');
    expect(Artisan::output())->toContain('full_build_features: This graph was built before Mapin kept');

    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:doctor');
    expect(Artisan::output())->not->toContain('full_build_features')
        ->and(screensOf(tableGroupOf('credit.grant')))->toHaveCount(3);
});
