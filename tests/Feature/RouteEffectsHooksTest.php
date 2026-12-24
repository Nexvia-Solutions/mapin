<?php

declare(strict_types=1);

use HooksFixture\Http\EntryController;
use HooksFixture\Http\ProbeController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Query\RouteEffects;
use Mapin\Store\SqliteStore;

/*
 * Model hooks, the events a write fires and the columns it names (SPEC.md section 4.8). Invented
 * ledger in tests/Fixtures/effects-hooks: an Entry with hooks in boot(), booted(), a trait's
 * bootStamps() and its parent's booted(), an observer, a $dispatchesEvents, and a provider that
 * registers hooks by name.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/effects-hooks/app', $this->app->basePath('app/HooksFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/effects-hooks/resources/views', $this->app->basePath('resources/views/hooks'));
    config(['mapin.paths' => ['app/HooksFixture', 'resources/views/hooks']]);

    Route::get('/entries/create', [EntryController::class, 'create'])->name('entries.create');
    Route::post('/entries', [EntryController::class, 'store'])->name('entries.store');
    Route::put('/entries/{entry}', [EntryController::class, 'edit'])->name('entries.edit');
    Route::post('/entries/post', [EntryController::class, 'post'])->name('entries.post');
    Route::post('/entries/{entry}/bump', [EntryController::class, 'bump'])->name('entries.bump');
    Route::post('/entries/{entry}/quiet', [EntryController::class, 'quiet'])->name('entries.quiet');
    Route::post('/accounts/{account}/bulk', [EntryController::class, 'bulk'])->name('entries.bulk');
    Route::delete('/entries/{entry}', [EntryController::class, 'destroy'])->name('entries.destroy');
    Route::post('/entries/settle', [EntryController::class, 'settle'])->name('entries.settle');
    foreach (['leak', 'push', 'guards', 'main', 'elseLeft', 'closures', 'aborts', 'branches', 'saves', 'apart', 'loops'] as $probe) {
        Route::post('/probe/'.$probe.'/{entry}', [ProbeController::class, $probe])->name('probe.'.$probe);
    }
    Route::get('/probe/saves/{entry}', [ProbeController::class, 'savesForm'])->name('probe.saves.form');

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/HooksFixture'));
    File::deleteDirectory($this->app->basePath('resources/views/hooks'));
    @unlink(config('mapin.storage'));
});

/** @return array<string,mixed> */
function hooksEffects(string $route, array $options = []): array
{
    Artisan::call('mapin:effects', ['route' => $route, '--json' => true, ...$options]);

    return json_decode(Artisan::output(), true)['result'];
}

/** @return string[] "Model event @ Class::method" for each hook a route runs */
function hooksRun(array $result): array
{
    return array_map(static fn (array $h): string => substr(strrchr($h['model'], '\\'), 1).' '.$h['event'].' @ '.substr(strrchr($h['hook'], '\\'), 1), $result['hooks']);
}

/** @return string[] "Model op" for each write, "(query)" or "(quiet)" when it fires nothing */
function writesRun(array $result): array
{
    return array_map(static fn (array $w): string => substr(strrchr($w['model'], '\\'), 1).' '.$w['op'].(($w['mass'] ?? false) ? ' (query)' : '').(($w['quiet'] ?? false) ? ' (quiet)' : ''), $result['writes']);
}

it('runs the hooks a create fires: boot(), the parent\'s booted(), the trait\'s bootStamps(), not the ones of other events', function () {
    $r = hooksEffects('entries.store');

    expect(hooksRun($r))->toEqualCanonicalizing([
        'Entry creating @ Entry::boot',
        'Entry created @ Entry::boot',
        'Entry created @ BaseRecord::booted',
        'Entry saving @ Stamps::bootStamps',
    ])
        ->and(collect($r['observers'])->firstWhere('observer', 'HooksFixture\Observers\EntryObserver')['methods'])->toBe(['created', 'saved'])
        // What the hooks write, under the hook's own conditions after the route's.
        ->and(writesRun($r))->toContain('RecordLog create', 'StampLog create', 'Account increment (query)', 'ObserverLog create')
        ->and(writesRun($r))->not->toContain('AuditTrail create');
});

