<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use JourneyFixture\Http\BinController;
use JourneyFixture\Http\ProbeController;
use JourneyFixture\Http\ReportController;
use JourneyFixture\Http\ShelfController;

/*
 * Journeys (SPEC.md section 4.11): what a click writes, what that wakes, where the user lands, and
 * where what was saved is seen. Invented warehouse in tests/Fixtures/journeys: closing a bin saves
 * it, may record two moves through one shared ledger, and a move wakes a hook, an observer and a
 * queued job.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/journeys/app', $this->app->basePath('app/JourneyFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/journeys/resources/views', $this->app->basePath('resources/views/jr'));
    config(['mapin.paths' => ['app/JourneyFixture', 'resources/views/jr']]);

    Route::get('/bins', [BinController::class, 'index'])->name('bins.index');
    Route::get('/bins/summary', [BinController::class, 'summary'])->name('bins.summary');
    Route::get('/bins/{id}', [BinController::class, 'show'])->name('bins.show');
    Route::get('/bins/{id}/close', [BinController::class, 'closeForm'])->name('bins.close-form');
    Route::post('/bins/{id}/close', [BinController::class, 'close'])->name('bins.close');
    Route::get('/dashboard', [BinController::class, 'dashboard'])->name('dashboard');
    Route::get('/reports/daily', [ReportController::class, 'daily'])->name('reports.daily');
    Route::get('/reports/archive', [ReportController::class, 'archive'])->name('reports.archive');
    Route::get('/shelves', [ShelfController::class, 'index'])->name('shelves.index');
    Route::post('/probe/three/{id}', [ProbeController::class, 'three'])->name('probe.three');
    Route::post('/probe/chained/{id}', [ProbeController::class, 'chained'])->name('probe.chained');
    Route::post('/probe/twice/{id}', [ProbeController::class, 'twice'])->name('probe.twice');
    Route::match(['GET', 'POST'], '/bins/{id}/recount', [ProbeController::class, 'recount'])->name('bins.recount');
    Route::post('/probe/relabel/{id}', [ProbeController::class, 'relabel'])->name('probe.relabel');
    Route::post('/probe/split/{id}', [ProbeController::class, 'split'])->name('probe.split');
    Route::get('/reports/moves', [ReportController::class, 'moves'])->name('reports.moves');
    Route::get('/reports/counts', [ReportController::class, 'counts'])->name('reports.counts');
    Route::get('/reports/labels', [ReportController::class, 'labels'])->name('reports.labels');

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
    $journey = journeyOf('bins.close')['result'];

    expect($journey['start'])->toMatchArray(['kind' => 'route', 'key' => 'route:POST /bins/{id}/close', 'label' => 'bins.close', 'screen' => 'screen:bins.close-form'])
        ->and($journey['start']['from'])->toBe([['action' => 'action:bins.close-form#close-bin', 'label' => 'Close bin', 'screen' => 'screen:bins.close-form', 'via' => 'form']])
        ->and($journey['followed'])->toBe('route:POST /bins/{id}/close');
});

it('lists every way out of the handler, the JSON answer and the redirect both', function () {
    $outcomes = journeyOf('bins.close')['result']['outcomes'];
    $short = array_map(static fn (array $o): array => [
        $o['redirect']['name'] ?? (isset($o['redirect']['back']) ? 'back' : null),
        $o['messages'][0]['kind'] ?? null,
        $o['messages'][0]['text'] ?? null,
        array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $o['when']),
    ], $outcomes);

    expect($short)->toBe([
        ['bins.show', 'warning', 'This bin is closed already: open the bin again to count it.', ["if \$bin->status === 'closed'"]],
        ['back', 'error', 'Could not close the bin, try again: …', ["else \$bin->status === 'closed'", 'catch Exception']],
        [null, 'message', 'Bin closed.', ["else \$bin->status === 'closed'", 'if $request->expectsJson()']],
        ['bins.show', 'success', 'Bin closed.', ["else \$bin->status === 'closed'", 'else $request->expectsJson()']],
    ])->and($outcomes[0]['redirect'])->toBe(['route' => 'route:GET /bins/{id}', 'name' => 'bins.show', 'screen' => 'screen:bins.show']);
});

it('keeps one row per way into a shared service, each with its own condition', function () {
    $writes = journeyOf('bins.close')['result']['writes'];
    $moves = array_values(array_filter($writes, static fn (array $w): bool => $w['model'] === 'JourneyFixture\Models\Move'));

    expect($writes[0])->toMatchArray(['model' => 'JourneyFixture\Models\Bin', 'op' => 'save', 'columns' => ['counted_total', 'closing_note', 'closed_at', 'status'], 'at' => 'Bin::close:23', 'by' => 'handler'])
        ->and(array_map(static fn (array $w): array => [$w['at'], $w['from'], $w['via'], end($w['when'])['cond']], $moves))->toBe([
            ['Ledger::record:14', ['BinController::adjust:68'], ['BinController::adjust'], "\$request->boolean('adjust')"],
            ['Ledger::record:14', ['BinController::refill:74'], ['BinController::refill'], '$amount > 0'],
        ]);
});

it('writes what a hook or an observer writes once, under the conditions every way has', function () {
    $writes = journeyOf('bins.close')['result']['writes'];
    $byWhat = [];
    foreach ($writes as $write) {
        $byWhat[$write['model']] = $write;
    }

    expect($byWhat['JourneyFixture\Models\Shelf'])->toMatchArray(['op' => 'increment', 'columns' => ['stock_level'], 'by' => 'hook', 'ways' => 2, 'at' => 'Move::booted:23'])
        ->and(array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $byWhat['JourneyFixture\Models\Shelf']['when']))->toBe(["else \$bin->status === 'closed'", 'else $move->shelf_id === null'])
        ->and($byWhat['JourneyFixture\Models\Trail'])->toMatchArray(['op' => 'create', 'by' => 'observer', 'trigger' => 'observer JourneyFixture\Observers\MoveObserver::created', 'ways' => 2])
        ->and($byWhat['JourneyFixture\Models\Trail'])->not->toHaveKey('from');
});

it('names what each trigger writes and the trigger a job runs inside', function () {
    $triggers = journeyOf('bins.close')['result']['triggers'];
    $short = array_map(static fn (array $t): array => [$t['kind'], $t['name'], $t['inside'] ?? null, array_column($t['writes'], 'model'), $t['ways'] ?? 1], $triggers);

    expect($short)->toBe([
        ['hook', 'JourneyFixture\Models\Move created', null, ['JourneyFixture\Models\Shelf'], 2],
        ['observer', 'JourneyFixture\Observers\MoveObserver', null, ['JourneyFixture\Models\Trail'], 2],
        ['job', 'JourneyFixture\Jobs\NotifyCounter', 'observer JourneyFixture\Observers\MoveObserver::created', [], 2],
    ]);
});

it('finds the screens that show what was saved, the landing first and those naming a written column next', function () {
    $bin = seenGroup(journeyOf('bins.close')['result'], 'Bin');

    expect($bin['screens'])->toBe(9)
        ->and($bin['more'])->toBe(['screen:bins.recount', 'screen:reports.counts', 'screen:reports.labels', 'screen:reports.moves'])
        ->and($bin['columns'])->toBe(['counted_total', 'closing_note', 'closed_at'])
        ->and(array_map(static fn (array $s): array => [$s['screen'], $s['why'], $s['hops']], $bin['shown']))->toBe([
            ['screen:bins.show', ['redirect', 'shows closed_at'], 0],
            ['screen:bins.index', ['shows counted_total'], 0],
            // The JSON it asks for takes the column out: get(['name', 'counted_total']).
            ['screen:dashboard', ['shows counted_total', 'asks GET /bins/summary'], 0],
            ['screen:reports.daily', ['shows counted_total'], 1],
            ['screen:bins.close-form', ['start'], 0],
        ])
        ->and($bin['shown'][3]['path'])->toBe(['GET /reports/daily', 'ReportController::daily', 'BinReport::rows', 'Bin (builder) get, whereDate'])
        ->and($bin['shown'][2]['path'])->toBe(['GET /dashboard', 'asks GET /bins/summary', 'BinController::summary', 'Bin (builder) get, where']);
});

it('counts what reads the model without reaching a screen, and a read too many calls away', function () {
    $bin = seenGroup(journeyOf('bins.close')['result'], 'Bin');

    // The command, four routes that are no screen (the close and the three probes), and the
    // archive's read four calls below its screen.
    expect($bin['not_screens'])->toBe(['reads' => 6, 'command' => 1, 'route' => 4, 'service' => 1])
        ->and(array_column($bin['shown'], 'screen'))->not->toContain('screen:reports.archive');

    $deeper = seenGroup(journeyOf('bins.close', ['--read-depth' => 4])['result'], 'Bin');
    expect($deeper['screens'])->toBe(10)
        ->and($deeper['more'])->toBe(['screen:bins.recount', 'screen:reports.counts', 'screen:reports.labels', 'screen:reports.moves', 'screen:reports.archive'])
        ->and($deeper['not_screens'])->toBe(['reads' => 5, 'command' => 1, 'route' => 4]);
});

it('shows every screen naming a written column past the cap, and lists the rest by name', function () {
    $bin = seenGroup(journeyOf('bins.close', ['--limit' => 1])['result'], 'Bin');

    expect(array_column($bin['shown'], 'screen'))->toBe(['screen:bins.show', 'screen:bins.index', 'screen:dashboard', 'screen:reports.daily'])
        ->and($bin['more'])->toBe(['screen:bins.close-form', 'screen:bins.recount', 'screen:reports.counts', 'screen:reports.labels', 'screen:reports.moves'])
        ->and($bin)->not->toHaveKey('left_out');
});

it('does not count a column the screen only asks for in a form field, nor a one-word column', function () {
    $bin = seenGroup(journeyOf('bins.close')['result'], 'Bin');
    $closeForm = array_values(array_filter($bin['shown'], static fn (array $s): bool => $s['screen'] === 'screen:bins.close-form'))[0];

    // close.blade.php has name="closing_note" and old('closing_note'); status is in many views.
    expect($closeForm['why'])->toBe(['start'])
        ->and($bin['columns'])->not->toContain('status');
});

it('finds the screen of a model only a hook writes', function () {
    $shelf = seenGroup(journeyOf('bins.close')['result'], 'Shelf');

    expect($shelf)->toMatchArray(['by' => 'hook', 'columns' => ['stock_level'], 'screens' => 1])
        ->and($shelf['shown'])->toBe([['screen' => 'screen:shelves.index', 'route' => 'route:GET /shelves', 'why' => ['shows stock_level'], 'hops' => 0, 'path' => ['GET /shelves', 'ShelfController::index', 'Shelf (builder) get, orderBy']]])
        ->and($shelf)->not->toHaveKey('not_screens');
});

it('finds a screen that reads the model through a relation of one it reads, off an object or by name', function () {
    $move = seenGroup(journeyOf('bins.close')['result'], 'Move');

    // show: with('moves') and $bin->moves; moves: $bin->moves only; counts: withCount('moves') only.
    // labels reads bins and says "moves" only as a word, so it is not one.
    expect(array_map(static fn (array $s): array => [$s['screen'], $s['hops'], end($s['path'])], $move['shown']))->toBe([
        ['screen:bins.show', 0, 'relation Bin::moves'],
        ['screen:reports.counts', 0, 'relation Bin::moves'],
        ['screen:reports.moves', 0, 'relation Bin::moves'],
    ])
        ->and($move['screens'])->toBe(3);
});

it('starts at a button: the requests it sends, then the journey of the first that writes', function () {
    $journey = journeyOf('action:bins.close-form#close-bin')['result'];

    expect($journey['start'])->toBe(['kind' => 'action', 'key' => 'action:bins.close-form#close-bin', 'label' => 'Close bin', 'screen' => 'screen:bins.close-form'])
        ->and($journey['requests'])->toBe([['route' => 'route:POST /bins/{id}/close', 'verb' => 'POST', 'via' => 'form', 'certain' => true]])
        ->and($journey['followed'])->toBe('route:POST /bins/{id}/close')
        ->and(count($journey['writes']))->toBe(5);
});

it('lists the actions of a screen that send something, one journey each', function () {
    $journey = journeyOf('screen:bins.close-form')['result'];

    expect($journey['actions'])->toBe([['action' => 'action:bins.close-form#close-bin', 'label' => 'Close bin', 'route' => 'route:POST /bins/{id}/close', 'verb' => 'POST', 'via' => 'form', 'certain' => true]])
        ->and($journey)->not->toHaveKey('writes');
});

it('answers found false with candidates for a start it does not know', function () {
    Artisan::call('mapin:journey', ['start' => 'bins.clos', '--json' => true]);
    $out = json_decode(Artisan::output(), true);

    expect($out['found'])->toBeFalse();
});

it('prints a summary a person can read', function () {
    Artisan::call('mapin:journey', ['start' => 'bins.close']);
    $text = Artisan::output();

    expect($text)->toContain('Bin save')
        ->toContain('BinController::adjust:68')
        ->toContain('screen:bins.show')
        ->toContain('found no screen within 3 calls');
});

it('leaves effects as it was: no trace fields without a journey', function () {
    Artisan::call('mapin:effects', ['route' => 'bins.close', '--json' => true]);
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
        [['ProbeController::three:19', 'ProbeController::adjust:106'], ["if \$request->boolean('first')"]],
        [['ProbeController::three:22', 'ProbeController::adjust:106'], ["if \$request->boolean('second')"]],
        [['ProbeController::refill:111'], ["if \$request->boolean('refill')"]],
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
    $screen = journeyOf('screen:bins.recount')['result'];
    $action = $screen['actions'][0] ?? [];

    expect($action)->toMatchArray(['label' => 'Recount', 'verb' => 'POST', 'via' => 'form']);

    $journey = journeyOf($action['action'])['result'];
    expect($journey['followed'])->toBe($action['route'])
        ->and(array_column($journey['writes'], 'at'))->toContain('Bin::close:23');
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
