<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use JourneyFixture\Http\BinController;
use JourneyFixture\Http\ProbeController;
use JourneyFixture\Http\ReportController;
use JourneyFixture\Http\ShelfController;
use JourneyFixture\Http\StampController;

/*
 * Journeys (SPEC.md section 4.11): what a click writes, what that wakes, where the user lands, and
 * where what was saved is seen. Invented warehouse in tests/Fixtures/journeys: checking a bin saves
 * it, may record two moves through one shared logbook, and a move wakes a hook, an observer and a
 * queued job.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/journeys/app', $this->app->basePath('app/JourneyFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/journeys/resources/views', $this->app->basePath('resources/views/jr'));
    config(['mapin.paths' => ['app/JourneyFixture', 'resources/views/jr']]);

    Route::get('/bins', [BinController::class, 'index'])->name('bins.index');
    Route::get('/bins/summary', [BinController::class, 'summary'])->name('bins.summary');
    Route::get('/bins/{id}', [BinController::class, 'show'])->name('bins.show');
    Route::get('/bins/{id}/check', [BinController::class, 'checkForm'])->name('bins.check-form');
    Route::post('/bins/{id}/check', [BinController::class, 'check'])->name('bins.check');
    Route::get('/dashboard', [BinController::class, 'dashboard'])->name('dashboard');
    Route::get('/reports/daily', [ReportController::class, 'daily'])->name('reports.daily');
    Route::get('/reports/archive', [ReportController::class, 'archive'])->name('reports.archive');
    Route::get('/shelves', [ShelfController::class, 'index'])->name('shelves.index');
    Route::post('/probe/three/{id}', [ProbeController::class, 'three'])->name('probe.three');
    Route::post('/probe/chained/{id}', [ProbeController::class, 'chained'])->name('probe.chained');
    Route::post('/probe/twice/{id}', [ProbeController::class, 'twice'])->name('probe.twice');
    Route::match(['GET', 'POST'], '/bins/{id}/redo', [ProbeController::class, 'redo'])->name('bins.redo');
    Route::post('/probe/relabel/{id}', [ProbeController::class, 'relabel'])->name('probe.relabel');
    Route::post('/probe/split/{id}', [ProbeController::class, 'split'])->name('probe.split');
    Route::get('/reports/moves', [ReportController::class, 'moves'])->name('reports.moves');
    Route::get('/reports/counts', [ReportController::class, 'counts'])->name('reports.counts');
    Route::get('/reports/labels', [ReportController::class, 'labels'])->name('reports.labels');
    Route::get('/reports/stock', [ReportController::class, 'stock'])->name('reports.stock');
    Route::post('/probe/stamp/{id}', [ProbeController::class, 'stamp'])->name('probe.stamp');
    Route::get('/stamps', [StampController::class, 'index'])->name('stamps.index');
    Route::get('/stamps/dates', [StampController::class, 'dates'])->name('stamps.dates');
    Route::get('/stamps/count', [StampController::class, 'count'])->name('stamps.count');

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/JourneyFixture'));
    File::deleteDirectory($this->app->basePath('resources/views/jr'));
    @unlink(config('mapin.storage'));
});

/** @return array<string,mixed> */
function journeyOf(string $start, array $options = []): array
{
    Artisan::call('mapin:journey', ['start' => $start, '--json' => true, ...$options]);

    return json_decode(Artisan::output(), true);
}

/** @return array<string,mixed> the seen_in group of a model, by its short name */
function seenGroup(array $journey, string $model): array
{
    foreach ($journey['seen_in'] as $group) {
        if (($group['model'] ?? '') === 'JourneyFixture\\Models\\'.$model) {
            return $group;
        }
    }

    return [];
}

it('starts at the route and names the button that sends it', function () {
    $journey = journeyOf('bins.check')['result'];

    expect($journey['start'])->toMatchArray(['kind' => 'route', 'key' => 'route:POST /bins/{id}/check', 'label' => 'bins.check', 'screen' => 'screen:bins.check-form'])
        ->and($journey['start']['from'])->toBe([['action' => 'action:bins.check-form#check-bin', 'label' => 'Check bin', 'screen' => 'screen:bins.check-form', 'via' => 'form']])
        ->and($journey['followed'])->toBe('route:POST /bins/{id}/check');
});