it('reads only the lines of a hook, not the whole method it is written in', function () {
    $r = hooksEffects('entries.store');
    $increment = collect($r['writes'])->first(fn (array $w): bool => str_ends_with($w['model'], 'Account') && $w['op'] === 'increment');

    expect($increment['in'])->toBe('method:HooksFixture\Models\Entry::boot')
        ->and(array_column($increment['when'], 'cond'))->toContain("\$entry->kind === 'fee'");
});

it('follows a call on a model a relation or a query returns, at confidence 0.7', function () {
    $r = hooksEffects('entries.store');
    $update = collect($r['writes'])->first(fn (array $w): bool => str_ends_with($w['model'], 'Account') && $w['op'] === 'update');

    expect($update['in'])->toBe('method:HooksFixture\Models\Account::stampLastEntry')
        ->and($update['columns'])->toBe(['last_entry_at'])
        // An update fires no created hook: Account's, registered by name, is not run.
        ->and(collect($r['hooks'])->pluck('model')->unique()->values()->all())->toBe(['HooksFixture\Models\Entry']);

    $settle = collect(hooksEffects('entries.settle')['writes'])->firstWhere('in', 'method:HooksFixture\Models\Account::settle');
    expect($settle['op'])->toBe('update')
        ->and($settle['columns'])->toBe(['settled_at']);

    config(['mapin.effects.min_confidence' => 0.8]);
    expect(collect(hooksEffects('entries.store')['writes'])->pluck('in')->all())->not->toContain('method:HooksFixture\Models\Account::stampLastEntry')
        ->and(collect(hooksEffects('entries.settle')['writes'])->pluck('in')->all())->not->toContain('method:HooksFixture\Models\Account::settle');
});

it('says the negated condition after an early return', function () {
    $r = hooksEffects('entries.store');
    $create = collect($r['writes'])->first(fn (array $w): bool => str_ends_with($w['model'], 'Entry') && $w['op'] === 'create');

    expect(array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $create['when']))
        ->toBe(["else \$request->boolean('dry_run')", 'if $account']);
});

it('says when a hook is reached again from inside itself, and follows it once', function () {
    $limits = hooksEffects('entries.store')['limits'];

    // The sale's fee is created inside the hook itself.
    expect(collect($limits)->where('kind', 'cycle')->where('in', 'method:HooksFixture\Models\Entry::boot')->pluck('what')->all())
        ->toBe(['hook HooksFixture\Models\Entry created (method:HooksFixture\Models\Entry::boot:'.lineOf('Models/Entry.php', 'static::created(function ($entry)').')']);
});

it('says a cycle that closes through a method read before by another way', function () {
    $r = hooksEffects('entries.post');
    $cycles = collect($r['limits'])->where('kind', 'cycle');

    // Ledger::record() saves, the created hook calls Ledger::fee(), which calls record() again.
    expect($cycles->pluck('in')->all())->toContain('method:HooksFixture\Services\Ledger::fee')
        ->and($cycles->firstWhere('in', 'method:HooksFixture\Services\Ledger::fee')['what'])->toStartWith('hook HooksFixture\Models\Entry created');
});

it('says what the depth left out', function () {
    $r = hooksEffects('entries.store', ['--depth' => 0]);
    $depth = collect($r['limits'])->firstWhere('kind', 'depth');

    expect($r['hooks'])->toHaveCount(4)
        ->and($depth['not_followed'])->toContain('observer HooksFixture\Observers\EntryObserver::created')
        ->and(writesRun($r))->not->toContain('RecordLog create');
});

