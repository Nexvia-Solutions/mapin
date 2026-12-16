<?php

declare(strict_types=1);

use FieldsFixture\BookController;
use FieldsFixture\BulkController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/*
 * A form written inside `<script type="text/x-template">` (Vue), `text/html` or a Handlebars
 * template is part of the screen: a framework renders it into the page. A script the browser runs,
 * or one holding JSON, is still not read.
 */
beforeEach(function () {
    mapinCopyFieldFixtures($this->app);
    config(['mapin.paths' => ['app/FieldsFixture', 'resources/views/fld']]);

    Route::get('/books/bulk', [BulkController::class, 'edit'])->name('books.bulk');
    Route::post('/books/import', [BookController::class, 'import'])->name('books.import');

    Artisan::call('mapin:build', ['--full' => true]);
    $this->store = new SqliteStore(config('mapin.storage'));
});

afterEach(function () {
    mapinCleanupFieldFixtures($this->app);
});

it('reads the fields of a form written in template scripts, with their labels', function () {
    $fields = [];
    foreach ($this->store->pdo()->query("SELECT meta FROM nodes WHERE type = 'field' AND key LIKE 'field:books.bulk#%' ORDER BY json_extract(meta, '$.order')") as $row) {
        $meta = json_decode($row['meta'], true);
        $fields[$meta['name']] = $meta;
    }

    expect(array_keys($fields))->toBe(['price', 'reason', 'row_note', 'tag'])
        ->and($fields['price'])->toMatchArray(['label' => 'New price', 'label_source' => 'for', 'required' => true, 'type' => 'number'])
        ->and($fields['reason'])->toMatchArray(['label' => 'Reason', 'label_source' => 'wrapping'])
        ->and($fields['row_note'])->toMatchArray(['label' => 'Row note']);
});

it('links the submit button of a template form to its route', function () {
    expect(mapinEdgeExists($this->store, 'submits_to', 'action:books.bulk#apply', 'route:POST /books/import'))->toBeTrue();
});
