<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use ReactFixture\PlantController;

/**
 * SPEC.md section 4.4.1: a screen a React script draws into its view, on an invented garden shop.
 * The layout loads the entry, the entry mounts a component on an element of the view, and the
 * component's fields and buttons are read like markup, each button followed to the routes its
 * handler reaches.
 */
beforeEach(function () {
    mapinCopyReactFixtures($this->app);
    config([
        'mapin.paths' => ['app/ReactFixture', 'resources/views/rx', 'resources/js/rx'],
        'mapin.functional.components' => ['x-select' => 'select'],
    ]);

    Route::get('/garden/plants', [PlantController::class, 'index'])->name('plants.index');
    Route::get('/garden/typed', [PlantController::class, 'typed'])->name('plants.typed');
    Route::get('/garden/help', [PlantController::class, 'help'])->name('plants.help');
    Route::get('/garden/plants/data', [PlantController::class, 'data'])->name('plants.data');
    Route::get('/garden/plants/{id}', [PlantController::class, 'show'])->name('plants.show');
    Route::post('/garden/plants', [PlantController::class, 'store'])->name('plants.store');
    Route::delete('/garden/plants/{id}', [PlantController::class, 'destroy'])->name('plants.destroy');
    Route::post('/garden/notify/mail', [PlantController::class, 'notifyMail'])->name('notify.mail');
    Route::post('/garden/notify/sms', [PlantController::class, 'notifySms'])->name('notify.sms');
});

afterEach(function () {
    mapinCleanupReactFixtures($this->app);
});

function reactSkeleton(string $screen): array
{
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:skeleton', ['screen' => $screen, '--json' => true]);

    return json_decode(Artisan::output(), true)['result'];
}

/** @param array<string,mixed> $skeleton */
function reactAction(array $skeleton, string $label): array
{
    foreach ($skeleton['actions'] as $action) {
        if (($action['label'] ?? null) === $label) {
            return $action;
        }
    }

    return [];
}

it('reads the fields a React screen draws into the element its layout script mounts on', function () {
    $skeleton = reactSkeleton('plants.index');
    $fields = collect($skeleton['fields']);

    $search = $fields->firstWhere('label', 'Search plants');
    expect($search)->not->toBeNull()
        ->and($search['label_source'])->toBe('aria');

    // A label tied by htmlFor, inside a modal that only shows while `showNew` holds.
    $name = $fields->firstWhere('label', 'Name');
    expect($name['required'])->toBeTrue()
        ->and($name['shown_when'])->toContain('showNew');

    // A component from a package, declared in mapin.functional.components.
    expect($fields->firstWhere('type', 'select'))->not->toBeNull();
});

it('follows each button to the routes its handler reaches, a caller prefix included', function () {
    $skeleton = reactSkeleton('plants.index');

    expect(reactAction($skeleton, 'Save')['route'] ?? null)->toBe('route:POST /garden/plants')
        ->and(reactAction($skeleton, 'Delete')['route'] ?? null)->toBe('route:DELETE /garden/plants/{id}')
        ->and(reactAction($skeleton, 'Save')['by_script'] ?? null)->toBeTrue();
});

it('marks as possible what a handler reaches through a state change or one value of several', function () {
    $skeleton = reactSkeleton('plants.index');

    // setPage reaches the effect that watches `page`, which loads the list.
    expect(reactAction($skeleton, 'Next')['possible_routes'] ?? [])->toContain('route:GET /garden/plants/data')
        ->and(reactAction($skeleton, 'Next')['route'] ?? null)->toBeNull();

    // CHANNELS[channel] || CHANNELS.mail: either channel.
    $notify = reactAction($skeleton, 'Notify');
    expect($notify['possible_routes'] ?? [])->toContain('route:POST /garden/notify/mail', 'route:POST /garden/notify/sms');

    // A prefix that is one of two paths: the route of the one the application has.
    expect(reactAction($skeleton, 'Remove the first')['possible_routes'] ?? [])->toBe(['route:DELETE /garden/plants/{id}']);

    $onSave = collect($skeleton['on_save'])->keyBy('route');
    expect($onSave['route:POST /garden/plants'])->not->toHaveKey('possible')
        ->and($onSave['route:POST /garden/notify/sms']['possible'] ?? null)->toBeTrue();
});

it('reads a clickable row as an action and says where it sends the browser', function () {
    $skeleton = reactSkeleton('plants.index');
    $row = collect($skeleton['actions'])->firstWhere('kind', 'clickable');

    expect($row)->not->toBeNull()
        ->and($row['navigates_to'] ?? [])->toContain('/garden/plants/{}');
});

it('leaves out backdrops, handlers that only stop the event and mounts on elements the view does not have', function () {
    $skeleton = reactSkeleton('plants.index');
    $labels = collect($skeleton['actions'])->pluck('label')->all();

    expect(collect($skeleton['actions'])->where('kind', 'clickable')->count())->toBe(1)
        // The other variant of the mount, drawn under its own condition.
        ->and($labels)->toContain('Back to the list');

    $back = reactAction($skeleton, 'Back to the list');
    expect(implode(' ', $back['shown_when'] ?? []))->toContain('window.__garden_cards');
});

it('reads a control drawn in two places that never show together once, and one in two places that can, twice', function () {
    $skeleton = reactSkeleton('plants.index');
    $labels = collect($skeleton['actions'])->pluck('label');

    // The toolbar on a narrow screen or a wide one is one toolbar; the one shown while adding
    // can be on the page with either, so it is a second button.
    expect($labels->filter(fn ($l) => $l === 'Add from the toolbar')->count())->toBe(2);

    $add = collect($skeleton['actions'])->first(fn ($a) => $a['label'] === 'Add from the toolbar' && ! in_array('showNew', $a['shown_when'] ?? [], true));
    expect(implode(' ', $add['shown_when'] ?? []))->not->toContain('innerWidth')
        // Either place's handler: the desktop one saves.
        ->and($add['route'] ?? null)->toBe('route:POST /garden/plants');
});

it('follows a component written as an arrow function, also one a module exports by name', function () {
    $labels = collect(reactSkeleton('plants.index')['actions'])->pluck('label');

    expect($labels)->toContain('3 waiting')
        ->and($labels)->toContain('Water now');
});

it('mounts each root on its own element when several in one function share a name', function () {
    $help = reactSkeleton('plants.help');

    expect(collect($help['actions'])->pluck('label'))->toContain('Water now')
        ->and($help['limits'] ?? [])->toBe([]);
});

it('names a TypeScript entry as a limit instead of reading it, once', function () {
    $limits = json_encode(reactSkeleton('plants.typed')['limits'] ?? []);

    expect($limits)->toContain('TypeScript and Vue screens are not read')
        ->and($limits)->not->toContain('what that script draws is not read');
});

it('reads nothing a script draws when the script reader is turned off', function () {
    config(['mapin.functional.scripts.enabled' => false]);

    expect(reactSkeleton('plants.index')['fields'])->toBe([])
        ->and(json_encode(reactSkeleton('plants.typed')['limits'] ?? []))->toContain('what that script draws is not read');
});

it('gives the same skeleton twice, byte for byte', function () {
    $first = reactSkeleton('plants.index');
    $second = reactSkeleton('plants.index');

    expect($second['fingerprint'])->toBe($first['fingerprint']);
});