it('fires updating and updated for an increment on the model, never saving or saved', function () {
    $r = hooksEffects('entries.bump');

    expect(hooksRun($r))->toBe(['Entry updated @ Entry::booted'])
        ->and($r['observers'][0]['methods'])->toBe(['updated']);
});

it('runs the save hooks of a model saved with columns set before it, and lists those columns', function () {
    $r = hooksEffects('entries.edit');
    $save = collect($r['writes'])->firstWhere('op', 'save');

    expect($save['columns'])->toBe(['note', 'amount'])
        ->and(hooksRun($r))->toContain('Entry saving @ Stamps::bootStamps', 'Entry updated @ Entry::booted')
        ->and(hooksRun($r))->not->toContain('Entry updated @ BaseRecord::boot');
});

it('runs no hook and wakes no observer for a quiet write or one inside withoutEvents()', function () {
    $r = hooksEffects('entries.quiet');

    expect($r['hooks'])->toBe([])
        ->and($r['observers'])->toBe([])
        ->and(writesRun($r))->toBe(['Entry saveQuietly (quiet)', 'Entry create (quiet)'])
        ->and($r['writes'][1]['when'][0])->toBe(['kind' => 'quiet', 'cond' => 'withoutEvents']);
});

it('runs no hook and wakes no observer for a write through a query, a relation\'s query or DB::table()', function () {
    $r = hooksEffects('entries.bulk');

    expect(writesRun($r))->toContain('Entry update (query)', 'Entry increment (query)', 'Entry insert (query)', 'Entry upsert (query)')
        ->and(collect($r['tables'])->pluck('table')->all())->toBe(['entries'])
        // The relation's create makes an entry and saves it: that one fires.
        ->and(hooksRun($r))->toEqualCanonicalizing([
            'Entry creating @ Entry::boot',
            'Entry created @ Entry::boot',
            'Entry created @ BaseRecord::booted',
            'Entry saving @ Stamps::bootStamps',
        ])
        ->and(collect($r['writes'])->first(fn (array $w): bool => ($w['relation'] ?? null) !== null && $w['op'] === 'update')['mass'] ?? false)->toBeTrue();
});

it('lists the columns a write names: the keys of its array and the column of an increment', function () {
    $r = hooksEffects('entries.bulk');
    $columns = collect($r['writes'])->mapWithKeys(fn (array $w): array => [writesRun(['writes' => [$w]])[0] => $w['columns'] ?? []]);

    // The increment on the model and the one through a query are two entries, each with its columns.
    expect($columns['Entry update (query)'])->toBe(['note'])
        ->and($columns['Entry insert (query)'])->toBe(['account_id', 'amount'])
        ->and($columns['Account increment'])->toBe(['balance', 'touched_by'])
        ->and($columns['Account increment (query)'])->toBe(['balance']);
});

it('runs a hook registered with a callable whole, and dispatches the $dispatchesEvents event of a delete', function () {
    $r = hooksEffects('entries.destroy');

    expect(hooksRun($r))->toBe(['Entry deleting @ Entry::beforeDelete'])
        ->and(collect($r['events'])->pluck('event')->all())->toBe(['HooksFixture\Events\EntryRemoved'])
        ->and(writesRun($r))->toContain('AuditTrail create', 'Notice create');
});

it('keeps a hook registered by name for that class: the parent\'s updated() by name is not the child\'s', function () {
    $r = hooksEffects('entries.edit');

    expect(collect($r['hooks'])->pluck('hook')->all())->not->toContain('method:HooksFixture\Providers\HooksServiceProvider::boot');
});

/** @return string[] "kind cond" for each condition, "(guard)" after a guard */
function whenRead(array $effect): array
{
    return array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'].(($c['guard'] ?? false) ? ' (guard)' : ''), $effect['when']);
}