it('lists every way out of the handler, the JSON answer and the redirect both', function () {
    $outcomes = journeyOf('bins.check')['result']['outcomes'];
    $short = array_map(static fn (array $o): array => [
        $o['redirect']['name'] ?? (isset($o['redirect']['back']) ? 'back' : null),
        $o['messages'][0]['kind'] ?? null,
        $o['messages'][0]['text'] ?? null,
        array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $o['when']),
    ], $outcomes);

    expect($short)->toBe([
        ['bins.show', 'warning', 'This bin is checked already: open the bin again to weigh it.', ["if \$bin->status === 'checked'"]],
        ['back', 'error', 'Could not check the bin, try again: …', ["else \$bin->status === 'checked'", 'catch Exception']],
        [null, 'message', 'Bin checked.', ["else \$bin->status === 'checked'", 'if $request->expectsJson()']],
        ['bins.show', 'success', 'Bin checked.', ["else \$bin->status === 'checked'", 'else $request->expectsJson()']],
    ])->and($outcomes[0]['redirect'])->toBe(['route' => 'route:GET /bins/{id}', 'name' => 'bins.show', 'screen' => 'screen:bins.show']);
});

it('keeps one row per way into a shared service, each with its own condition', function () {
    $writes = journeyOf('bins.check')['result']['writes'];
    $moves = array_values(array_filter($writes, static fn (array $w): bool => $w['model'] === 'JourneyFixture\Models\Move'));

    expect($writes[0])->toMatchArray(['model' => 'JourneyFixture\Models\Bin', 'op' => 'save', 'columns' => ['gross_weight', 'check_note', 'check_date', 'status'], 'at' => 'Bin::check:24', 'by' => 'handler'])
        ->and(array_map(static fn (array $w): array => [$w['at'], $w['from'], $w['via'], end($w['when'])['cond']], $moves))->toBe([
            ['Logbook::record:14', ['BinController::adjust:68'], ['BinController::adjust'], "\$request->boolean('adjust')"],
            ['Logbook::record:14', ['BinController::refill:74'], ['BinController::refill'], '$amount > 0'],
        ]);
});

it('writes what a hook or an observer writes once, under the conditions every way has', function () {
    $writes = journeyOf('bins.check')['result']['writes'];
    $byWhat = [];
    foreach ($writes as $write) {
        $byWhat[$write['model']] = $write;
    }

    expect($byWhat['JourneyFixture\Models\Shelf'])->toMatchArray(['op' => 'increment', 'columns' => ['stock_level'], 'by' => 'hook', 'ways' => 2, 'at' => 'Move::booted:23'])
        ->and(array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $byWhat['JourneyFixture\Models\Shelf']['when']))->toBe(["else \$bin->status === 'checked'", 'else $move->shelf_id === null'])
        ->and($byWhat['JourneyFixture\Models\Trail'])->toMatchArray(['op' => 'create', 'by' => 'observer', 'trigger' => 'observer JourneyFixture\Observers\MoveObserver::created', 'ways' => 2])
        ->and($byWhat['JourneyFixture\Models\Trail'])->not->toHaveKey('from');
});

it('names what each trigger writes and the trigger a job runs inside', function () {
    $triggers = journeyOf('bins.check')['result']['triggers'];
    $short = array_map(static fn (array $t): array => [$t['kind'], $t['name'], $t['inside'] ?? null, array_column($t['writes'], 'model'), $t['ways'] ?? 1], $triggers);

    expect($short)->toBe([
        ['hook', 'JourneyFixture\Models\Move created', null, ['JourneyFixture\Models\Shelf'], 2],
        ['observer', 'JourneyFixture\Observers\MoveObserver', null, ['JourneyFixture\Models\Trail'], 2],
        ['job', 'JourneyFixture\Jobs\NotifyKeeper', 'observer JourneyFixture\Observers\MoveObserver::created', [], 2],
    ]);
});

