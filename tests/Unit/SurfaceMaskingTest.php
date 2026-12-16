<?php

declare(strict_types=1);

use Mapin\Functional\Surface\BladeMasker;
use Mapin\Functional\Surface\HtmlNode;
use Mapin\Functional\Surface\HtmlParser;
use Mapin\Functional\Surface\Text;

/** @param array<string,string> $views */
function masker(array $views = []): BladeMasker
{
    return new BladeMasker(static fn (string $name): ?string => $views[$name] ?? null);
}

it('turns echoes into text, translation marks and variable marks without evaluating anything', function () {
    $out = masker()->mask('p', "{{ 'Name' }}|{{ __('a.b') }}|{{ \$user->full_name }}|{{ __('a.c') . ': ' }}|{{-- gone --}}|{!! \$raw !!}");

    expect($out)->toContain("\x02t:a.b\x03")->toContain("\x02v:full_name\x03")->not->toContain('gone')
        ->and(Text::render($out, null)['text'])->toBe('Name|a.b|{full_name}|a.c: ||{raw}');
});

it('keeps the template line numbers by keeping every newline it replaces', function () {
    $out = masker()->mask('p', "a\n{{-- two\nlines --}}\n@php\n\$x = 1;\n@endphp\nb");

    expect(substr_count($out, "\n"))->toBe(6);
});

it('does not touch an at sign that is not a directive', function () {
    $out = masker()->mask('p', '<a @click="go()" href="mailto:me@example.com">@media</a>');

    expect($out)->toContain('@click="go()"')->toContain('me@example.com')->toContain('@media');
});

it('follows an include, binds the literals it passes and notes what it cannot follow', function () {
    $m = masker(['inc' => '<input name="{{ $name }}" placeholder="{{ $hint ?? \'none\' }}">']);
    $out = $m->mask('p', "@include('inc', ['name' => 'qty', 'hint' => 'How many'])@include('inc', ['name' => 'other'])@include(\$dynamic)@include('missing')");

    expect($out)->toContain('name="qty"')->toContain('placeholder="How many"')->toContain('name="other"')->toContain('placeholder="none"')
        ->and($m->notes())->toBe([
            ['kind' => 'include', 'detail' => 'the view missing could not be read'],
            ['kind' => 'include', 'detail' => 'the view name is computed at runtime ($dynamic)'],
        ]);
});

it('does not follow an include that includes itself', function () {
    $m = masker(['loop' => '<i>x</i>@include(\'loop\')']);
    $m->mask('p', "@include('loop')");

    expect($m->notes())->toBe([['kind' => 'include', 'detail' => 'loop was not followed again (a loop or too deep)']]);
});

it('reads a bound component attribute only when it is a literal, a translation or a variable', function () {
    $m = masker();

    expect($m->literalOf("__('a.b')"))->toBe("\x02t:a.b\x03")
        ->and($m->literalOf("'Plain'"))->toBe('Plain')
        ->and($m->literalOf('$x ? 1 : 2'))->toBeNull();
});

it('parses tags, components, attributes with a greater-than inside, and skips scripts', function () {
    $tree = (new HtmlParser)->parse('<x-form.control name="a" :label="b > c" required /><div class="x y"><input name=q><script>if (a < b) { "<input name=z>" }</script></div>', 'p');
    $root = $tree->elements();

    expect($root[0]->tag)->toBe('x-form.control')->and($root[0]->attr(':label'))->toBe('b > c')->and($root[0]->has('required'))->toBeTrue()
        ->and($root[1]->hasClass('y'))->toBeTrue()
        ->and(array_map(static fn (HtmlNode $n): string => $n->tag, $root[1]->elements()))->toBe(['input', 'script']);
});

it('counts a line in the view it was written in, not in the page that included it', function () {
    $m = masker(['inc' => "\n\n<input name=\"inner\">"]);
    $tree = (new HtmlParser)->parse($m->mask('p', "x\ny\n@include('inc')\n<input name=\"after\">"), 'p');
    $inputs = array_values(array_filter(iterator_to_array($tree->descendants(), false), static fn (HtmlNode $n): bool => $n->tag === 'input'));

    expect([$inputs[0]->view, $inputs[0]->line, $inputs[1]->view, $inputs[1]->line])->toBe(['inc', 3, 'p', 4]);
});

it('marks the nodes of a loop and an option that comes from it', function () {
    $tree = (new HtmlParser)->parse((new BladeMasker(static fn () => null))->mask('p', '<select><option value="1">A</option>@foreach($x as $y)<option value="{{ $y }}">B</option>@endforeach</select>'), 'p');
    $options = array_values(array_filter(iterator_to_array($tree->descendants(), false), static fn (HtmlNode $n): bool => $n->tag === 'option'));

    expect($options[0]->loops)->toBe(0)->and($options[1]->loops)->toBe(1);
});

it('keeps both branches of a ternary that holds text', function () {
    $masker = new BladeMasker(fn () => null);
    $out = Text::render($masker->mask('x', "<button>{{ \$edit ? 'Save changes' : 'Create' }}</button>"), null);

    expect($out['text'])->toContain('Save changes / Create');
});
