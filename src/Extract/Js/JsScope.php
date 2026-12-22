<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

/**
 * What one JS file binds that a URL or an HTTP verb can be read from: names declared once with a
 * value and never assigned again (`const PG = '/admin/pos-gastro'`), and names that hold an axios
 * client (`axios` itself, an `axios.create()` of this file, or one imported from a project file).
 *
 * A name is a constant only when nothing else in the file could give it another value: declared
 * once, assigned once, and never a function parameter, a destructured name or a loop variable
 * anywhere in the file. Scope is not tracked, so a name used both ways is simply not read; that
 * costs a call, never a wrong route.
 */
final class JsScope
{
    private const MAX_DEPTH = 4;

    private const VERBS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'];

    /** @var array<string, int> name => offset of its initialiser, read when first asked for */
    private array $constants = [];

    /** @var array<string, string> */
    private array $initialisers = [];

    private readonly string $content;

    /** @var array<string, array{base: ?string}> name => the client, with the `baseURL` it was made with */
    private array $clients = ['axios' => ['base' => null]];

    public function __construct(string $content, ?string $absolutePath = null, ?JsModules $modules = null)
    {
        $this->content = $content;
        $this->readConstants($content);
        foreach (JsModules::createdClients($content) as $name => $open) {
            if (isset($this->constants[$name])) {
                $this->clients[$name] = ['base' => $this->baseOf(JsModules::createOptions($content, $open))];
            }
        }
        if ($absolutePath !== null && $modules !== null) {
            $this->readImportedClients($content, $absolutePath, $modules);
        }
    }

    public function isClient(string $name): bool
    {
        return isset($this->clients[$name]);
    }

    /**
     * The `baseURL` a client of this file was made with, the way axios puts it in front of a
     * relative URL; null when it has none, or none this file spells out.
     */
    public function clientBase(string $name): ?string
    {
        return $this->clients[$name]['base'] ?? null;
    }

    /**
     * The `baseURL` of the options given to `axios.create()`: a string, a constant of this file
     * that holds one, or an environment variable with a string to fall back on
     * (`import.meta.env.VITE_API_BASE || '/api'`), which is the value the code sees wherever the
     * variable is not set. Null for anything else.
     */
    public function baseOf(?string $options): ?string
    {
        $base = $options !== null ? ($this->objectProperties($options)['baseURL'] ?? null) : null;
        $pattern = $base !== null ? $this->pattern($base, 0) : null;

        return $pattern !== null && $pattern[1] === 0 && $pattern[0] !== '' ? $pattern[0] : null;
    }

    /** The initialiser of a name this file binds exactly once, or null. */
    public function constant(string $name): ?string
    {
        if (! isset($this->constants[$name])) {
            return null;
        }

        return $this->initialisers[$name] ??= JsReader::expressionAt($this->content, $this->constants[$name]);
    }

    /**
     * Every URL a call's URL argument can hold, as a path with `{}` for each part only known at
     * runtime, after the client's `baseURL` when it has one. A ternary gives one per branch, tagged with its condition so a verb chosen by the
     * same condition can be paired with it. Null entries are left out: an expression that does not
     * start with a known path (a variable, a property) gives none. One that starts with a bare name
     * this file leaves unbound (`${apiPrefix}/orders`, a parameter) gives the rest of the path with
     * that name as `lead`: the caller's value goes in front of it, so it names no route here.
     *
     * @return array<int, array{url: string, runtime: int, condition: ?string, branch: ?int, lead?: string}>
     */
    public function urls(string $expr, ?string $base = null): array
    {
        $out = [];
        foreach ($this->alternatives($expr) as [$alternative, $condition, $branch]) {
            $pattern = $this->pattern($alternative, 0);
            if ($pattern === null) {
                $lead = $base === null ? $this->afterLeadingName($alternative) : null;
                if ($lead !== null) {
                    $url = self::withoutQuery($lead[1]);
                    if ($url === '' || str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
                        $out[] = ['url' => $url, 'runtime' => min($lead[2], substr_count($url, '{}')), 'condition' => $condition, 'branch' => $branch, 'lead' => $lead[0]];
                    }
                }

                continue;
            }
            $url = self::withoutQuery($pattern[0]);
            // axios puts the client's baseURL in front of any URL that is not absolute.
            if ($base !== null && preg_match('#^([a-z][a-z\d+\-.]*:)?//#i', $url) !== 1) {
                $url = rtrim($base, '/').'/'.ltrim($url, '/');
            }
            // A runtime part of the query string (`?page=${page}`) is not part of the route.
            $runtime = min($pattern[1], substr_count($url, '{}'));
            if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
                continue;
            }
            $out[] = ['url' => $url, 'runtime' => $runtime, 'condition' => $condition, 'branch' => $branch];
        }