it('finds the screens that show what was saved: the landing, then those naming more distinctive written columns, then fewer calls', function () {
    $bin = seenGroup(journeyOf('bins.check')['result'], 'Bin');

    expect($bin['screens'])->toBe(10)
        ->and($bin['more'])->toBe(['screen:bins.redo', 'screen:reports.counts', 'screen:reports.labels', 'screen:reports.moves', 'screen:reports.stock'])
        ->and($bin['columns'])->toBe(['gross_weight', 'check_note', 'check_date'])
        ->and(array_map(static fn (array $s): array => [$s['screen'], $s['why'], $s['hops']], $bin['shown']))->toBe([
            ['screen:bins.show', ['redirect', 'shows check_date'], 0],
            // Two distinctive columns go before one, a call further down or not.
            ['screen:reports.daily', ['shows gross_weight, check_note'], 1],
            ['screen:bins.index', ['shows gross_weight'], 0],
            // The JSON it asks for takes the column out: get(['name', 'gross_weight']).
            ['screen:dashboard', ['shows gross_weight', 'asks GET /bins/summary'], 0],
            ['screen:bins.check-form', ['start'], 0],
        ])
        ->and($bin['shown'][1]['path'])->toBe(['GET /reports/daily', 'ReportController::daily', 'BinReport::rows', 'Bin (builder) get, whereDate'])
        ->and($bin['shown'][3]['path'])->toBe(['GET /dashboard', 'asks GET /bins/summary', 'BinController::summary', 'Bin (builder) get, where']);
});

it('counts what reads the model without reaching a screen, and a read too many calls away', function () {
    $bin = seenGroup(journeyOf('bins.check')['result'], 'Bin');

    // The command, four routes that are no screen (the check and the three probes), and the
    // archive's read four calls below its screen.
    expect($bin['not_screens'])->toBe(['reads' => 6, 'command' => 1, 'route' => 4, 'service' => 1])
        ->and(array_column($bin['shown'], 'screen'))->not->toContain('screen:reports.archive');

    $deeper = seenGroup(journeyOf('bins.check', ['--read-depth' => 4])['result'], 'Bin');
    expect($deeper['screens'])->toBe(11)
        ->and($deeper['more'])->toBe(['screen:bins.redo', 'screen:reports.counts', 'screen:reports.labels', 'screen:reports.moves', 'screen:reports.stock', 'screen:reports.archive'])
        ->and($deeper['not_screens'])->toBe(['reads' => 5, 'command' => 1, 'route' => 4]);
});

it('shows the screens naming a distinctive written column past the cap, and lists the rest by name', function () {
    $bin = seenGroup(journeyOf('bins.check', ['--limit' => 1])['result'], 'Bin');

    expect(array_column($bin['shown'], 'screen'))->toBe(['screen:bins.show', 'screen:reports.daily', 'screen:bins.index', 'screen:dashboard'])
        ->and($bin['more'])->toBe(['screen:bins.check-form', 'screen:bins.redo', 'screen:reports.counts', 'screen:reports.labels', 'screen:reports.moves', 'screen:reports.stock'])
        ->and($bin)->not->toHaveKey('left_out');
});

it('does not count a column the screen only asks for in a form field, nor one most models have', function () {
    $journey = journeyOf('bins.check')['result'];
    $bin = seenGroup($journey, 'Bin');
    $checkForm = array_values(array_filter($bin['shown'], static fn (array $s): bool => $s['screen'] === 'screen:bins.check-form'))[0];

    // check.blade.php has name="check_note" and old('check_note'). Four of the six models have
    // status; the cut, from how many models have each column of the fixture, is three.
    expect($checkForm['why'])->toBe(['start'])
        ->and($bin['columns'])->toBe(['gross_weight', 'check_note', 'check_date'])
        ->and($journey['distinctive'])->toBe(['at_most' => 3, 'models' => 6, 'without_fillable' => 1, 'from_graph' => 0]);
});