it('reads abort_if(), abort_unless(), throw_if() and an if that leaves with an else as guards', function () {
    $aborts = hooksEffects('probe.aborts')['writes'][0];
    $else = hooksEffects('probe.elseLeft')['writes'][0];

    expect($aborts['op'])->toBe('delete')
        ->and(whenRead($aborts))->toBe(['else $request->a (guard)', 'if $request->b (guard)', 'if $request->c (guard)'])
        ->and(whenRead($else))->toBe(['else $request->a (guard)']);
});

it('says how many guards an edge left out, apart from the branches', function () {
    $delete = hooksEffects('probe.guards')['writes'][0];
    Artisan::call('mapin:effects', ['route' => 'probe.guards']);

    // Five guards: the edge keeps the three innermost and says it cut two guards, no branch.
    expect(whenRead($delete))->toBe(['else $request->c (guard)', 'else $request->d (guard)', 'else $request->e (guard)'])
        ->and($delete)->not->toHaveKey('when_more')
        ->and($delete['when_more_guards'])->toBe(2)
        ->and(Artisan::output())->toContain('else $request->e (+2 checks not shown)');
});

it('keeps up to four branches on an edge and says when one is missing', function () {
    $r = hooksEffects('probe.branches');
    $own = collect($r['writes'])->where('in', 'method:HooksFixture\\Http\\ProbeController::branches')->keyBy('op');
    Artisan::call('mapin:effects', ['route' => 'probe.branches']);

    // The delete is on four branches behind one guard: the guard goes, the four stay. The update is
    // on five: the outermost goes, and when_more says a branch is missing.
    expect(whenRead($own['delete']))->toBe(['if $request->a', 'if $request->b', 'if $request->c', 'if $request->d'])
        ->and($own['delete'])->not->toHaveKey('when_more')
        ->and($own['delete']['when_more_guards'])->toBe(1)
        ->and(whenRead($own['update']))->toBe(['if $request->b', 'if $request->c', 'if $request->d', 'if $request->e'])
        ->and($own['update']['when_more'])->toBe(1)
        ->and($own['update']['when_more_guards'])->toBe(1)
        ->and(Artisan::output())->toContain('(+1 branch, +1 check not shown)');
});

it('ranks by the branches an effect is on, then depth, then guards, and keeps that place', function () {
    $writes = hooksEffects('probe.main')['writes'];
    $notice = collect($writes)->first(fn (array $w): bool => str_ends_with($w['model'], 'Notice'));

    // The delete passed two checks and is on no branch: it comes before what runs only when
    // $request->odd. The notice the delete's listener creates runs whenever the delete does, so that
    // place is kept over the one under the branch, even one call further.
    expect(writesRun(['writes' => $writes])[0])->toBe('Entry delete')
        ->and($notice['in'])->toBe('method:HooksFixture\Listeners\NotifyRemoval::handle')
        ->and($notice['places'])->toBe(2);
});

it('keeps a write through a query, or a quiet one, apart from the same write on the model', function () {
    $r = hooksEffects('probe.apart');
    $own = array_values(array_filter($r['writes'], fn (array $w): bool => $w['in'] === 'method:HooksFixture\\Http\\ProbeController::apart'));

    // Each fires something different: the update on the model runs the hooks, the one through the
    // query does not; the same with the create inside withoutEvents(). One place must not hide the other.
    expect(writesRun(['writes' => $own]))->toBe(['Entry update', 'Entry create', 'Entry update (query)', 'Entry create (quiet)'])
        ->and(collect($r['hooks'])->pluck('event')->unique()->sort()->values()->all())->toContain('created', 'updated');
});

it('lists no write for a push() on a collection', function () {
    expect(hooksEffects('probe.push')['writes'])->toBe([]);
});

