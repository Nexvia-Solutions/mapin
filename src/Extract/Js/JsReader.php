<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

/**
 * The few pieces of JavaScript syntax JsExtractor needs to read a call's arguments without a parser:
 * where a string, a template literal, a regex literal or a comment ends, and where an expression
 * splits at the top level (outside every bracket, string and template). Nothing here builds a tree;
 * every method answers one question about one stretch of text and gives up (null) when the text is
 * not what it expects, so a misread costs one call, never the rest of the file.
 */
final class JsReader
{
    /** A call's arguments longer than this are not read: no URL expression is that long. */
    private const MAX_CALL_LENGTH = 50000;

    /**
     * The arguments of the call whose `(` is at `$open`, each as its trimmed text and the offset it
     * starts at; null when the closing `)` is not found.
     *
     * @return array<int, array{0: string, 1: int}>|null
     */
    public static function arguments(string $s, int $open): ?array
    {
        $n = min(strlen($s), $open + self::MAX_CALL_LENGTH);
        $args = [];
        $start = $open + 1;
        $depth = 0;
        for ($i = $open + 1; $i < $n;) {
            $skip = self::skip($s, $i);
            if ($skip !== null) {
                $i = $skip;

                continue;
            }
            $c = $s[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    if ($c !== ')') {
                        return null;
                    }
                    $last = self::withoutComments(substr($s, $start, $i - $start));
                    if ($last !== '') {
                        $args[] = [$last, $start];
                    }

                    return $args;
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $args[] = [self::withoutComments(substr($s, $start, $i - $start)), $start];
                $start = $i + 1;
            }
            $i++;
        }

        return null;
    }

    /**
     * The expression that starts at `$from` (a declaration's initialiser): up to the first `;` or `,`
     * outside every bracket, or a line break that does not continue it (the next line opening with
     * an operator, as a ternary split across lines does).
     */
    public static function expressionAt(string $s, int $from): string
    {
        $n = min(strlen($s), $from + self::MAX_CALL_LENGTH);
        $depth = 0;
        for ($i = $from; $i < $n;) {
            $skip = self::skip($s, $i);
            if ($skip !== null) {
                $i = $skip;

                continue;
            }
            $c = $s[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0 && ($c === ';' || $c === ',')) {
                break;
            } elseif ($depth === 0 && $c === "\n" && ! self::continuesOnNextLine($s, $from, $i)) {
                break;
            }
            $i++;
        }

        return self::withoutComments(substr($s, $from, $i - $from));
    }

    /** `$code` with every comment taken out, and trimmed. */
    public static function withoutComments(string $code): string
    {
        if (! str_contains($code, '/')) {
            return trim($code);
        }
        $out = '';
        $n = strlen($code);
        for ($i = 0; $i < $n;) {
            $skip = self::skip($code, $i);
            if ($skip === null) {
                $out .= $code[$i];
                $i++;

                continue;
            }
            $isComment = $code[$i] === '/' && in_array($code[$i + 1] ?? '', ['/', '*'], true);
            $out .= $isComment ? ' ' : substr($code, $i, $skip - $i);
            $i = $skip;
        }

        return trim($out);
    }

    /**
     * `$expr` split at each top-level occurrence of the one-character operator `$op`.
     *
     * @return string[]
     */
    public static function splitTopLevel(string $expr, string $op): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        $n = strlen($expr);
        for ($i = 0; $i < $n;) {
            $skip = self::skip($expr, $i);
            if ($skip !== null) {
                $i = $skip;

                continue;
            }
            $c = $expr[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === $op && $depth === 0 && ! self::partOfLongerOperator($expr, $i, $op)) {
                $parts[] = trim(substr($expr, $start, $i - $start));
                $start = $i + 1;
            }
            $i++;
        }
        $parts[] = trim(substr($expr, $start));