it('stops at the total per model and lists by name as many as configured, both from mapin.journey', function () {
    config(['mapin.journey.column_limit' => 2, 'mapin.journey.more_names' => 1]);
    $bin = seenGroup(journeyOf('bins.check', ['--limit' => 1])['result'], 'Bin');

    // The landing always; then one more that names a distinctive column, up to two; then one by name.
    expect(array_column($bin['shown'], 'screen'))->toBe(['screen:bins.show', 'screen:reports.daily'])
        ->and($bin['more'])->toBe(['screen:bins.index'])
        ->and($bin['left_out']['total'])->toBe($bin['screens'] - 3);
});

it('takes the casts of a model with no $fillable as its columns, says so, and still shows what only it has', function () {
    $stamp = seenGroup(journeyOf('probe.stamp', ['--limit' => 0])['result'], 'Stamp');

    // stamped_at is a cast; stamp_code is in no model's list, so no other model has it either.
    expect($stamp['columns'])->toBe(['stamp_code', 'stamped_at'])
        ->and(array_map(static fn (array $s): array => [$s['screen'], $s['why']], $stamp['shown']))->toBe([
            ['screen:stamps.dates', ['shows stamped_at']],
            ['screen:stamps.index', ['shows stamp_code']],
        ])
        ->and($stamp['more'])->toBe(['screen:stamps.count'])
        ->and($stamp['limits'])->toBe([['kind' => 'columns_without_fillable', 'model' => 'JourneyFixture\Models\Stamp']]);
});

it('goes on with what the graph keeps for a model whose file changed since the build or is gone, and says so', function () {
    File::append($this->app->basePath('app/JourneyFixture/Models/Bin.php'), "\n// edited after the build\n");
    File::delete($this->app->basePath('app/JourneyFixture/Models/Shelf.php'));
    $journey = journeyOf('bins.check')['result'];

    expect(seenGroup($journey, 'Bin')['limits'])->toBe([['kind' => 'columns_from_graph', 'model' => 'JourneyFixture\Models\Bin', 'file' => 'changed']])
        ->and(seenGroup($journey, 'Shelf')['limits'])->toBe([['kind' => 'columns_from_graph', 'model' => 'JourneyFixture\Models\Shelf', 'file' => 'missing']])
        ->and($journey['distinctive']['from_graph'])->toBe(2)
        // Bin's columns are in no list now, so no other model has them: they still count. So does
        // status, which only two of the models still list.
        ->and(seenGroup($journey, 'Bin')['columns'])->toBe(['gross_weight', 'check_note', 'check_date', 'status'])
        ->and(array_column(seenGroup($journey, 'Bin')['shown'], 'screen'))->toContain('screen:reports.daily', 'screen:bins.index');
});

it('finds the screen of a model only a hook writes', function () {
    $shelf = seenGroup(journeyOf('bins.check')['result'], 'Shelf');

    expect($shelf)->toMatchArray(['by' => 'hook', 'columns' => ['stock_level'], 'screens' => 2])
        ->and($shelf['shown'])->toBe([
            ['screen' => 'screen:shelves.index', 'route' => 'route:GET /shelves', 'why' => ['shows stock_level'], 'hops' => 0, 'path' => ['GET /shelves', 'ShelfController::index', 'Shelf (builder) get, orderBy']],
            ['screen' => 'screen:reports.stock', 'route' => 'route:GET /reports/stock', 'why' => ['shows stock_level'], 'hops' => 0, 'path' => ['GET /reports/stock', 'ReportController::stock', 'Bin (builder) sortBy, get, orderBy, with', 'relation Bin::shelf']],
        ])
        ->and($shelf)->not->toHaveKey('not_screens');
});