        return $out;
    }

    /**
     * `${prefix}/cart` or `prefix + '/cart'`: the bare name the URL starts with, when this file does
     * not bind it to a value (a parameter the caller fills in), and the pattern of the rest.
     *
     * @return ?array{0: string, 1: string, 2: int} the name, the rest of the path, its runtime parts
     */
    private function afterLeadingName(string $expr): ?array
    {
        $expr = self::unwrap($expr);
        if (str_starts_with($expr, '`')) {
            $parts = JsReader::templateParts($expr);
            if ($parts === null || ($parts[0][0] ?? null) !== 'expr') {
                return null;
            }
            $name = trim($parts[0][1]);
            $rest = array_map(static fn (array $p): array => [$p[0] === 'expr', $p[1]], array_slice($parts, 1));
        } elseif (preg_match('/^[A-Za-z_$][\w$]*(?:\s*\??\.\s*[A-Za-z_$][\w$]*)+$/', $expr) === 1) {
            $name = $expr;
            $rest = [];
        } else {
            $operands = JsReader::splitTopLevel($expr, '+');
            if (count($operands) < 2) {
                return null;
            }
            $name = trim(self::unwrap($operands[0]));
            $rest = array_map(static fn (string $o): array => [true, $o], array_slice($operands, 1));
        }
        // A bare name, or a property path of one (`provider.ordersUrl`). Its head may be unbound
        // here or a constant whose value this file reader could not follow
        // (`CHANNELS[kind] || CHANNELS.mail`): a caller, or the screen reader, may know it.
        $path = preg_replace('/\s*\??\.\s*/', '.', $name);
        $segments = explode('.', (string) $path);
        if (count($segments) > 4 || array_filter($segments, static fn (string $s): bool => ! self::isIdentifier($s)) !== []) {
            return null;
        }
        $name = (string) $path;
        if ($rest === []) {
            return [$name, '', 0];
        }
        $pattern = $this->joined($rest, 0);

        return $pattern !== null ? [$name, $pattern[0], $pattern[1]] : null;
    }

    /**
     * The HTTP verb (or verbs, for a ternary) an expression names, upper-cased. An entry's verb is
     * null when the expression is not a known verb.
     *
     * @return array<int, array{verb: ?string, condition: ?string, branch: ?int}>
     */
    public function verbs(string $expr): array
    {
        $out = [];
        foreach ($this->alternatives($expr) as [$alternative, $condition, $branch]) {
            $value = $this->stringOf($alternative, 0);
            $verb = $value !== null ? strtoupper($value) : null;
            $out[] = ['verb' => $verb !== null && in_array($verb, self::VERBS, true) ? $verb : null, 'condition' => $condition, 'branch' => $branch];
        }

        return $out;
    }

    /**
     * The verbs a request body asks Laravel for with `_method` (method spoofing: a POST whose body
     * carries `_method: 'PUT'` reaches the PUT route). Null when the body never mentions `_method`.
     * A ternary gives one entry per branch, a branch without `_method` staying POST; an entry's verb
     * is null when the body mentions `_method` without a literal verb this file spells out.
     *
     * @return array<int, array{verb: ?string, condition: ?string, branch: ?int}>|null
     */
    public function spoofedVerbs(string $body): ?array
    {
        $alternatives = $this->alternatives($body);
        $out = [];
        $mentioned = false;
        foreach ($alternatives as [$alternative, $condition, $branch]) {
            $source = $alternative;
            if (self::isIdentifier(self::unwrap($source))) {
                $source = $this->constant(self::unwrap($source)) ?? $source;
            }
            // `_method` as a name of its own: `payment_method_id` is not a spoofed verb.
            if (preg_match('/(?<![\w$])_method(?![\w$])/', $source) !== 1) {
                $out[] = ['verb' => 'POST', 'condition' => $condition, 'branch' => $branch];

                continue;
            }
            $mentioned = true;
            $verb = null;
            if (preg_match_all('/[\'"]?_method[\'"]?\s*:\s*([\'"`])(\w+)\1/', $source, $m) > 0 && count(array_unique(array_map('strtoupper', $m[2]))) === 1) {
                $verb = strtoupper($m[2][0]);
            }
            $out[] = ['verb' => $verb !== null && in_array($verb, self::VERBS, true) ? $verb : null, 'condition' => $condition, 'branch' => $branch];
        }

        return $mentioned ? $out : null;
    }

    /**
     * An options object's properties (`{ method: 'POST' }`), also when the object is a constant of
     * this file. Null when the expression is not an object this file spells out.
     *
     * @return array<string, string>|null
     */
    public function objectProperties(string $expr): ?array
    {
        $expr = self::unwrap($expr);
        if (self::isIdentifier($expr)) {
            $init = $this->constant($expr);

            return $init !== null ? JsReader::objectProperties(self::unwrap($init)) : null;
        }

        return JsReader::objectProperties($expr);
    }

    /** @return array<int, array{0: string, 1: ?string, 2: ?int}> each alternative's source, the ternary condition it depends on, and which branch (0 then, 1 else) */
    private function alternatives(string $expr): array
    {
        $expr = self::unwrap($expr);
        for ($depth = 0; self::isIdentifier($expr) && $depth < self::MAX_DEPTH; $depth++) {
            $init = $this->constant($expr);
            if ($init === null) {
                break;
            }
            $expr = self::unwrap($init);
        }
        $ternary = JsReader::ternary($expr);
        if ($ternary === null) {
            return [[$expr, null, null]];
        }
        $condition = $this->condition($ternary[0]);

        return [[$ternary[1], $condition, 0], [$ternary[2], $condition, 1]];
    }

    /**
     * A ternary's condition, written so that two spellings of the same test compare equal:
     * `isUpdate` (a constant holding `!!selected`), `!!selected` and `Boolean(selected)` all read
     * as `selected`.
     */
    private function condition(string $expr): string
    {
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            $expr = self::unwrap($expr);
            if (str_starts_with($expr, '!!')) {
                $expr = substr($expr, 2);

                continue;
            }
            if (preg_match('/^Boolean\s*\((.*)\)$/s', $expr, $m) === 1 && self::closesAtEnd(substr($expr, strpos($expr, '(')))) {
                $expr = $m[1];

                continue;
            }
            $init = self::isIdentifier($expr) ? $this->constant($expr) : null;
            if ($init === null) {
                break;
            }
            $expr = $init;
        }

        return (string) preg_replace('/\s+/', ' ', trim($expr));
    }

    /** @return array{0: string, 1: int}|null the value with `{}` for every runtime part, and how many there are */
    private function pattern(string $expr, int $depth): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $expr = self::unwrap($expr);
        $literal = JsReader::stringValue($expr);
        if ($literal !== null) {
            return [$literal, 0];
        }
        if (self::isIdentifier($expr)) {
            $init = $this->constant($expr);

            return $init !== null ? $this->pattern($init, $depth + 1) : null;
        }
        if (str_starts_with($expr, '`')) {
            $parts = JsReader::templateParts($expr);

            return $parts !== null ? $this->joined(array_map(static fn (array $p): array => [$p[0] === 'expr', $p[1]], $parts), $depth) : null;
        }
        $fallback = self::envFallback($expr);
        if ($fallback !== null) {
            return $this->pattern($fallback, $depth + 1);
        }
        $operands = JsReader::splitTopLevel($expr, '+');
        if (count($operands) > 1) {
            return $this->joined(array_map(static fn (string $o): array => [true, $o], $operands), $depth);
        }

        return null;
    }

    /**
     * `import.meta.env.X || '/api'` and `process.env.X ?? '/api'`: the value after the variable,
     * the one the code runs with wherever the variable is not set. Null for any other expression.
     */
    private static function envFallback(string $expr): ?string
    {
        $variable = '(?:import\s*\.\s*meta\s*\.\s*env|process\s*\.\s*env)\s*\??\.\s*[A-Za-z_$][\w$]*';

        return preg_match('/^'.$variable.'\s*(?:\|\||\?\?)\s*(.+)$/s', $expr, $m) === 1 ? trim($m[1]) : null;
    }

    /**
     * Pieces of a template literal or a `+` chain, joined: a known piece is spliced in, an unknown
     * one becomes `{}`. An unknown first piece makes the whole value unknown: nothing says the URL
     * starts with this application's path then.
     *
     * @param  array<int, array{0: bool, 1: string}>  $pieces  [is an expression, source]
     * @return array{0: string, 1: int}|null
     */
    private function joined(array $pieces, int $depth): ?array
    {
        $out = '';
        $runtime = 0;
        foreach ($pieces as $i => [$isExpression, $source]) {
            if (! $isExpression) {
                $out .= $source;

                continue;
            }
            $known = $this->pattern($source, $depth + 1);
            if ($known !== null) {
                $out .= $known[0];
                $runtime += $known[1];

                continue;
            }
            if ($i === 0) {
                return null;
            }
            $out .= '{}';
            $runtime++;
        }

        return [$out, $runtime];
    }

    private function stringOf(string $expr, int $depth): ?string
    {
        $expr = self::unwrap($expr);
        $literal = JsReader::stringValue($expr);
        if ($literal !== null || $depth > self::MAX_DEPTH || ! self::isIdentifier($expr)) {
            return $literal;
        }
        $init = $this->constant($expr);

        return $init !== null ? $this->stringOf($init, $depth + 1) : null;
    }

    private function readConstants(string $content): void
    {
        $declared = [];
        if (preg_match_all('/(?<![\w$.])(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=(?![=>])/', $content, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[1] as $i => [$name]) {
                $declared[$name][] = $m[0][$i][1] + strlen($m[0][$i][0]);
            }
        }
        if ($declared === []) {
            return;
        }
        $assigned = [];
        if (preg_match_all('/(?<![\w$.])([A-Za-z_$][\w$]*)\s*(?:[-+*\/%]|\?\?|\|\||&&)?=(?![=>])/', $content, $a) > 0) {
            foreach ($a[1] as $name) {
                $assigned[$name] = ($assigned[$name] ?? 0) + 1;
            }
        }
        $bound = $this->otherBindings($content);
        foreach ($declared as $name => $offsets) {
            if (count($offsets) !== 1 || ($assigned[$name] ?? 0) !== 1 || isset($bound[$name])) {
                continue;
            }
            $this->constants[$name] = $offsets[0];
        }
    }

    /**
     * Names bound some other way somewhere in the file: function and arrow parameters,
     * destructuring, loop variables, catch clauses and imports.
     *
     * @return array<string, true>
     */
    private function otherBindings(string $content): array
    {
        $lists = [];
        // `name(params) {` is a function or a method, `(params) =>` an arrow; `if (x) {` and the
        // other statements are not, except `catch (e) {`, which binds `e`.
        if (preg_match_all('/(?<![\w$.])(?:(if|for|while|switch|with|catch)|[A-Za-z_$][\w$]*)?\s*\(([^()]*)\)\s*(?:=>|\{)/', $content, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                if ($match[1] === '' || $match[1] === 'catch') {
                    $lists[] = $match[2];
                }
            }
        }
        if (preg_match_all('/(?<![\w$.])([A-Za-z_$][\w$]*)\s*=>/', $content, $m) > 0) {
            $lists = [...$lists, ...$m[1]];
        }
        if (preg_match_all('/(?<![\w$.])(?:const|let|var)\s*([{\[][^=;]*[}\]])\s*=/', $content, $m) > 0) {
            $lists = [...$lists, ...$m[1]];
        }
        if (preg_match_all('/(?<![\w$.])(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s+(?:of|in)\b/', $content, $m) > 0) {
            $lists = [...$lists, ...$m[1]];
        }
        if (preg_match_all('/\bimport\s+([^;\'"]*?)\s+from\b/', $content, $m) > 0) {
            $lists = [...$lists, ...$m[1]];
        }
        $bound = [];
        foreach ($lists as $list) {
            if (preg_match_all('/[A-Za-z_$][\w$]*/', $list, $names) > 0) {
                foreach ($names[0] as $name) {
                    $bound[$name] = true;
                }
            }
        }

        return $bound;
    }

    private function readImportedClients(string $content, string $absolutePath, JsModules $modules): void
    {
        if (preg_match_all('/\bimport\s+(?:([A-Za-z_$][\w$]*)\s*,?\s*)?(?:\{([^}]*)\})?\s*from\s*([\'"])([^\'"]+)\3/', $content, $m, PREG_SET_ORDER) === 0) {
            return;
        }
        foreach ($m as $import) {
            $target = $modules->resolve($absolutePath, $import[4]);
            if ($target === null) {
                continue;
            }
            $default = $import[1] !== '' ? $modules->exportedClient($target, 'default') : null;
            if ($default !== null) {
                $this->clients[$import[1]] = $default;
            }
            foreach (explode(',', $import[2]) as $spec) {
                $named = preg_match('/^\s*([A-Za-z_$][\w$]*)(?:\s+as\s+([A-Za-z_$][\w$]*))?\s*$/', $spec, $s) === 1 ? $modules->exportedClient($target, $s[1]) : null;
                if ($named !== null) {
                    $this->clients[$s[2] ?? $s[1]] = $named;
                }
            }
        }
    }

    private static function withoutQuery(string $url): string
    {
        $cut = strcspn($url, '?#');

        return substr($url, 0, $cut);
    }

    private static function isIdentifier(string $expr): bool
    {
        return preg_match('/^[A-Za-z_$][\w$]*$/', $expr) === 1;
    }

    /** `(expr)` and `await expr` read as `expr`. */
    private static function unwrap(string $expr): string
    {
        $expr = trim($expr);
        while (true) {
            if (str_starts_with($expr, 'await ')) {
                $expr = trim(substr($expr, 6));

                continue;
            }
            if (str_starts_with($expr, '(') && str_ends_with($expr, ')')) {
                $inner = JsReader::arguments($expr, 0);
                if ($inner !== null && count($inner) === 1 && self::closesAtEnd($expr)) {
                    $expr = $inner[0][0];

                    continue;
                }
            }

            return $expr;
        }
    }

    /** Whether the `(` that opens `$expr` is closed by its last character, not earlier (`(a) + (b)`). */
    private static function closesAtEnd(string $expr): bool
    {
        $depth = 0;
        $n = strlen($expr);
        for ($i = 0; $i < $n;) {
            $skip = JsReader::skip($expr, $i);
            if ($skip !== null) {
                $i = $skip;

                continue;
            }
            $c = $expr[$i];
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i === $n - 1;
                }
            }
            $i++;
        }

        return false;
    }
}
