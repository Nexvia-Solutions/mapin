<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

/**
 * Turns the source of a Blade template into plain markup a tag reader can walk, without running or
 * compiling anything. Blade constructs are replaced, never evaluated:
 *
 * - `{{ __('key') }}`, `@lang('key')` and string literals become text; a translation key is kept
 *   as a mark so it can be looked up later, in any language (see Text).
 * - `{{ route('name') }}` and `{{ url('/path') }}` become marks that say where a link goes.
 * - Any other `{{ expression }}` becomes a mark naming the variable it reads.
 * - `@include` and its siblings are replaced by the masked text of the included view, wrapped in
 *   view markers, so a field keeps the tab or card that contained the include. A data array of
 *   literals (`['name' => 'qty']`) is bound to the variables the included view echoes.
 * - Loops become loop markers; every other directive is dropped and its body is kept, so both
 *   branches of an `@if` are read.
 *
 * It does not compile the template on purpose: the compiled PHP of `<x-input name="a">` has lost the
 * attributes, and a translation call keeps its key only until it is wrapped in `e()`. Newlines are
 * kept wherever something is replaced, so a line number counted in the output is the template's.
 */
final class BladeMasker
{
    private const MAX_DEPTH = 6;

    /** Directives dropped with their arguments when they are only structure. */
    private const STRIPPED = [
        'if', 'elseif', 'else', 'endif', 'unless', 'endunless', 'isset', 'endisset', 'empty', 'endempty',
        'auth', 'endauth', 'guest', 'endguest', 'can', 'cannot', 'canany', 'endcan', 'endcannot', 'endcanany',
        'section', 'endsection', 'show', 'stop', 'append', 'overwrite', 'push', 'prepend', 'pushonce', 'prependonce',
        'endpush', 'endprepend', 'endpushonce', 'endprependonce', 'once', 'endonce', 'stack', 'yield', 'extends',
        'csrf', 'switch', 'case', 'default', 'break', 'continue', 'endswitch', 'production', 'endproduction',
        'env', 'endenv', 'hassection', 'sectionmissing', 'props', 'aware', 'json', 'class', 'style', 'checked',
        'selected', 'disabled', 'readonly', 'inject', 'use', 'endslot', 'component', 'endcomponent', 'livewire',
        'vite', 'viteReactRefresh', 'dd', 'dump', 'parent', 'slot', 'lang', 'choice', 'hasrole', 'endhasrole',
    ];

    /** Attributes a `{{ cond ? 'attr' : '' }}` inside a tag is read as switching on. */
    private const CONDITIONAL_ATTRIBUTES = ['required'];

    /** @var array<string, array{kind:string, detail:string}> */
    private array $notes = [];

    /** @param \Closure(string):?string $loadView the source of a view by its dotted name, null when it cannot be read */
    public function __construct(private readonly \Closure $loadView) {}

    /**
     * What the masker could not follow while masking the last template: a dynamic include, a view
     * it could not read. Honest about the gap: the screen has more than what was read.
     *
     * @return array<int, array{kind:string, detail:string}>
     */
    public function notes(): array
    {
        ksort($this->notes);

        return array_values($this->notes);
    }

    /**
     * The text of a bound component attribute (`:label="__('a.b')"`), marks kept, or null when the
     * expression is anything more than literals, translations and variables.
     */
    public function literalOf(string $expr): ?string
    {
        $pieces = $this->pieces(trim($expr), []);

        return $pieces === null ? null : implode('', $pieces);
    }

    public function mask(string $viewName, string $source): string
    {
        $this->notes = [];

        return $this->maskSource($source, [], [$viewName], 0);
    }

