<?php

declare(strict_types=1);

use Mapin\Extract\Js\JsReader;
use Mapin\Extract\Js\JsScope;

it('reads call arguments past strings, templates, regex literals and comments', function () {
    $code = "fetch(`/a/\${x.replace(/[,)]/g, '')}`, { // a ) here\n method: 'POST', /* ) */ body: f(g(')')) })";

    $args = array_map(static fn (string $a): string => (string) preg_replace('/\s+/', ' ', $a), array_column(JsReader::arguments($code, 5) ?? [], 0));

    expect($args)->toBe([
        "`/a/\${x.replace(/[,)]/g, '')}`",
        "{ method: 'POST', body: f(g(')')) }",
    ]);
});

it('keeps a quote that never closes on its own line to that line', function () {
    $code = "<p>Don't</p>\nfetch('/books', { method: 'DELETE' })";

    $args = JsReader::arguments($code, strpos($code, '('));

    expect(array_column($args ?? [], 0))->toBe(["'/books'", "{ method: 'DELETE' }"]);
});

it('reads a declaration split across lines up to where it ends', function () {
    $code = "const url = id\n    ? `/a/\${id}`\n    : '/a' // new one\nconst next = 1;";

    expect(JsReader::expressionAt($code, strlen('const url =')))->toBe("id\n    ? `/a/\${id}`\n    : '/a'");
});

it('splits a ternary only at its own top-level colon', function () {
    expect(JsReader::ternary("a ? (b ? 'x' : 'y') : c?.d ?? 'z'"))->toBe(['a', "(b ? 'x' : 'y')", "c?.d ?? 'z'"]);
    expect(JsReader::ternary('{ a: 1 }'))->toBeNull();
});

it('reads an object literal\'s plain, quoted and shorthand properties', function () {
    expect(JsReader::objectProperties("{ url: '/a', 'type': \"POST\", method, ...rest, [k]: 1 }"))
        ->toBe(['url' => "'/a'", 'type' => '"POST"', 'method' => 'method']);
});

it('does not read a name as a constant when the file binds it another way too', function () {
    $code = <<<'JS'
const ONE = '/one';
let twice = '/a';
twice = '/b';
const shadowed = '/c';
function load(shadowed) { return shadowed; }
const looped = '/d';
for (const looped of list) {}
JS;
    $scope = new JsScope($code);

    expect($scope->constant('ONE'))->toBe("'/one'");
    expect($scope->constant('twice'))->toBeNull();
    expect($scope->constant('shadowed'))->toBeNull();
    expect($scope->constant('looped'))->toBeNull();
});
