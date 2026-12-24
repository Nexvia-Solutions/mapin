<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;
use TableWritesFixture\Http\PivotController;
use TableWritesFixture\Http\PivotListController;

/*
 * Writes on the rows that join two models (SPEC.md sections 4.8 and 4.11): the pivot table of a
 * many-to-many, the columns a pivot write names, and the screens that see those rows, in a group of
 * their own next to the owner's. Invented stores, tags, clubs and perks in tests/Fixtures/table-writes.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/table-writes/app', $this->app->basePath('app/TableWritesFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/table-writes/resources/views', $this->app->basePath('resources/views/tw'));
    config(['mapin.paths' => ['app/TableWritesFixture', 'resources/views/tw']]);

    foreach (['tag', 'retag', 'retagAll', 'reweigh', 'link', 'unlabel', 'unstick', 'group'] as $write) {
        Route::post("/stores/{store}/{$write}", [PivotController::class, $write])->name("stores.{$write}");
    }
    Route::post('/clubs/{club}/perk', [PivotController::class, 'perk'])->name('clubs.perk');
    foreach (['tagged', 'tagCloud', 'rawTags', 'storeTags', 'stores', 'clubs', 'labelled'] as $list) {
        Route::get("/pivot-lists/{$list}", [PivotListController::class, $list])->name("pivot-lists.{$list}");
    }

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/TableWritesFixture'));
    File::deleteDirectory($this->app->basePath('resources/views/tw'));
    @unlink(config('mapin.storage'));
});

/** @return array<string,mixed> the one write of a route, with what it says of its pivot */
function pivotWriteOf(string $route): array
{
    Artisan::call('mapin:effects', ['route' => $route, '--json' => true]);
    $writes = json_decode(Artisan::output(), true)['result']['writes'];
    expect($writes)->toHaveCount(1);

    return array_intersect_key($writes[0], array_flip(['model', 'op', 'relation', 'pivot', 'related', 'pivot_table', 'pivot_model', 'pivot_table_unknown', 'pivot_qualified', 'pivot_columns', 'pivot_columns_unknown', 'columns']));
}

/** @return array<string,mixed> the pivot group of a route's journey, after the owner's */
function pivotGroupOf(string $route): array
{
    Artisan::call('mapin:journey', ['start' => $route, '--json' => true]);
    $groups = json_decode(Artisan::output(), true)['result']['seen_in'];
    expect($groups)->toHaveCount(2)
        ->and($groups[0])->toHaveKey('model')
        ->and($groups[1])->toHaveKey('pivot');

    return $groups[1];
}

/** @return array<string, string> screen => the last step of its path */
function pivotScreens(array $group): array
{
    $out = [];
    foreach ($group['shown'] as $screen) {
        $out[$screen['screen']] = end($screen['path']);
    }
    ksort($out);

    return $out;
}

it('keeps the pivot of a many-to-many: declared, by convention, through a pivot model, or unknown', function () {
    $store = new SqliteStore(config('mapin.storage'));
    $meta = static fn (string $method): array => json_decode((string) $store->pdo()->query("SELECT meta FROM nodes WHERE key = 'method:TableWritesFixture\\Models\\{$method}'")->fetchColumn(), true);

    expect($meta('Store::tags')['pivot'])->toBe(['table' => 'store_tag', 'convention' => true])
        ->and($meta('Tag::stores')['pivot'])->toBe(['table' => 'store_tag', 'convention' => true])
        ->and($meta('Club::perks')['pivot'])->toBe(['table' => 'club_perk'])
        ->and($meta('Store::stickers')['pivot'])->toBe(['table' => 'store_sticker', 'qualified' => true])
        ->and($meta('Store::groups')['pivot'])->toBe(['model' => 'TableWritesFixture\Models\StoreGroup'])
        // A relation built into a variable and returned is still the relation.
        ->and($meta('Store::labels'))->toMatchArray(['return' => 'relation<many,belongsToMany,TableWritesFixture\Models\Label>', 'pivot' => ['unknown' => true]]);
});