it('keeps the columns of a chained fill() on its save, and those a closure sets on its parameter inside it', function () {
    $own = collect(hooksEffects('probe.leak')['writes'])->where('in', 'method:HooksFixture\\Http\\ProbeController::leak');

    expect($own->map(fn (array $w): array => [$w['op'], $w['columns'] ?? []])->values()->all())
        ->toBe([['save', ['kind']], ['update', ['note']]])
        ->and(hooksEffects('probe.closures')['writes'][0])->not->toHaveKey('columns');
});

it('prints hooks, columns, quiet writes, when_more and the limits as text too', function () {
    Artisan::call('mapin:effects', ['route' => 'entries.post']);
    $post = Artisan::output();
    Artisan::call('mapin:effects', ['route' => 'entries.quiet']);
    $quiet = Artisan::output();

    expect($post)->toContain('Hooks:', 'HooksFixture\Models\Entry created -> method:HooksFixture\Models\Entry::boot:', 'Entry create [account_id, amount, kind]', 'Limits:', 'cycle: hook HooksFixture\Models\Entry created')
        ->and($quiet)->toContain('Entry saveQuietly (quiet) [note]');
});

it('keeps only the branches in a screen\'s on_save and counts the guards, so a guarded effect never reads as always', function () {
    Artisan::call('mapin:skeleton', ['screen' => 'probe.saves.form', '--json' => true]);
    $skeleton = json_decode(Artisan::output(), true)['result'];
    $save = collect($skeleton['on_save'])->firstWhere('route', 'route:POST /probe/saves/{entry}');
    $write = fn (string $model, string $op): array => collect($save['writes'])->first(fn (array $w): bool => $w['model'] === 'HooksFixture\\Models\\'.$model && $w['op'] === $op);

    // Before the guards: no condition at all, so always. After them: no `when`, but the two guards
    // counted. Inside an if after them: the branch, and the guards counted.
    expect($write('Notice', 'create'))->not->toHaveKeys(['when', 'when_more_guards'])
        ->and($write('Entry', 'update'))->not->toHaveKey('when')
        ->and($write('Entry', 'update')['when_more_guards'])->toBe(2)
        ->and($write('Account', 'create')['when'])->toBe([['kind' => 'if', 'cond' => "\$request->kind === 'fee'"]])
        ->and($write('Account', 'create')['when_more_guards'])->toBe(2)
        ->and(collect($skeleton['on_save'])->flatMap(fn (array $s): array => [...$s['writes'], ...$s['messages'], ...$s['redirects'], ...$s['observers']])
            ->flatMap(fn (array $e): array => $e['when'] ?? [])->contains(fn (array $c): bool => $c['guard'] ?? false))->toBeFalse();

    Artisan::call('mapin:skeleton', ['screen' => 'probe.saves.form']);
    $text = Artisan::output();
    $line = fn (string $what, string $when): string => sprintf('    write    %-40s %s', 'HooksFixture\\Models\\'.$what, $when);
    expect($text)->toContain($line('Notice create', 'always'))
        ->and($text)->toContain($line('Entry update', 'after 2 checks'))
        ->and($text)->toContain($line('Account create', "if \$request->kind === 'fee' (+2 checks not shown)"));
});

it('says always only when nothing at all was left out of the conditions', function () {
    $if = ['kind' => 'if', 'cond' => '$a'];

    expect(RouteEffects::describeWhen(['when' => []]))->toBe('always')
        ->and(RouteEffects::describeWhen(['when_more_guards' => 1]))->toBe('after 1 check')
        ->and(RouteEffects::describeWhen(['when_more_guards' => 3]))->toBe('after 3 checks')
        ->and(RouteEffects::describeWhen(['when' => [$if], 'when_more_guards' => 2]))->toBe('if $a (+2 checks not shown)')
        ->and(RouteEffects::describeWhen(['when' => [$if], 'when_more' => 1, 'when_more_guards' => 1]))->toBe('if $a (+1 branch, +1 check not shown)')
        ->and(RouteEffects::describeWhen(['when' => [$if]]))->toBe('if $a');
});

