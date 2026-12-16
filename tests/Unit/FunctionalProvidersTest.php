<?php

declare(strict_types=1);

use Mapin\Functional\DefaultAccessProvider;
use Mapin\Functional\RouteInfo;
use Mapin\Functional\TitleResolver;

it('reads can: and Spatie permission middleware, in alias and class form, and reads roles apart', function () {
    $info = (new DefaultAccessProvider)->accessFor(new RouteInfo('GET', 'x', null, [
        'auth',
        'can:edit-orders,order',
        'Illuminate\Auth\Middleware\Authorize:view-reports',
        'permission:a|b,c',
        'Spatie\Permission\Middleware\PermissionMiddleware:d',
        'role:admin',
        'role_or_permission:e|f',
        'throttle:60,1',
    ], null));

    expect(array_map(static fn ($p) => [$p->name, $p->source], $info->permissions))->toBe([
        ['edit-orders', 'can'],
        ['view-reports', 'can'],
        ['a', 'spatie'],
        ['b', 'spatie'],
        ['c', 'spatie'],
        ['d', 'spatie'],
    ]);
    expect($info->modules)->toBe([]);
    // Roles are not permissions: they come out as roles, and `role_or_permission:` as roles of the either-or kind.
    expect(array_map(static fn ($r) => [$r->name, $r->source], $info->roles))->toBe([['admin', 'spatie'], ['e', 'spatie_either'], ['f', 'spatie_either']]);
});

it('resolves a title from the places a person would look, in order', function (string $blade, ?string $expected) {
    expect((new TitleResolver)->resolve($blade))->toBe($expected);
})->with([
    'inline section' => ["@section('title', 'Inventory')\n<h1>Other</h1>", 'Inventory'],
    'double quotes' => ['@section("title", "Stock & more")', 'Stock & more'],
    'translated literal' => ["@section('title', __('Customers'))", 'Customers'],
    'block section' => ["@section('title')\n  Price lists\n@endsection", 'Price lists'],
    'html title' => ['<title>Invoices</title><h1>No</h1>', 'Invoices'],
    'first h1' => ['<div><h1 class="big">Cash <small>drawer</small></h1></div>', 'Cash drawer'],
    'echo literal' => ['<h1>{{ "Taxes" }}</h1>', 'Taxes'],
    'literal plus runtime value' => ['<h1>Order {{ $order->number }}</h1>', 'Order'],
    'only a runtime value falls to the next candidate' => ['<h1>{{ $title }}</h1><title>Fallback</title>', 'Fallback'],
    'interpolated variable in a literal' => ['@section("title", "Transfer #$transfer->number")'."\n<h1>Transfer detail</h1>", 'Transfer detail'],
    'translation key is not a title' => ["@section('title', __('admin::app.catalog.create.title'))\n<h1>Create</h1>", 'Create'],
    'dash left behind by a removed value' => ["<h1>Settlement \u{2014} {{ \$x->number }}</h1>", 'Settlement'],
    'nothing literal' => ['<h1>{{ $title }}</h1>', null],
    'only punctuation' => ['<h1> # - </h1>', null],
    'no candidates' => ['<p>hello</p>', null],
]);