    /**
     * @param  array<string,string>  $bindings
     * @param  string[]  $stack
     */
    private function maskSource(string $src, array $bindings, array $stack, int $depth): string
    {
        $out = '';
        $pos = 0;
        $re = '/\{\{--|\{!!|\{\{|<\?(?:php|=)?|(?<![\w@])@(@?[A-Za-z_]\w*(?:::\w+)?)/';

        while (preg_match($re, $src, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $start = (int) $m[0][1];
            $token = $m[0][0];
            $out .= substr($src, $pos, $start - $pos);
            $pos = $start + strlen($token);

            if ($token === '{{--') {
                $end = strpos($src, '--}}', $pos);
                $end = $end === false ? strlen($src) : $end + 4;
                $out .= $this->newlines(substr($src, $pos, $end - $pos));
                $pos = $end;

                continue;
            }
            if ($token === '{!!' || $token === '{{') {
                $close = $token === '{!!' ? '!!}' : '}}';
                $end = strpos($src, $close, $pos);
                $expr = substr($src, $pos, ($end === false ? strlen($src) : $end) - $pos);
                $out .= $this->echoed($expr, $bindings).$this->newlines($expr);
                $pos = $end === false ? strlen($src) : $end + strlen($close);

                continue;
            }
            if (str_starts_with($token, '<?')) {
                $end = strpos($src, '?>', $pos);
                $end = $end === false ? strlen($src) : $end + 2;
                $out .= $this->newlines(substr($src, $pos, $end - $pos));
                $pos = $end;

                continue;
            }

            // A directive.
            $name = $m[1][0];
            if (str_starts_with($name, '@')) {
                $out .= '@'.substr($name, 1);

                continue;
            }
            $lower = strtolower($name);
            $args = null;
            $afterName = $pos;
            if (preg_match('/\G[ \t]*\(/', $src, $pm, 0, $pos) === 1) {
                $open = $pos + strlen($pm[0]) - 1;
                $close = $this->closingParen($src, $open);
                if ($close !== null) {
                    $args = substr($src, $open + 1, $close - $open - 1);
                    $pos = $close + 1;
                }
            }
            $consumed = substr($src, $afterName, $pos - $afterName);

            switch ($lower) {
                case 'php':
                    if ($args === null) {
                        $end = stripos($src, '@endphp', $pos);
                        $end = $end === false ? strlen($src) : $end + 7;
                        $out .= $this->newlines(substr($src, $pos, $end - $pos));
                        $pos = $end;
                    }
                    $out .= $this->newlines($consumed);

                    break;
                case 'verbatim':
                    $end = stripos($src, '@endverbatim', $pos);
                    $body = substr($src, $pos, ($end === false ? strlen($src) : $end) - $pos);
                    $out .= $body;
                    $pos = $end === false ? strlen($src) : $end + 12;

                    break;
                case 'error':
                    $end = stripos($src, '@enderror', $pos);
                    $out .= $this->newlines(substr($src, $pos, ($end === false ? strlen($src) : $end) - $pos));
                    $pos = $end === false ? strlen($src) : $end + 9;

                    break;
                case 'include':
                case 'includeif':
                case 'includewhen':
                case 'includeunless':
                case 'includefirst':
                case 'each':
                    $out .= $this->include($lower, (string) $args, $bindings, $stack, $depth).$this->newlines($consumed);

                    break;
                case 'method':
                    $verb = $this->literal(trim((string) $args));
                    $out .= $verb !== null ? '<input type="hidden" name="_method" value="'.htmlspecialchars($verb, ENT_QUOTES).'">' : '';
                    $out .= $this->newlines($consumed);

                    break;
                case 'lang':
                    $key = $this->literal(trim((string) $this->splitArgs((string) $args)[0]));
                    $out .= ($key !== null ? Text::translation($key) : '').$this->newlines($consumed);

                    break;
                case 'foreach':
                case 'for':
                case 'forelse':
                case 'while':
                    $out .= '<!--mapin:loop-->'.$this->newlines($consumed);

                    break;
                case 'endforeach':
                case 'endfor':
                case 'endforelse':
                case 'endwhile':
                    $out .= '<!--mapin:endloop-->';

                    break;
                case 'required':
                    $out .= ' data-mapin-dyn-required '.$this->newlines($consumed);

                    break;
                default:
                    if ($args !== null || in_array($lower, array_map('strtolower', self::STRIPPED), true)) {
                        $out .= $this->newlines($consumed);
                    } else {
                        // Not a directive Mapin knows and nothing after it: `@click`, `@media`, a handle.
                        $out .= '@'.$name.$consumed;
                    }
            }
        }

        return $out.substr($src, $pos);
    }

    /**
     * @param  array<string,string>  $bindings
     * @param  string[]  $stack
     */
    private function include(string $directive, string $args, array $bindings, array $stack, int $depth): string
    {
        $parts = $this->splitArgs($args);
        $loop = false;
        $dataIndex = 1;
        $candidates = [];

        switch ($directive) {
            case 'includewhen':
            case 'includeunless':
                $candidates[] = $parts[1] ?? '';
                $dataIndex = 2;

                break;
            case 'includefirst':
                preg_match_all('/([\'"])(.*?)\1/s', $parts[0] ?? '', $all);
                $candidates = $all[2];
                if ($candidates === []) {
                    $this->note('include', 'a dynamic list of views');

                    return '';
                }
                $candidates = array_map(static fn (string $v): string => "'".$v."'", $candidates);

                break;
            case 'each':
                $candidates[] = $parts[0] ?? '';
                $loop = true;

                break;
            default:
                $candidates[] = $parts[0] ?? '';
        }

        $view = null;
        $source = '';
        foreach ($candidates as $candidate) {
            $name = $this->literal(trim($candidate));
            if ($name === null) {
                $this->note('include', 'the view name is computed at runtime ('.$this->shorten(trim($candidate)).')');

                return '';
            }
            if (in_array($name, $stack, true) || $depth >= self::MAX_DEPTH) {
                $this->note('include', "{$name} was not followed again (a loop or too deep)");

                return '';
            }
            $source = ($this->loadView)($name);
            if ($source !== null) {
                $view = $name;

                break;
            }
            $this->note('include', "the view {$name} could not be read");
        }
        if ($view === null) {
            return '';
        }

        $child = $directive === 'each' ? [] : $this->bindingsFrom($parts[$dataIndex] ?? '', $bindings);
        $masked = $this->maskSource($source, $child, [...$stack, $view], $depth + 1);

        return ($loop ? '<!--mapin:loop-->' : '').'<!--mapin:view:'.$view.'-->'.$masked.'<!--mapin:endview-->'.($loop ? '<!--mapin:endloop-->' : '');
    }

    /**
     * The literal values of `['name' => 'qty', 'step' => 1]`, plus any `'key' => $var` where `$var`
     * is itself bound: what an included view will see when it echoes `{{ $name }}`.
     *
     * @param  array<string,string>  $outer
     * @return array<string,string>
     */
    private function bindingsFrom(string $array, array $outer): array
    {
        $bound = [];
        if (preg_match_all('/([\'"])(\w+)\1\s*=>\s*(?:([\'"])(.*?)\3|(-?\d+(?:\.\d+)?|true|false|null)|\$(\w+)\s*(?=[,\]]|$))/s', $array, $all, PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($all as $m) {
            if (($m[4] ?? '') !== '' || ($m[3] ?? '') !== '') {
                $bound[$m[2]] = $m[4] ?? '';
            } elseif (($m[5] ?? '') !== '') {
                $bound[$m[2]] = $m[5];
            } elseif (($m[6] ?? '') !== '' && isset($outer[$m[6]])) {
                $bound[$m[2]] = $outer[$m[6]];
            }
        }

        return $bound;
    }

    /** @param array<string,string> $bindings */
    private function echoed(string $expr, array $bindings): string
    {
        $expr = trim(rtrim(trim($expr), ';'));
        if ($expr === '') {
            return '';
        }

        $pieces = $this->pieces($expr, $bindings);
        if ($pieces !== null) {
            return implode('', $pieces);
        }

        foreach (self::CONDITIONAL_ATTRIBUTES as $attribute) {
            if (preg_match('/[\'"]'.$attribute.'[\'"]/i', $expr) === 1) {
                return ' data-mapin-dyn-'.$attribute.' ';
            }
        }

        return preg_match('/\$(\w+)((?:\s*\??->\s*\w+)*)/', $expr, $m) === 1
            ? Text::variable($this->lastName($m[1], $m[2]))
            : Text::variable('…');
    }

    /**
     * An expression made only of literals, translation calls, `route()`, `url()` and variables,
     * joined by `.`, as a list of output pieces; null for anything else (a ternary, a method call).
     *
     * @param  array<string,string>  $bindings
     * @return string[]|null
     */
    private function pieces(string $expr, array $bindings): ?array
    {
        // `$edit ? 'Save changes' : 'Create'`: which branch shows is a runtime fact, so both are
        // kept, "Save changes / Create", the same reading as an @if with an @else.
        $ternary = $this->splitTernary($expr);
        if ($ternary !== null) {
            $then = $this->pieces($ternary[0], $bindings);
            $else = $this->pieces($ternary[1], $bindings);
            if ($then === null || $else === null || implode('', $then) === '' || implode('', $else) === '') {
                return null;
            }

            return [implode('', $then).' / '.implode('', $else)];
        }

        $i = 0;
        $n = strlen($expr);
        $out = [];

        while (true) {
            while ($i < $n && ctype_space($expr[$i])) {
                $i++;
            }
            if ($i >= $n) {
                return null;
            }

            $piece = null;
            $c = $expr[$i];
            if ($c === '"' || $c === "'") {
                $end = $this->closingQuote($expr, $i);
                if ($end === null) {
                    return null;
                }
                $piece = htmlspecialchars(stripcslashes(substr($expr, $i + 1, $end - $i - 1)), ENT_QUOTES);
                $i = $end + 1;
            } elseif (preg_match('/\G(__|trans|Lang::get|route|url)\s*\(/', $expr, $m, 0, $i) === 1) {
                $open = $i + strlen($m[0]) - 1;
                $close = $this->closingParen($expr, $open);
                if ($close === null) {
                    return null;
                }
                $first = $this->literal(trim($this->splitArgs(substr($expr, $open + 1, $close - $open - 1))[0] ?? ''));
                if ($first === null) {
                    return null;
                }
                $piece = match ($m[1]) {
                    'route' => Text::route($first),
                    'url' => Text::url($first),
                    default => Text::translation($first),
                };
                $i = $close + 1;
            } elseif (preg_match('/\G\$(\w+)((?:\s*\??->\s*\w+|\[[^\]]*\])*)/', $expr, $m, 0, $i) === 1) {
                $bound = $m[2] === '' ? ($bindings[$m[1]] ?? null) : null;
                $name = $this->lastName($m[1], $m[2]);
                $i += strlen($m[0]);
                while ($i < $n && ctype_space($expr[$i])) {
                    $i++;
                }
                // `$label ?? 'Default'`: the default is what a screen shows when nothing is passed.
                if (substr($expr, $i, 2) === '??') {
                    $rest = $this->pieces(substr($expr, $i + 2), $bindings);
                    if ($rest === null) {
                        return null;
                    }
                    $out[] = $bound !== null ? htmlspecialchars($bound, ENT_QUOTES) : implode('', $rest);

                    return [implode('', $out)];
                }
                $piece = $bound !== null ? htmlspecialchars($bound, ENT_QUOTES) : Text::variable($name);
            } else {
                return null;
            }
            $out[] = $piece;

            while ($i < $n && ctype_space($expr[$i])) {
                $i++;
            }
            if ($i >= $n) {
                return $out;
            }
            if ($expr[$i] !== '.') {
                return null;
            }
            $i++;
        }
    }

    private function lastName(string $var, string $chain): string
    {
        if (preg_match_all('/\w+/', $chain, $all) > 0 && $all[0] !== []) {
            return end($all[0]);
        }

        return $var;
    }

    /** The text of a quoted string literal, or null when the argument is anything else. */
    private function literal(string $arg): ?string
    {
        if (preg_match('/^([\'"])(.*)\1$/s', $arg, $m) === 1 && ! str_contains($m[2], $m[1])) {
            return stripcslashes($m[2]);
        }

        return null;
    }

    /** @return string[] top-level comma-separated arguments */
    private function splitArgs(string $args): array
    {
        $parts = [];
        $depth = 0;
        $quote = null;
        $buffer = '';
        $n = strlen($args);
        for ($i = 0; $i < $n; $i++) {
            $c = $args[$i];
            if ($quote !== null) {
                $buffer .= $c;
                if ($c === '\\' && $i + 1 < $n) {
                    $buffer .= $args[++$i];
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $buffer;
                $buffer = '';

                continue;
            }
            $buffer .= $c;
        }
        $parts[] = $buffer;

        return $parts;
    }

    /** The position of the `)` that closes the `(` at `$open`, quotes respected. */
    private function closingParen(string $src, int $open): ?int
    {
        $depth = 0;
        $quote = null;
        $n = strlen($src);
        for ($i = $open; $i < $n; $i++) {
            $c = $src[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function closingQuote(string $src, int $open): ?int
    {
        $quote = $src[$open];
        $n = strlen($src);
        for ($i = $open + 1; $i < $n; $i++) {
            if ($src[$i] === '\\') {
                $i++;
            } elseif ($src[$i] === $quote) {
                return $i;
            }
        }

        return null;
    }

    /** @return array{0:string,1:string}|null the two branches of a top-level `cond ? a : b` */
    private function splitTernary(string $expr): ?array
    {
        $depth = 0;
        $q = null;
        $mark = null;
        $nested = 0;
        for ($i = 0, $n = strlen($expr); $i < $n; $i++) {
            $c = $expr[$i];
            if ($q !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $q) {
                    $q = null;
                }

                continue;
            }
            if ($c === '"' || $c === "'") {
                $q = $c;
            } elseif ($c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === ')' || $c === ']') {
                $depth--;
            } elseif ($depth === 0 && $c === '?' && ($expr[$i + 1] ?? '') !== '?' && ($expr[$i - 1] ?? '') !== '?' && ($expr[$i + 1] ?? '') !== '-') {
                if ($mark === null) {
                    $mark = $i;
                } else {
                    $nested++;
                }
            } elseif ($depth === 0 && $c === ':' && $mark !== null && ($expr[$i + 1] ?? '') !== ':' && ($expr[$i - 1] ?? '') !== ':') {
                if ($nested > 0) {
                    $nested--;

                    continue;
                }

                return [trim(substr($expr, $mark + 1, $i - $mark - 1)), trim(substr($expr, $i + 1))];
            }
        }

        return null;
    }

    private function newlines(string $text): string
    {
        return str_repeat("\n", substr_count($text, "\n"));
    }

    private function note(string $kind, string $detail): void
    {
        $this->notes[$kind.'|'.$detail] = ['kind' => $kind, 'detail' => $detail];
    }

    private function shorten(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57).'...' : $text;
    }
}