it('finds a screen that reads the model through a relation of one it reads, off an object or by name', function () {
    $move = seenGroup(journeyOf('bins.check')['result'], 'Move');

    // show: with('moves') and $bin->moves; moves: $bin->moves only; counts: withCount('moves') only.
    // labels reads bins and says "moves" only as a word, so it is not one.
    expect(array_map(static fn (array $s): array => [$s['screen'], $s['hops'], end($s['path'])], $move['shown']))->toBe([
        ['screen:bins.show', 0, 'relation Bin::moves'],
        ['screen:reports.counts', 0, 'relation Bin::moves'],
        ['screen:reports.moves', 0, 'relation Bin::moves'],
    ])
        ->and($move['screens'])->toBe(3);
});

it('does not take a with() on a view or a redirect, nor the rest of the chain after a loading call, for a relation', function () {
    $result = journeyOf('bins.check')['result'];
    $screensOf = static fn (array $group): array => [...array_column($group['shown'], 'screen'), ...($group['more'] ?? [])];

    // reports.stock loads with('shelf'), sorts by 'moves' after that call and gives the view and a
    // flash something called "moves": it reads moves through no relation, and shelves through one.
    expect($screensOf(seenGroup($result, 'Move')))->not->toContain('screen:reports.stock')
        ->and(array_map(static fn (array $s): array => [$s['screen'], end($s['path'])], seenGroup($result, 'Shelf')['shown']))
        ->toContain(['screen:reports.stock', 'relation Bin::shelf']);
});

it('starts at a button: the requests it sends, then the journey of the first that writes', function () {
    $journey = journeyOf('action:bins.check-form#check-bin')['result'];

    expect($journey['start'])->toBe(['kind' => 'action', 'key' => 'action:bins.check-form#check-bin', 'label' => 'Check bin', 'screen' => 'screen:bins.check-form'])
        ->and($journey['requests'])->toBe([['route' => 'route:POST /bins/{id}/check', 'verb' => 'POST', 'via' => 'form', 'certain' => true]])
        ->and($journey['followed'])->toBe('route:POST /bins/{id}/check')
        ->and(count($journey['writes']))->toBe(5);
});

it('lists the actions of a screen that send something, one journey each', function () {
    $journey = journeyOf('screen:bins.check-form')['result'];

    expect($journey['actions'])->toBe([['action' => 'action:bins.check-form#check-bin', 'label' => 'Check bin', 'route' => 'route:POST /bins/{id}/check', 'verb' => 'POST', 'via' => 'form', 'certain' => true]])
        ->and($journey)->not->toHaveKey('writes');
});

it('answers found false with candidates for a start it does not know', function () {
    Artisan::call('mapin:journey', ['start' => 'bins.chec', '--json' => true]);
    $out = json_decode(Artisan::output(), true);

    expect($out['found'])->toBeFalse();
});

it('prints a summary a person can read', function () {
    Artisan::call('mapin:journey', ['start' => 'bins.check']);
    $text = Artisan::output();

    expect($text)->toContain('Bin save')
        ->toContain('BinController::adjust:68')
        ->toContain('screen:bins.show')
        ->toContain('found no screen within 3 calls');
});

it('leaves effects as it was: no trace fields without a journey', function () {
    Artisan::call('mapin:effects', ['route' => 'bins.check', '--json' => true]);
    $effects = json_decode(Artisan::output(), true)['result'];

    foreach (['writes', 'hooks', 'observers', 'jobs'] as $kind) {
        foreach ($effects[$kind] as $effect) {
            expect($effect)->not->toHaveKeys(['trail', 'by', 'trigger', 'from', 'since']);
        }
    }
    expect(count(array_filter($effects['writes'], static fn (array $w): bool => $w['model'] === 'JourneyFixture\Models\Move')))->toBe(1);
});

/** @return string[] each condition as "kind cond" */
function conditionsOf(array $row): array
{
    return array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $row['when']);
}

