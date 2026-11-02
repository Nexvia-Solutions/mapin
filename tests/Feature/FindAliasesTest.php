<?php

declare(strict_types=1);

use Fixture\Http\Controllers\BookController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Graph\NodeType;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

/**
 * Query::find() resolves every exact way a developer names a node, not just its key, its own
 * name and a class's short name (SPEC.md section 1.26). Each case below is a lookup a real
 * session made against a real application and got `found: false` for, while the graph held the
 * answer under a different spelling.
 */
beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);

    // Written here, not added to the shared fixture, so the golden graph other tests compare against stays put.
    File::ensureDirectoryExists($this->app->basePath('app/MapinFixture/Console'));
    File::put($this->app->basePath('app/MapinFixture/Console/SyncCatalogCommand.php'), <<<'PHP'
        <?php

        namespace Fixture\Console;

        class SyncCatalogCommand
        {
            protected $signature = 'catalog:sync {--force : Skip the confirmation}';

            public function handle(): int
            {
                return 0;
            }
        }
        PHP);

    Route::get('/dashboard', [BookController::class, 'index'])->name('dashboard.index');
    Route::post('/books', [BookController::class, 'store'])->name('books.store');
    Route::get('/admin/reports', [BookController::class, 'index'])->middleware('module.access:reports')->name('admin.reports.index');
    Route::get('/admin/ledger', [BookController::class, 'index'])->middleware('module.access:ledger')->name('admin.ledger.index');
    Route::get('/plain', [BookController::class, 'index'])->middleware('plain.mw')->name('plain');
    Route::get('/inbox', [BookController::class, 'index'])->name('inbox.show');
    Route::post('/inbox', [BookController::class, 'store'])->name('inbox.store');
    Artisan::call('mapin:build', ['--full' => true]);

    $this->query = new Query(new SqliteStore((string) config('mapin.storage')), base_path());
    $this->find = fn (string $name, ?NodeType $type = null) => $this->query->find($name, $type, false);
    $this->keys = fn ($result) => $result->found ? array_column($result->result, 'key') : [];
    $this->rules = fn ($result) => $result->found ? array_column($result->result, 'matched_by', 'key') : [];
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
});

it('labels the three base rules too, so a caller always sees why a row came back', function () {
    $byKey = ($this->find)('class:Fixture\\Http\\Controllers\\BookController');
    $byName = ($this->find)('Fixture\\Http\\Controllers\\BookController');
    $byShort = ($this->find)('BookController');

    expect(array_values(($this->rules)($byKey)))->toBe(['key'])
        ->and(array_values(($this->rules)($byName)))->toBe(['name'])
        ->and(array_values(($this->rules)($byShort)))->toBe(['short_name'])
        ->and($byShort->confidence)->toBe(1.0);
});

it('labels a fuzzy look-alike as fuzzy, with the lower confidence', function () {
    $result = $this->query->find('Contro', null, true);

    expect($result->confidence)->toBe(0.6)
        ->and(array_unique(array_column($result->result, 'matched_by')))->toBe(['fuzzy']);
});

it('finds a method by Class::method, Class@method and a namespace-qualified Class::method', function (string $spelling) {
    $result = ($this->find)($spelling);

    expect(($this->rules)($result))->toBe(['method:Fixture\\Http\\Controllers\\BookController::store' => 'class_method']);
})->with([
    'short class' => 'BookController::store',
    'route-action spelling' => 'BookController@store',
    'trailing parentheses' => 'BookController::store()',
    'trailing namespace segments' => 'Controllers\\BookController::store',
    'full FQCN' => 'Fixture\\Http\\Controllers\\BookController::store',
    'FQCN with leading backslash' => '\\Fixture\\Http\\Controllers\\BookController::store',
]);

it('does not answer Class::method for a method the class does not declare, or a class name that is only a substring', function (string $spelling) {
    expect(($this->find)($spelling)->found)->toBeFalse();
})->with([
    'method missing' => 'BookController::doesNotExist',
    'class is only a suffix of the real name' => 'Controller::store',
    'segments cut mid-name' => 'ookController::store',
]);

it('finds a route by its name, which a route node only carries in its meta', function () {
    $result = ($this->find)('books.store');

    expect(($this->rules)($result))->toBe(['route:POST /books' => 'route_name']);
});

