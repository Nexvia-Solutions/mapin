<?php

declare(strict_types=1);

use FieldsFixture\BookController;
use FieldsFixture\PanelController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mapin\Functional\Surface\SurfaceReader;
use Mapin\Mcp\Adapters\SkeletonToolAdapter;
use Mapin\Mcp\MapinServer;
use Mapin\Store\SqliteStore;

/**
 * SPEC.md section 4.4: the fields and actions of a screen, read from its Blade view and the views
 * it includes, on an invented bookshop.
 */
beforeEach(function () {
    mapinCopyFieldFixtures($this->app);
    config(['mapin.paths' => ['app/FieldsFixture', 'resources/views/fld']]);
    app('translator')->addLines([
        'books.tabs.main' => 'Main data',
        'books.fields.title' => 'Title',
        'books.fields.stock' => 'Stock',
        'books.fields.language' => 'Language',
        'books.placeholders.title' => 'The title as on the cover',
        'books.placeholders.search' => 'Search books',
        'books.help.title' => 'Keep it short',
        'books.actions.save' => 'Save',
        'books.actions.search' => 'Search',
        'books.actions.new' => 'New book',
    ], 'en');
    app('translator')->addLines([
        'books.tabs.main' => 'Datos principales',
        'books.fields.title' => 'Titulo',
        'books.actions.save' => 'Guardar',
    ], 'es');

    Route::get('/books', [BookController::class, 'index'])->name('books.index');
    Route::get('/books/create', [BookController::class, 'create'])->name('books.create');
    Route::get('/books/{id}/edit', [BookController::class, 'edit'])->name('books.edit');
    Route::post('/books', [BookController::class, 'store'])->name('books.store');
    Route::put('/books/{id}', [BookController::class, 'update'])->name('books.update');
    Route::post('/books/import', [BookController::class, 'import'])->name('books.import');
});

afterEach(function () {
    mapinCleanupFieldFixtures($this->app);
});

/** @return array<string, array<string,mixed>> field key => meta, for one screen */
function fieldsOf(string $screenId): array
{
    $store = new SqliteStore(config('mapin.storage'));
    $rows = $store->pdo()->query("SELECT key, meta FROM nodes WHERE type = 'field' AND key LIKE 'field:{$screenId}#%' ORDER BY json_extract(meta, '\$.order')")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $out[$row['key']] = json_decode($row['meta'], true);
    }

    return $out;
}

function buildFields(): SqliteStore
{
    Artisan::call('mapin:build', ['--full' => true]);

    return new SqliteStore(config('mapin.storage'));
}

function skeletonOf(string $screen, ?string $locale = null): array
{
    Artisan::call('mapin:skeleton', array_filter(['screen' => $screen, '--json' => true, '--locale' => $locale]));

    return json_decode(Artisan::output(), true);
}

/** @param array<string,mixed> $skeleton */
function fieldNamed(array $skeleton, string $name): array
{
    foreach ($skeleton['result']['fields'] as $field) {
        if (($field['name'] ?? null) === $name) {
            return $field;
        }
    }

    return [];
}

it('reads the fields of a screen, with the label each one is tied to by the page', function () {
    buildFields();
    $s = skeletonOf('books.create');

    expect(fieldNamed($s, 'title'))->toMatchArray(['label' => 'Title', 'label_source' => 'for', 'required' => true, 'required_source' => 'attribute', 'placeholder' => 'The title as on the cover', 'help' => 'Keep it short', 'section' => 'Main data'])
        ->and(fieldNamed($s, 'author'))->toMatchArray(['label' => 'Author', 'label_source' => 'wrapping', 'help' => 'Full name, as printed'])
        ->and(fieldNamed($s, 'genre_id'))->toMatchArray(['label' => 'Genre', 'label_source' => 'aria', 'type' => 'select', 'placeholder' => 'Choose one'])
        ->and(fieldNamed($s, 'in_stock'))->toMatchArray(['type' => 'checkbox', 'label' => 'In stock', 'label_source' => 'for']);
});

it('reads a select as its fixed options and says the rest come from a loop', function () {
    buildFields();
    $genre = fieldNamed(skeletonOf('books.create'), 'genre_id');

    expect($genre['options'])->toBe([['value' => '1', 'label' => 'Novel'], ['value' => '2', 'label' => 'Poetry']])
        ->and($genre['options_dynamic'])->toBeTrue();
});

it('reads a group of radio buttons as one field whose label is the legend', function () {
    buildFields();
    $format = fieldNamed(skeletonOf('books.create'), 'format');

    expect($format)->toMatchArray(['type' => 'radio', 'label' => 'Format', 'label_source' => 'legend'])
        ->and($format['options'])->toBe([['value' => 'paper', 'label' => 'Paper'], ['value' => 'ebook', 'label' => 'E-book']])
        ->and($format)->not->toHaveKey('section'.'_extra')
        ->and($format['section'])->toBe('Main data');
});

