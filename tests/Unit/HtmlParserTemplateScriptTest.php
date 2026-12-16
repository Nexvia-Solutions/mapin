<?php

declare(strict_types=1);

use Mapin\Functional\Surface\HtmlNode;
use Mapin\Functional\Surface\HtmlParser;

/** @return string[] the name of every input the parser sees */
function inputNamesIn(string $markup): array
{
    $names = [];
    foreach ((new HtmlParser)->parse($markup, 'p')->descendants() as $node) {
        if ($node instanceof HtmlNode && $node->tag === 'input') {
            $names[] = (string) $node->attr('name');
        }
    }

    return $names;
}

it('reads a script that holds a template as markup', function (string $type) {
    expect(inputNamesIn('<script type="'.$type.'" id="t"><label for="a">A</label><input id="a" name="inside"></script><input name="after">'))
        ->toBe(['inside', 'after']);
})->with([
    'text/x-template', 'text/html', 'text/template', 'text/ng-template', 'text/x-handlebars-template',
    'text/x-handlebars', 'text/x-mustache', 'text/x-jquery-tmpl', 'TEXT/X-Template', 'text/html; charset=utf-8',
]);

it('still skips a script the browser runs or that holds data', function (?string $type) {
    $open = $type === null ? '<script>' : '<script type="'.$type.'">';

    expect(inputNamesIn($open.'var s = "<input name=\'code\'>"; if (a < b) {}</script><input name="after">'))->toBe(['after']);
})->with([null, 'text/javascript', 'module', 'application/json', 'application/ld+json', 'importmap', 'text/babel']);

it('keeps the line numbers of what comes after a template script', function () {
    $tree = (new HtmlParser)->parse("<script type=\"text/x-template\">\n<input name=\"a\">\n</script>\n<input name=\"b\">", 'p');
    $lines = [];
    foreach ($tree->descendants() as $node) {
        if ($node->tag === 'input') {
            $lines[(string) $node->attr('name')] = $node->line;
        }
    }

    expect($lines)->toBe(['a' => 2, 'b' => 4]);
});