it('treats a name as a URI only when it contains a slash', function () {
    expect(($this->rules)(($this->find)('/inbox')))->toBe(['route:GET /inbox' => 'route_uri', 'route:POST /inbox' => 'route_uri'])
        ->and(($this->rules)(($this->find)('admin/reports')))->toBe(['route:GET /admin/reports' => 'route_uri'])
        ->and(($this->find)('inbox', NodeType::Route)->found)->toBeFalse('a bare word is not a URI')
        ->and(($this->find)('reports', NodeType::Route)->found)->toBeFalse();
});

it('does not take a partial URI for the route', function () {
    expect(($this->find)('/admin', NodeType::Route)->found)->toBeFalse()
        ->and(($this->find)('admin/report', NodeType::Route)->found)->toBeFalse();
});

it('finds every use of a middleware alias, and still finds a single use by its full name', function () {
    $alias = ($this->find)('module.access');
    $full = ($this->find)('module.access:reports');

    expect(($this->rules)($alias))->toBe([
        'middleware:module.access:ledger' => 'middleware_alias',
        'middleware:module.access:reports' => 'middleware_alias',
    ])
        ->and(($this->rules)($full))->toBe(['middleware:module.access:reports' => 'name'])
        ->and(($this->find)('module', NodeType::Middleware)->found)->toBeFalse('only the part before the colon is the alias');
});

it('finds a class by a trailing run of whole namespace segments, and by FQCN with a leading backslash', function () {
    $suffix = ($this->find)('Controllers\\BookController');
    $leading = ($this->find)('\\Fixture\\Http\\Controllers\\BookController');

    expect(($this->rules)($suffix))->toBe(['class:Fixture\\Http\\Controllers\\BookController' => 'namespace_suffix'])
        ->and(($this->rules)($leading))->toBe(['class:Fixture\\Http\\Controllers\\BookController' => 'fqcn'])
        ->and(($this->find)('Controllers\\Book')->found)->toBeFalse('a suffix has to end where the class name ends')
        ->and(($this->find)('ntrollers\\BookController')->found)->toBeFalse('and start where a namespace segment starts');
});

it('finds the class that handles an Artisan command by the command name', function () {
    $result = ($this->find)('catalog:sync');

    expect(($this->rules)($result))->toBe(['class:Fixture\\Console\\SyncCatalogCommand' => 'command_signature'])
        ->and(($this->find)('catalog')->found)->toBeFalse('a command name is the whole first word of the signature')
        ->and(($this->find)('catalog:syn')->found)->toBeFalse();
});

it('keeps the command name across an incremental build that does not touch the file', function () {
    Artisan::call('mapin:build');

    expect(($this->rules)(($this->find)('catalog:sync')))->toBe(['class:Fixture\\Console\\SyncCatalogCommand' => 'command_signature']);
});

it('respects the type filter for every rule', function () {
    expect(($this->find)('books.store', NodeType::ClassLike)->found)->toBeFalse()
        ->and(($this->find)('catalog:sync', NodeType::Method)->found)->toBeFalse()
        ->and(($this->find)('BookController::store', NodeType::Route)->found)->toBeFalse()
        ->and(($this->find)('BookController::store', NodeType::Method)->found)->toBeTrue();
});

it('still answers found: false with suggestions, not a guess, for a name no rule identifies', function () {
    $result = ($this->find)('backend.admin.nothing.here');

    expect($result->found)->toBeFalse();
});

it('returns each node once even when two rules identify it', function () {
    // An alias with no arguments is both the middleware node's own name and its alias.
    $result = ($this->find)('plain.mw');

    expect(($this->rules)($result))->toBe(['middleware:plain.mw' => 'name'])
        ->and($result->result)->toHaveCount(1);
});

it('lets the route tool take a bare URI when exactly one method serves it, and lists the candidates when several do', function () {
    $single = $this->query->route('admin/reports');
    $ambiguous = $this->query->route('/inbox');

    expect($single->found)->toBeTrue()
        ->and($single->result['key'])->toBe('route:GET /admin/reports')
        ->and($ambiguous->found)->toBeFalse()
        ->and(array_column($ambiguous->suggestions, 'key'))->toBe(['route:GET /inbox', 'route:POST /inbox']);
});