it('follows an include and gives its variables the literal values the include passed', function () {
    buildFields();
    $price = fieldNamed(skeletonOf('books.create'), 'price');

    expect($price)->toMatchArray(['type' => 'number', 'label' => 'Price', 'section' => 'Pricing']);
});

it('reads Blade components as fields: attributes, a label inside a group, rules', function () {
    buildFields();
    $s = skeletonOf('books.create');

    expect(fieldNamed($s, 'stock'))->toMatchArray(['type' => 'number', 'label' => 'Stock', 'label_source' => 'group', 'required' => true, 'required_source' => 'rules'])
        ->and(fieldNamed($s, 'isbn'))->toMatchArray(['label' => 'ISBN', 'label_source' => 'attribute', 'placeholder' => '978-...', 'required' => true])
        ->and(fieldNamed($s, 'language'))->toMatchArray(['type' => 'select', 'label' => 'Language']);
});

it('does not count a label that is only nearby as the label, and says so', function () {
    buildFields();
    $loose = fieldNamed(skeletonOf('books.create'), 'loose');

    expect($loose)->not->toHaveKey('label')->and($loose['label_candidate'])->toBe('Loose label');
});

it('leaves out what is not the screen: the layout, comments, scripts, hidden inputs and unknown components', function () {
    $store = buildFields();
    $names = array_column(array_map(static fn (array $f): array => ['n' => $f['name'] ?? ''], array_values(fieldsOf('books.create'))), 'n');

    expect($names)->not->toContain('should_not_be_read')->not->toContain('in_comment')->not->toContain('from_js')->not->toContain('mystery')->not->toContain('_token')
        ->and(json_decode($store->getMeta('functional_report'), true)['unknown_components'])->toBe(['x-fancy-widget' => 1]);
});

it('reads the actions of a screen and where each one goes', function () {
    buildFields();
    $actions = skeletonOf('books.create')['result']['actions'];
    $byLabel = array_column($actions, null, 'label');

    expect($byLabel['Save'])->toMatchArray(['kind' => 'submit', 'route_name' => 'books.store', 'route' => 'route:POST /books', 'method' => 'POST'])
        ->and($byLabel['Cancel'])->toMatchArray(['kind' => 'link', 'route_name' => 'books.index'])
        ->and($byLabel['Preview'])->toMatchArray(['kind' => 'button', 'by_script' => true])
        ->and($byLabel['Preview'])->not->toHaveKey('route')
        ->and($byLabel)->not->toHaveKey('x');
});

it('gives a form with no submit control an implicit action, and resolves a literal URL to its route', function () {
    buildFields();
    $implicit = array_values(array_filter(skeletonOf('books.create')['result']['actions'], static fn (array $a): bool => ($a['implicit'] ?? false) === true));

    expect($implicit)->toHaveCount(1)->and($implicit[0])->toMatchArray(['kind' => 'submit', 'route' => 'route:POST /books/import', 'path' => 'books/import']);
});

it('reads the real verb of a form that spoofs it with @method', function () {
    buildFields();
    $action = skeletonOf('books.edit')['result']['actions'][0];

    expect($action)->toMatchArray(['method' => 'PUT', 'route' => 'route:PUT /books/{id}', 'route_name' => 'books.update']);
});

it('stores fields and actions as nodes with has_field, has_action and submits_to edges', function () {
    $store = buildFields();
    $count = fn (string $sql): int => (int) $store->pdo()->query($sql)->fetchColumn();

    expect($count("SELECT COUNT(*) FROM nodes WHERE type = 'field' AND key LIKE 'field:books.create#%'"))->toBe(12)
        ->and($count("SELECT COUNT(*) FROM edges WHERE type = 'has_field'"))->toBe($count("SELECT COUNT(*) FROM nodes WHERE type = 'field'"))
        ->and($count("SELECT COUNT(*) FROM edges WHERE type = 'has_action'"))->toBe($count("SELECT COUNT(*) FROM nodes WHERE type = 'action'"))
        ->and($count("SELECT COUNT(*) FROM edges WHERE type = 'submits_to'"))->toBeGreaterThan(5);
});

it('resolves translation keys in the build language and again in another one on request', function () {
    buildFields();

    expect(fieldNamed(skeletonOf('books.create'), 'title')['label'])->toBe('Title')
        ->and(fieldNamed(skeletonOf('books.create', 'es'), 'title')['label'])->toBe('Titulo')
        ->and(fieldNamed(skeletonOf('books.create', 'es'), 'title')['section'])->toBe('Datos principales')
        ->and(skeletonOf('books.create', 'es')['result']['actions'][0]['label'])->toBe('Guardar')
        ->and(skeletonOf('books.create', 'es')['result']['locale'])->toBe('es');
});