it('says the pivot table, the other model and the columns of a pivot write', function () {
    $tags = ['model' => 'TableWritesFixture\Models\Store', 'relation' => 'TableWritesFixture\Models\Store::tags', 'pivot' => true, 'related' => 'TableWritesFixture\Models\Tag', 'pivot_table' => 'store_tag'];

    expect(pivotWriteOf('stores.tag'))->toMatchArray([...$tags, 'op' => 'attach', 'pivot_columns' => ['tagged_by', 'weight']])
        ->and(pivotWriteOf('stores.retag'))->toMatchArray([...$tags, 'op' => 'sync', 'pivot_columns' => ['weight', 'note']])
        ->and(pivotWriteOf('stores.retagAll'))->toMatchArray([...$tags, 'op' => 'sync', 'pivot_columns_unknown' => true])
        ->and(pivotWriteOf('stores.reweigh'))->toMatchArray([...$tags, 'op' => 'updateExistingPivot', 'pivot_columns' => ['weight']])
        ->and(pivotWriteOf('stores.link'))->toMatchArray(['model' => 'TableWritesFixture\Models\Store', 'op' => 'attach', 'relation' => 'TableWritesFixture\Models\Store::members', 'pivot' => true, 'related' => 'TableWritesFixture\Models\Member', 'pivot_table' => 'store_member'])
        ->and(pivotWriteOf('stores.link'))->not->toHaveKeys(['pivot_columns', 'pivot_columns_unknown', 'columns'])
        ->and(pivotWriteOf('stores.unlabel'))->toMatchArray(['op' => 'detach', 'pivot_table_unknown' => true])
        ->and(pivotWriteOf('stores.unstick'))->toMatchArray(['op' => 'detach', 'pivot_table' => 'store_sticker', 'pivot_qualified' => true])
        ->and(pivotWriteOf('stores.group'))->toMatchArray(['pivot_table' => 'store_groups', 'pivot_model' => 'TableWritesFixture\Models\StoreGroup', 'pivot_columns' => ['role']])
        ->and(pivotWriteOf('clubs.perk'))->toMatchArray(['pivot_table' => 'club_perk', 'pivot_columns_unknown' => true]);
});

it('sees a pivot write in a group of its own: the screens that load the relation from either model, the calls to it and the queries on the table', function () {
    $group = pivotGroupOf('stores.tag');

    expect($group)->toMatchArray(['table' => 'store_tag', 'pivot' => ['relation' => 'TableWritesFixture\Models\Store::tags', 'owner' => 'TableWritesFixture\Models\Store', 'related' => 'TableWritesFixture\Models\Tag'], 'columns' => ['tagged_by', 'weight']])
        ->and($group)->not->toHaveKey('connection')
        // The list of stores reads them and does not name the relation: it does not see the pivot.
        // The tags of one store reach the relation through a method of the model.
        ->and(pivotScreens($group))->toBe([
            'screen:pivot-lists.rawTags' => 'table store_tag',
            'screen:pivot-lists.storeTags' => 'Store::tags()',
            'screen:pivot-lists.tagCloud' => 'relation Tag::stores',
            'screen:pivot-lists.tagged' => 'relation Store::tags',
        ])
        ->and(collect($group['shown'])->firstWhere('screen', 'screen:pivot-lists.tagged')['why'])->toContain('shows weight');

    Artisan::call('mapin:journey', ['start' => 'stores.tag']);
    expect(Artisan::output())->toContain('Store attach (pivot store_tag [tagged_by, weight])')
        ->toContain('pivot store_tag of TableWritesFixture\Models\Store::tags');
});

it('puts the pivot on the connection of its models, and says when they are on different ones', function () {
    $perk = pivotGroupOf('clubs.perk');
    $link = pivotGroupOf('stores.link');

    expect($perk)->toMatchArray(['table' => 'club_perk', 'connection' => 'central'])
        ->and(pivotScreens($perk))->toBe(['screen:pivot-lists.clubs' => 'relation Club::perks'])
        ->and($link['limits'])->toContain(['kind' => 'pivot_models_on_other_connections', 'table' => 'store_member', 'models' => ['TableWritesFixture\Models\Store' => null, 'TableWritesFixture\Models\Member' => 'central']])
        ->and($link['shown'])->toBe([]);
});

it('keeps the relation of a pivot whose table is made at run time or in another database, and reads a pivot model as its table', function () {
    $unlabel = pivotGroupOf('stores.unlabel');
    $unstick = pivotGroupOf('stores.unstick');
    $group = pivotGroupOf('stores.group');

    expect($unlabel)->not->toHaveKey('table')
        ->and($unlabel['limits'])->toContain(['kind' => 'pivot_table_unknown', 'relation' => 'TableWritesFixture\Models\Store::labels'])
        ->and(pivotScreens($unlabel))->toBe(['screen:pivot-lists.labelled' => 'relation Store::labels'])
        ->and($unstick)->toMatchArray(['table' => 'store_sticker'])
        ->and($unstick['limits'])->toContain(['kind' => 'pivot_table_in_another_database', 'table' => 'store_sticker', 'relation' => 'TableWritesFixture\Models\Store::stickers'])
        ->and($group)->toMatchArray(['table' => 'store_groups', 'models' => ['TableWritesFixture\Models\StoreGroup']]);
});