        return $parts;
    }

    /**
     * `cond ? a : b` at the top level of `$expr`, as its three parts; null for anything else. A
     * nested ternary inside either branch stays inside that branch's text.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function ternary(string $expr): ?array
    {
        $depth = 0;
        $question = null;
        $pending = 0;
        $n = strlen($expr);
        for ($i = 0; $i < $n;) {
            $skip = self::skip($expr, $i);
            if ($skip !== null) {
                $i = $skip;

                continue;
            }
            $c = $expr[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($depth === 0 && $c === '?' && ! self::partOfLongerOperator($expr, $i, '?')) {
                if ($question === null) {
                    $question = $i;
                } else {
                    $pending++;
                }
            } elseif ($depth === 0 && $c === ':' && $question !== null) {
                if ($pending > 0) {
                    $pending--;
                } else {
                    return [
                        trim(substr($expr, 0, $question)),
                        trim(substr($expr, $question + 1, $i - $question - 1)),
                        trim(substr($expr, $i + 1)),
                    ];
                }
            }
            $i++;
        }

        return null;
    }

    /**
     * The properties of an object literal (`{ url: '/x', method }`), name to value text. A shorthand
     * property's value is its own name; a spread, a computed key or a method is left out.
     *
     * @return array<string, string>|null null when `$expr` is not an object literal
     */
    public static function objectProperties(string $expr): ?array
    {
        $expr = trim($expr);
        if (! str_starts_with($expr, '{') || ! str_ends_with($expr, '}')) {
            return null;
        }
        $props = [];
        foreach (self::splitTopLevel(substr($expr, 1, -1), ',') as $part) {
            if (preg_match('/^(?:([A-Za-z_$][\w$]*)|([\'"])([^\'"]*)\2)\s*:(.*)$/s', $part, $m) === 1) {
                $props[$m[1] !== '' ? $m[1] : $m[3]] = trim($m[4]);
            } elseif (preg_match('/^[A-Za-z_$][\w$]*$/', $part) === 1) {
                $props[$part] = $part;
            }
        }

        return $props;
    }

    /**
     * A template literal (`$tpl` starts and ends with a backtick) as its pieces in order: literal
     * text, and the source of each `${...}`.
     *
     * @return array<int, array{0: 'text'|'expr', 1: string}>|null
     */
    public static function templateParts(string $tpl): ?array
    {
        $n = strlen($tpl);
        if ($n < 2 || $tpl[0] !== '`' || $tpl[$n - 1] !== '`') {
            return null;
        }
        $parts = [];
        $text = '';
        for ($i = 1; $i < $n - 1;) {
            $c = $tpl[$i];
            if ($c === '\\' && $i + 1 < $n - 1) {
                $text .= $tpl[$i + 1];
                $i += 2;

                continue;
            }
            if ($c === '`') {
                return null;
            }
            if ($c === '$' && ($tpl[$i + 1] ?? '') === '{') {
                $end = self::skipCode($tpl, $i + 2, '}');
                if ($end === null || $end > $n - 1) {
                    return null;
                }
                if ($text !== '') {
                    $parts[] = ['text', $text];
                    $text = '';
                }
                $parts[] = ['expr', trim(substr($tpl, $i + 2, $end - $i - 3))];
                $i = $end;

                continue;
            }
            $text .= $c;
            $i++;
        }
        if ($text !== '') {
            $parts[] = ['text', $text];
        }

        return $parts;
    }

    /** The value of a plain string literal (`'...'`, `"..."`, or a template literal with no `${}`); null for anything else. */
    public static function stringValue(string $expr): ?string
    {
        $expr = trim($expr);
        $n = strlen($expr);
        if ($n < 2) {
            return null;
        }
        $q = $expr[0];
        if (($q !== '\'' && $q !== '"' && $q !== '`') || $expr[$n - 1] !== $q || self::skip($expr, 0) !== $n) {
            return null;
        }
        if ($q === '`') {
            $parts = self::templateParts($expr);
            if ($parts === null || count($parts) > 1 || ($parts !== [] && $parts[0][0] !== 'text')) {
                return null;
            }

            return $parts[0][1] ?? '';
        }

        return (string) preg_replace('/\\\\(.)/s', '$1', substr($expr, 1, -1));
    }

    /**
     * If a string, a template literal, a regex literal or a comment starts at `$i`, the offset just
     * past it; null otherwise.
     */
    public static function skip(string $s, int $i): ?int
    {
        $c = $s[$i];
        $next = $s[$i + 1] ?? '';
        if ($c === '\'' || $c === '"') {
            return self::skipQuoted($s, $i);
        }
        if ($c === '`') {
            return self::skipTemplate($s, $i);
        }
        if ($c === '/' && $next === '/') {
            $end = strpos($s, "\n", $i);

            return $end === false ? strlen($s) : $end;
        }
        if ($c === '/' && $next === '*') {
            $end = strpos($s, '*/', $i + 2);

            return $end === false ? strlen($s) : $end + 2;
        }
        if ($c === '/' && self::startsRegex($s, $i)) {
            return self::skipRegex($s, $i);
        }

        return null;
    }

    private static function skipQuoted(string $s, int $i): int
    {
        $q = $s[$i];
        $n = strlen($s);
        for ($j = $i + 1; $j < $n; $j++) {
            $c = $s[$j];
            if ($c === '\\') {
                $j++;
            } elseif ($c === $q) {
                return $j + 1;
            } elseif ($c === "\n") {
                // A quote that never closes on its own line is not a string (an apostrophe in JSX
                // text, say): stopping here keeps the misread to this one line.
                return $j;
            }
        }

        return $n;
    }

    private static function skipTemplate(string $s, int $i): int
    {
        $n = strlen($s);
        for ($j = $i + 1; $j < $n; $j++) {
            $c = $s[$j];
            if ($c === '\\') {
                $j++;
            } elseif ($c === '`') {
                return $j + 1;
            } elseif ($c === '$' && ($s[$j + 1] ?? '') === '{') {
                $end = self::skipCode($s, $j + 2, '}');
                if ($end === null) {
                    return $n;
                }
                $j = $end - 1;
            }
        }

        return $n;
    }

    /** Offset just past the `$close` that ends the code starting at `$i` (inside a `${`), or null. */
    private static function skipCode(string $s, int $i, string $close): ?int
    {
        $n = strlen($s);
        $depth = 0;
        while ($i < $n) {
            $skip = self::skip($s, $i);
            if ($skip !== null) {
                $i = $skip;

                continue;
            }
            $c = $s[$i];
            if ($c === '{' || $c === '(' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ')' || $c === ']') {
                if ($depth === 0) {
                    return $c === $close ? $i + 1 : null;
                }
                $depth--;
            }
            $i++;
        }

        return null;
    }

    /** A `/` starts a regex literal where an operand is expected: after an operator, an opening bracket, or a keyword like `return`. */
    private static function startsRegex(string $s, int $i): bool
    {
        $j = $i - 1;
        while ($j >= 0 && ctype_space($s[$j])) {
            $j--;
        }
        if ($j < 0) {
            return true;
        }
        if (str_contains('(,=:[!&|?{};+-*%<>~^', $s[$j])) {
            return true;
        }
        if (preg_match('/(?:^|[^\w$])(?:return|typeof|case|in|of|void|delete|throw|new|else|do|yield|await)$/', substr($s, max(0, $j - 10), $j - max(0, $j - 10) + 1)) === 1) {
            return true;
        }

        return false;
    }

    private static function skipRegex(string $s, int $i): int
    {
        $n = strlen($s);
        $inClass = false;
        for ($j = $i + 1; $j < $n; $j++) {
            $c = $s[$j];
            if ($c === '\\') {
                $j++;
            } elseif ($c === "\n") {
                // Not a regex after all (a division the look-behind misjudged): read on as code.
                return $i + 1;
            } elseif ($c === '[') {
                $inClass = true;
            } elseif ($c === ']') {
                $inClass = false;
            } elseif ($c === '/' && ! $inClass) {
                $j++;
                while ($j < $n && (ctype_alpha($s[$j]))) {
                    $j++;
                }

                return $j;
            }
        }

        return $n;
    }

    /** `?.`, `??`, `=>`, `+=`, `++` and the like are not the single-character operator being split on. */
    private static function partOfLongerOperator(string $s, int $i, string $op): bool
    {
        $prev = $s[$i - 1] ?? '';
        $next = $s[$i + 1] ?? '';
        if ($op === '?') {
            return $next === '.' || $next === '?' || $prev === '?';
        }
        if ($op === '+') {
            return $next === '+' || $next === '=' || $prev === '+';
        }

        return false;
    }

    /** A declaration split across lines (`const url = id\n  ? a\n  : b`) goes on when either side of the break is an operator. */
    private static function continuesOnNextLine(string $s, int $from, int $newline): bool
    {
        $before = rtrim(substr($s, $from, $newline - $from));
        if ($before === '') {
            return true;
        }
        if (preg_match('/\G\s*(\S)/', $s, $m, 0, $newline + 1) !== 1) {
            return false;
        }

        return str_contains('=?:+-*/|&(,.', $before[strlen($before) - 1])
            || str_contains('?:+|&.', $m[1]);
    }
}
