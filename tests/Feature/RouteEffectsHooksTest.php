<?php

declare(strict_types=1);

use HooksFixture\Http\EntryController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/*
 * Model hooks, the events a write fires and the columns it names (SPEC.md section 4.8). Invented
 * ledger in tests/Fixtures/effects-hooks: an Entry with hooks in boot(), booted(), a trait's
 * bootStamps() and its parent's booted(), an observer, a $dispatchesEvents, and a provider that
 * registers hooks by name.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/effects-hooks/app', $this->app->basePath('app/HooksFixture'));
    config(['mapin.paths' => ['app/HooksFixture']]);

    Route::post('/entries', [EntryController::class, 'store'])->name('entries.store');
    Route::put('/entries/{entry}', [EntryController::class, 'edit'])->name('entries.edit');
    Route::post('/entries/post', [EntryController::class, 'post'])->name('entries.post');
    Route::post('/entries/{entry}/bump', [EntryController::class, 'bump'])->name('entries.bump');
    Route::post('/entries/{entry}/quiet', [EntryController::class, 'quiet'])->name('entries.quiet');
    Route::post('/accounts/{account}/bulk', [EntryController::class, 'bulk'])->name('entries.bulk');
    Route::delete('/entries/{entry}', [EntryController::class, 'destroy'])->name('entries.destroy');
    Route::post('/entries/settle', [EntryController::class, 'settle'])->name('entries.settle');

    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/HooksFixture'));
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
    $columns = collect($r['writes'])->mapWithKeys(fn (array $w): array => [substr(strrchr($w['model'], '\\'), 1).' '.$w['op'] => $w['columns'] ?? []]);

    expect($columns['Entry update'])->toBe(['note'])
        ->and($columns['Entry insert'])->toBe(['account_id', 'amount'])
        ->and($columns['Account increment'])->toBe(['balance', 'touched_by']);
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