it('lists in a screen\'s on_save the hooks a save runs and what the walk did not follow, in short', function () {
    Artisan::call('mapin:skeleton', ['screen' => 'entries.create', '--json' => true]);
    $skeleton = json_decode(Artisan::output(), true)['result'];
    $post = collect($skeleton['on_save'])->firstWhere('route', 'route:POST /entries/post');

    // Which event of which model, no place and no conditions; the limits as counts (the created
    // hook comes back inside itself and through Ledger::fee(): two places).
    expect($post['hooks'])->toContain(['model' => 'HooksFixture\Models\Entry', 'event' => 'created'])
        ->and(collect($post['hooks'])->every(fn (array $h): bool => array_keys($h) === ['model', 'event']))->toBeTrue()
        ->and($post['limits'])->toBe(['cycles' => 2])
        ->and($skeleton['fingerprint']['sections'])->toHaveKey('on_save');

    // Only the handler: the call to Ledger::record() is left past the depth. The sheet says only
    // that (the count moves with any new call down there); mapin:effects has how many.
    config(['mapin.effects.depth' => 0]);
    Artisan::call('mapin:skeleton', ['screen' => 'entries.create', '--json' => true]);
    $short = collect(json_decode(Artisan::output(), true)['result']['on_save'])->firstWhere('route', 'route:POST /entries/post');
    Artisan::call('mapin:effects', ['route' => 'POST /entries/post', '--depth' => 0, '--json' => true]);
    $depth = collect(json_decode(Artisan::output(), true)['result']['limits'])->firstWhere('kind', 'depth');

    expect($short['limits']['calls_not_followed'])->toBeTrue()
        ->and($depth['calls_not_followed'])->toBeInt()->toBeGreaterThan(0);
});

/** The line of the first line of a fixture file that contains $text. */
function lineOf(string $file, string $text): int
{
    foreach (file(__DIR__.'/../Fixtures/effects-hooks/app/'.$file) as $i => $line) {
        if (str_contains($line, $text)) {
            return $i + 1;
        }
    }

    throw new RuntimeException("{$text} is not in {$file}");
}

it('types the item of a foreach over a long query chain, and a reassignment only from a typed method', function () {
    hooksEffects('probe.loops');
    $pdo = (new SqliteStore(config('mapin.storage')))->pdo();
    $unresolved = array_map('intval', $pdo->query("SELECT u.line FROM unresolved u JOIN files f ON f.id = u.file_id WHERE f.path LIKE '%ProbeController.php' AND u.member = 'update'")->fetchAll(PDO::FETCH_COLUMN));
    $calls = array_map('intval', $pdo->query("SELECT e.line FROM edges e JOIN nodes n ON n.id = e.from_id WHERE n.key = 'method:HooksFixture\\Http\\ProbeController::loops' AND e.type = 'calls' AND e.meta LIKE '%\"update\"%'")->fetchAll(PDO::FETCH_COLUMN));
    $file = 'Http/ProbeController.php';

    // A chain of ten calls types the collection, and the foreach its item. An item reassigned inside
    // an `if` from a method with no return type loses its type after it; from a typed one it keeps it.
    expect($calls)->toContain(lineOf($file, "'long chain'"), lineOf($file, "'typed'"))
        ->and($unresolved)->toContain(lineOf($file, "'untyped'"))
        ->and($unresolved)->not->toContain(lineOf($file, "'long chain'"));

    // A method with no return type that returns a chain on another method of the model is that
    // chain: `openEntries()` is `$this->entries()->whereNull(...)`, `newestOpenEntries()` goes on
    // from it. One that may also return null is not typed. A variable passed by reference to a
    // typed parameter is of that type after the call.
    expect($calls)->toContain(lineOf($file, "'open'"), lineOf($file, "'newest'"), lineOf($file, "'picked'"))
        ->and($unresolved)->toContain(lineOf($file, "'either'"));
});