it('reports the translation keys it could not find instead of showing them as labels', function () {
    $store = buildFields();
    file_put_contents(base_path('resources/views/fld/books/index.blade.php'), "<label for=\"z\">{{ __('books.fields.nowhere') }}</label><input id=\"z\" name=\"z\">", FILE_APPEND);
    Artisan::call('mapin:build');
    $report = json_decode($store->getMeta('functional_report'), true);

    expect($report['missing_translation_keys_sample'])->toContain('books.fields.nowhere');
});

it('gives the same skeleton twice, byte for byte', function () {
    buildFields();

    expect(json_encode(skeletonOf('books.create')['result']))->toBe(json_encode(skeletonOf('books.create')['result']));
});

it('changes the fingerprint when a screen changes and not when only the code around it moves', function () {
    buildFields();
    $before = skeletonOf('books.create')['result']['fingerprint'];

    // Lines move, a field moves to another partial: nothing a user sees changed.
    $view = base_path('resources/views/fld/books/create.blade.php');
    file_put_contents($view, "\n\n".file_get_contents($view));
    Artisan::call('mapin:build');
    $moved = skeletonOf('books.create')['result']['fingerprint'];

    // A new required field: the screen is different.
    file_put_contents($view, str_replace('<input type="checkbox" name="in_stock"', '<input type="text" name="subtitle" required aria-label="Subtitle"><input type="checkbox" name="in_stock"', file_get_contents($view)));
    Artisan::call('mapin:build');
    $changed = skeletonOf('books.create')['result']['fingerprint'];

    expect($moved)->toBe($before)
        ->and($changed['skeleton'])->not->toBe($before['skeleton'])
        ->and($changed['sections']['fields'])->not->toBe($before['sections']['fields'])
        ->and($changed['sections']['actions'])->toBe($before['sections']['actions'])
        ->and($changed['sections']['access'])->toBe($before['sections']['access']);
});

it('connects screens through a plain link, not only through a button', function () {
    buildFields();
    $edit = skeletonOf('books.edit')['result'];
    $index = skeletonOf('books.index')['result']['connections'];

    // "Back to the books" is a plain link: no action of the screen, but a way out of it.
    expect(array_column($edit['actions'], 'label'))->not->toContain('Back to the books')
        ->and(array_column($edit['connections']['links_to'], 'key'))->toContain('screen:books.index')
        ->and(array_column($index['reached_from'], 'key'))->toContain('screen:books.edit');
});

it('lists the screens a screen links to and the ones that link to it', function () {
    buildFields();
    $index = skeletonOf('books.index')['result']['connections'];
    $create = skeletonOf('books.create')['result']['connections'];

    expect(array_column($index['links_to'], 'key'))->toContain('screen:books.create')
        ->and(array_column($create['reached_from'], 'key'))->toContain('screen:books.index')
        ->and(array_column($create['links_to'], 'key'))->toContain('screen:books.index');
});

it('answers found false, with candidates, for a screen it does not know', function () {
    buildFields();
    $missing = skeletonOf('books.nowhere');

    expect($missing['found'])->toBeFalse()->and($missing)->toHaveKey('suggestions');
});

it('is a tool of the MCP server', function () {
    $tools = (new ReflectionClass(MapinServer::class))->getDefaultProperties()['tools'];
    expect($tools)->toContain(SkeletonToolAdapter::class)
        ->and($this->app->make(SkeletonToolAdapter::class)->name())->toBe('skeleton');

    buildFields();
    Artisan::call('mapin:query', ['tool' => 'skeleton', '--arg' => ['screen=books.index']]);
    $viaQuery = json_decode(Artisan::output(), true);
    expect($viaQuery['found'])->toBeTrue()->and($viaQuery['result']['screen']['key'])->toBe('screen:books.index');
});

it('says in the limits when a view hands its screen to a script', function () {
    $reader = new SurfaceReader(fn (string $v) => "<div id=\"app\"></div>\n@php(\$a = viteAssets('resources/js/components/Foo/List.jsx'))", null);
    $result = $reader->read('x');

    expect($result['fields'])->toBe([])
        ->and($result['limits'])->toContain(['kind' => 'script', 'detail' => 'the view loads resources/js/components/Foo/List.jsx: what that script draws is not read']);
});

it('treats a title attribute as help and never as the label', function () {
    $reader = new SurfaceReader(fn (string $v) => '<select name="p" title="Para cambiarla necesitás el permiso"></select>', null);
    $field = $reader->read('x')['fields'][0];

    expect($field['label'])->toBeNull()
        ->and($field['help'])->toBe('Para cambiarla necesitás el permiso')
        ->and($field['help_source'])->toBe('title');
});