it('keeps every way into a shared service, also those past the first method two ways reach', function () {
    $writes = journeyOf('probe.three')['result']['writes'];
    $moves = array_values(array_filter($writes, static fn (array $w): bool => $w['model'] === 'JourneyFixture\Models\Move'));
    $byWhat = [];
    foreach ($writes as $write) {
        $byWhat[$write['model']] = $write;
    }

    // adjust() twice and refill() once: three moves, each with its own condition and nothing else.
    expect(array_map(static fn (array $w): array => [$w['from'], conditionsOf($w)], $moves))->toBe([
        [['ProbeController::three:20', 'ProbeController::adjust:107'], ["if \$request->boolean('first')"]],
        [['ProbeController::three:23', 'ProbeController::adjust:107'], ["if \$request->boolean('second')"]],
        [['ProbeController::refill:112'], ["if \$request->boolean('refill')"]],
    ])
        ->and($byWhat['JourneyFixture\Models\Trail']['ways'])->toBe(3)
        ->and($byWhat['JourneyFixture\Models\Shelf']['ways'])->toBe(3)
        ->and(conditionsOf($byWhat['JourneyFixture\Models\Shelf']))->toBe(['else $move->shelf_id === null']);
});

it('puts a flash with no condition on every way out after it', function () {
    $outcomes = journeyOf('probe.chained')['result']['outcomes'];

    expect(array_map(static fn (array $o): array => [$o['redirect']['name'], array_column($o['messages'], 'text')], $outcomes))->toBe([
        ['bins.show', ['Holds for both.', 'Way A.']],
        ['bins.index', ['Holds for both.', 'Way B.']],
    ]);
});

it('keeps the same way out under two conditions as two rows, each with its own', function () {
    $outcomes = journeyOf('probe.twice')['result']['outcomes'];
    $same = array_values(array_filter($outcomes, static fn (array $o): bool => ($o['redirect']['name'] ?? null) === 'bins.index'));

    expect(array_map(conditionsOf(...), $same))->toBe([
        ["if \$request->boolean('x')"],
        ["else \$request->boolean('x')", "if \$request->boolean('y')"],
    ]);
});

it('takes the verb a form sends to a route that takes GET and POST', function () {
    $screen = journeyOf('screen:bins.redo')['result'];
    $action = $screen['actions'][0] ?? [];

    expect($action)->toMatchArray(['label' => 'Redo', 'verb' => 'POST', 'via' => 'form']);

    $journey = journeyOf($action['action'])['result'];
    expect($journey['followed'])->toBe($action['route'])
        ->and(array_column($journey['writes'], 'at'))->toContain('Bin::check:24');
});

it('keeps apart what a hook writes under each of its own conditions, and says each way has more', function () {
    $result = journeyOf('probe.relabel')['result'];
    $shelf = array_values(array_filter($result['writes'], static fn (array $w): bool => $w['model'] === 'JourneyFixture\Models\Shelf'));
    $hook = array_values(array_filter($result['triggers'], static fn (array $t): bool => $t['kind'] === 'hook'));

    // Two saves (front, back), each waking the hook, which restocks from two places: four ways, two rows.
    expect(array_map(static fn (array $w): array => [$w['at'], $w['ways'] ?? 1, conditionsOf($w), $w['when_per_way'] ?? false], $shelf))->toBe([
        ['Shelf::restock:13', 2, ["if \$crate->wasChanged('shelf_id')"], true],
        ['Shelf::restock:13', 2, ["else \$crate->wasChanged('shelf_id')"], true],
    ])
        ->and(array_map(static fn (array $t): array => [$t['name'], $t['ways'] ?? 1, $t['when'], $t['when_per_way'] ?? false], $hook))->toBe([
            ['JourneyFixture\Models\Crate updated', 2, [], true],
        ]);
});

it('does not give what two places wake the condition of one of them', function () {
    $result = journeyOf('probe.split')['result'];
    $observer = array_values(array_filter($result['triggers'], static fn (array $t): bool => $t['kind'] === 'observer'));

    expect(array_map(static fn (array $t): array => [$t['name'], $t['ways'] ?? 1, $t['when'], $t['when_per_way'] ?? false], $observer))->toBe([
        ['JourneyFixture\Observers\MoveObserver', 2, [], true],
    ]);
});