it('names the modal a field sits in as its section', function () {
    $reader = new SurfaceReader(fn (string $v) => '<div class="modal-content"><div class="modal-header"><h5 class="modal-title">New product</h5></div><input name="sku"></div>', null);

    expect($reader->read('x')['fields'][0]['section'])->toBe('New product');
});

/** The panel of a book: buttons that send their request from a script, to the URL a data attribute holds. */
function panelActions(): array
{
    Route::get('/books/{id}/panel', [PanelController::class, 'show'])->name('books.panel');
    Route::post('/books/{id}/archive', [PanelController::class, 'archive'])->name('books.archive');
    Route::post('/books/{id}/prices', [PanelController::class, 'syncPrices'])->name('books.prices.sync');
    Route::delete('/books/{id}', [PanelController::class, 'destroy'])->name('books.destroy');
    buildFields();

    return array_column(skeletonOf('books.panel')['result']['actions'], null, 'label');
}

it('sends a button to the route its data-url names, with the verb unknown', function () {
    $a = panelActions();

    expect($a['Archive'])->toMatchArray(['kind' => 'button', 'route' => 'route:POST /books/{id}/archive', 'route_name' => 'books.archive', 'by_script' => true])
        ->and($a['Archive'])->not->toHaveKey('method')
        ->and($a['Archive'])->not->toHaveKey('routes');
});

it('sends a button to every route its data attributes name, and to both branches of a ternary', function () {
    $a = panelActions();

    expect($a['Save prices']['routes'])->toBe(['route:PUT /books/{id}', 'route:POST /books/{id}/prices'])
        ->and($a['Save']['routes'])->toBe(['route:PUT /books/{id}', 'route:POST /books']);
});

it('matches a url() in a data attribute by its shape, and takes the verb from data-method', function () {
    $a = panelActions();

    expect($a['Import'])->toMatchArray(['kind' => 'link', 'route' => 'route:POST /books/import', 'path' => 'books/import'])
        ->and($a['Delete'])->toMatchArray(['route' => 'route:DELETE /books/{id}', 'method' => 'DELETE'])
        // Without data-method, books/{id} is the PUT and the DELETE: no way to tell.
        ->and($a['Remove'])->toMatchArray(['path' => 'books/{}'])
        ->and($a['Remove'])->not->toHaveKey('route');
});

it('does not take a literal, a control with a destination of its own, or an element that is no action', function () {
    $a = panelActions();
    $store = new SqliteStore(config('mapin.storage'));
    $count = fn (string $sql): int => (int) $store->pdo()->query($sql)->fetchColumn();

    expect($a['Cover'])->not->toHaveKey('route')->and($a['Cover'])->not->toHaveKey('path')
        // The route a data-url names and the app does not have: written, not reached.
        ->and($a['Gone'])->toMatchArray(['route_name' => 'books.gone'])->and($a['Gone'])->not->toHaveKey('route')
        ->and($a['Back'])->toMatchArray(['kind' => 'link', 'route' => 'route:GET /books', 'route_name' => 'books.index'])
        ->and(count($a))->toBe(9)
        ->and($count("SELECT COUNT(*) FROM edges e JOIN nodes a ON a.id = e.from_id WHERE e.type = 'submits_to' AND a.key LIKE 'action:books.panel#%' AND json_extract(e.meta, '$.via') = 'data'"))->toBe(7);
});

it('says on the edge which data attribute named the route', function () {
    panelActions();
    $store = new SqliteStore(config('mapin.storage'));
    $meta = $store->pdo()->query("SELECT e.meta FROM edges e JOIN nodes a ON a.id = e.from_id JOIN nodes r ON r.id = e.to_id WHERE e.type = 'submits_to' AND a.key = 'action:books.panel#btn-prices' AND r.key = 'route:POST /books/{id}/prices'")->fetchColumn();

    expect(json_decode((string) $meta, true))->toBe(['via' => 'data', 'attr' => 'data-url-prices', 'resolved_by' => 'route_name']);
});

it('lists in on_save every route a button reaches through its data attributes', function () {
    panelActions();
    $routes = array_column(skeletonOf('books.panel')['result']['on_save'], 'actions', 'route');

    expect(array_keys($routes))->toEqualCanonicalizing(['route:POST /books/{id}/archive', 'route:PUT /books/{id}', 'route:POST /books/{id}/prices', 'route:POST /books', 'route:POST /books/import', 'route:DELETE /books/{id}'])
        ->and($routes['route:PUT /books/{id}'])->toBe(['action:books.panel#btn-prices', 'action:books.panel#btn-save']);
});
