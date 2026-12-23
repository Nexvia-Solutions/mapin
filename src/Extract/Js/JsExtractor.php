<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

use Mapin\Extract\Contracts\SourceFile;
use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;
use Mapin\Graph\RouteShape;
use Mapin\Store\SqliteStore;
use Peast\Peast;
use Peast\Syntax\Node\Program;

/**
 * Two readings of each JavaScript or TypeScript file. The symbols (SPEC.md section 4.9): the file
 * is parsed (Peast, with TypeScript types removed first by `TypeStripper`) and `JsSymbolReader`
 * and `JsSymbols` turn it into functions, classes, methods, imports and calls. And the HTTP calls,
 * described below, which work on the text and so still run on a file that does not parse.
 *
 * SPEC.md section 4/section 1.3's own non-goal: "Phase 7 maps HTTP calls in JS files to routes by
 * URL; component trees and state flow are out of scope." Not a real JS/TS/JSX parser: call sites
 * are found by name (`fetch(...)`, `axios.<verb>(...)`, `axios({...})`, `$.ajax({...})`,
 * `$.get`/`$.post`, and the same calls on a client made with `axios.create()`), and `JsReader`
 * reads their arguments with just enough syntax to skip strings, template literals, regex literals
 * and comments.
 *
 * The URL is read when the file itself spells it out: a string literal, a template literal or a `+`
 * chain whose start is a literal or a constant of this file (`${PG}/mesas/${id}`), or a constant
 * of this file holding one of those. Each part only known at runtime is matched as a route
 * parameter, by the route's shape. What arrives from outside the file (a prop, a `data-*`
 * attribute, a function parameter) stays invisible: following it is state flow, the non-goal.
 *
 * Not an `Extractor` implementation, split into `nodes()`/`edges()` like MarkdownExtractor, for
 * the same store-access reason: resolving a call needs the route nodes, which nothing in the plain
 * `Extractor` interface's `extract(SourceFile, ExtractionContext)` signature can reach.
 */
final class JsExtractor
{
    private const CLIENT_VERBS = 'get|post|put|patch|delete|head|request';

    /** A last URL segment that ends like a file name: a dot, a letter, then up to seven letters or digits. */
    private const FILE_SEGMENT = '#/[^/]*\.[A-Za-z][A-Za-z0-9]{0,7}$#';

    /** Where a project keeps the tests of its JavaScript: their calls are not the application's. */
    public const TEST_FILES = ['*.test.*', '*.spec.*', '*__tests__/*'];

    private ?JsModules $modules = null;

    private ?JsSymbols $symbols = null;

    /** @var array<string, string> relative path => JavaScript, for the TypeScript files of this build */
    private array $stripped = [];

    /** @var array<string, string> relative path => why its types could not be removed */
    private array $strippedErrors = [];

    /** @var array<string, array<int, array{key: string, verb: string}>>|null routes by shape, read once per build */
    private ?array $routesByShape = null;

    /** @var array<int, array{key: string, verbs: string[], pattern: string, literals: int, last_parameter: bool}>|null routes that take a parameter, read once per build */
    private ?array $routePatterns = null;

    /**
     * @param  ?TypeStripper  $stripper  what removes TypeScript types before parsing (prepare())
     * @param  string[]  $testFiles  patterns (`fnmatch`, where `*` also crosses folders) on the path from
     *                               the project root of the JS files whose HTTP calls are a test's, not
     *                               requests of the application: they get no `requests` edge
     */
    public function __construct(private readonly ?TypeStripper $stripper = null, private readonly array $testFiles = self::TEST_FILES) {}

    public function requiresBoot(): bool
    {
        return false;
    }

    /**
     * Removes the types of every TypeScript file of the build in one go, before pass 1 reads them.
     *
     * @param  SourceFile[]  $files
     * @return string[] a warning for each file whose types could not be removed
     */
    public function prepare(array $files): array
    {
        $sources = [];
        foreach ($files as $file) {
            if ($file->lang === 'js' && TypeStripper::handles($file->relativePath)) {
                $sources[$file->relativePath] = $file->contents();
            }
        }
        if ($sources === []) {
            return [];
        }
        $warnings = [];
        foreach (($this->stripper ?? new TypeStripper)->strip($sources) as $path => $result) {
            if (isset($result['code'])) {
                $this->stripped[$path] = $result['code'];
            } else {
                $this->strippedErrors[$path] = (string) ($result['error'] ?? 'unknown error');
                $warnings[] = $path.': TypeScript not read, its types could not be removed: '.$this->strippedErrors[$path];
            }
        }

        return $warnings;
    }

    /**
     * @return array{
     *     nodes: Node[],
     *     calls: array<int, array{verb: ?string, url: string, runtime: int, line: int, source: ?string}>,
     *     symbols: ?array<string,mixed>,
     *     warnings: string[]
     * }
     */
    public function nodes(SourceFile $file): array
    {
        $path = $file->relativePath;
        $content = $file->contents();
        $isTest = TestFiles::matches($path);

        $warnings = [];
        $symbols = null;
        $meta = $isTest ? ['test' => true] : [];
        $nodes = [];
        $source = TypeStripper::handles($path) ? ($this->stripped[$path] ?? null) : $content;
        if ($source !== null) {
            [$program, $error] = self::parse($path, $source);
            if ($program !== null) {
                $symbols = JsSymbolReader::read($path, $source, $program);
                unset($program);
                $read = JsSymbols::nodes($path, $symbols, $isTest);
                $nodes = $read['nodes'];
                $meta['js'] = $read['meta'];
            } else {
                $warnings[] = $path.': not parsed as JavaScript, its symbols were not read: '.$error;
            }
        }
        $scope = new JsScope($content, $file->absolutePath, $this->modules($file));
        $calls = [];
        $prefixed = [];
        foreach ($this->callSites($content, $scope) as [$offset, $urlExpr, $verbExpr, $defaultVerb, $body, $base]) {
            foreach ($this->pair($scope, $urlExpr, $verbExpr, $defaultVerb, $body, $base) as [$url, $verb]) {
                $line = $this->lineAt($content, $offset);
                if (isset($url['lead'])) {
                    // The caller's value goes in front: the path names no route in this file, so
                    // it is kept for whoever follows a call here with that value.
                    $prefixed[] = array_filter(['line' => $line, 'verb' => $verb, 'lead' => $url['lead'], 'url' => $url['url'], 'runtime' => $url['runtime'] ?: null], static fn ($v): bool => $v !== null);

                    continue;
                }
                $calls[] = [
                    'verb' => $verb,
                    'url' => $url['url'],
                    'runtime' => $url['runtime'],
                    'line' => $line,
                    'source' => JsReader::stringValue($urlExpr) === null ? self::shortened($urlExpr) : null,
                ];
            }
        }
        if ($prefixed !== []) {
            $meta['js'] = ($meta['js'] ?? []) + ['prefixed_requests' => $prefixed];
        }
        array_unshift($nodes, new Node(NodeType::File, $path, Key::file($path), $path, null, $meta));

        return ['nodes' => $nodes, 'calls' => $calls, 'symbols' => $symbols, 'warnings' => $warnings];
    }

    /**
     * A module first, then a script (sloppy-mode code such as `with` or legacy octals); `.cjs` the
     * other way round and `.mjs` only as a module, as Node reads them.
     *
     * @return array{0: ?Program, 1: string}
     */
    private static function parse(string $path, string $source): array
    {
        $modes = match (true) {
            (bool) preg_match('/\.c[jt]s$/i', $path) => ['script', 'module'],
            (bool) preg_match('/\.m[jt]s$/i', $path) => ['module'],
            default => ['module', 'script'],
        };
        $error = '';
        foreach ($modes as $mode) {
            try {
                $program = Peast::latest($source, ['sourceType' => $mode, 'jsx' => true])->parse();

                return [$program, ''];
            } catch (\Throwable $e) {
                if ($error === '') {
                    $position = method_exists($e, 'getPosition') ? $e->getPosition() : null;
                    $error = $e->getMessage().(is_object($position) && method_exists($position, 'getLine') ? ' (line '.$position->getLine().')' : '');
                }
            }
        }

        return [null, $error];
    }

    /**
     * @param  array<int, array{verb: ?string, url: string, runtime?: int, line: int, source?: ?string}>  $calls
     * @param  ?array<string,mixed>  $symbols  what nodes() read of the file's symbols, null when it did not parse
     * @return array{edges: Edge[], unresolved: UnresolvedRow[]}
     */
    public function edges(SourceFile $file, array $calls, SqliteStore $store, ?array $symbols = null): array
    {
        $path = $file->relativePath;
        $fileKey = Key::file($path);
        $edges = [];
        $unresolved = [];
        if ($symbols !== null) {
            $resolved = ($this->symbols ??= new JsSymbols($store))->edges($path, $symbols);
            $edges = $resolved['edges'];
            $unresolved = $resolved['unresolved'];
        }
        // A test file's symbols are code like any other; its HTTP calls are a test's, not requests.
        if ($this->isTest($path)) {
            return ['edges' => $edges, 'unresolved' => $unresolved];
        }

        foreach ($calls as $call) {
            $meta = array_filter([
                'verb' => $call['verb'],
                'url' => $call['url'],
                'source' => $call['source'] ?? null,
            ], static fn ($v): bool => $v !== null);
            $target = $this->routeFor($call['url'], $call['verb'], $call['runtime'] ?? 0, $store);
            if (is_string($target)) {
                $edges[] = new Edge(EdgeType::Requests, $fileKey, $target, $path, $call['line'], meta: $meta);
            } elseif (is_array($target)) {
                $unresolved[] = new UnresolvedRow($path, $call['line'], 'requests', $call['url'], null, $call['verb'], $target);
            }
        }

        return ['edges' => $edges, 'unresolved' => $unresolved];
    }

    private function isTest(string $path): bool
    {
        foreach ($this->testFiles as $pattern) {
            if (fnmatch($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The route a request reaches: a literal URL by (verb, URL) then URL alone, one with runtime
     * parts by shape. Also used for a URL put together later, such as a caller's prefix in front of
     * a `prefixed_requests` entry.
     *
     * @return string|string[]|null the route key, the candidates of an ambiguity, or null for no route
     */
    public function routeFor(string $url, ?string $verb, int $runtime, SqliteStore $store): string|array|null
    {
        return $runtime > 0 ? $this->matchShape($url, $verb, $store) : $this->matchUri($url, $verb, $store);
    }

    /**
     * A literal URL: the (verb, URL) pair first, then the URL alone.
     *
     * The verb, when known, is tried as an exact (verb, URL) match first, not just carried as meta.
     * Checked against real application code while building this: the single largest source of
     * "ambiguous" URLs in that graph was `axios.get('/admin/cart', ...)` and `axios.post(
     * '/admin/cart', ...)` as two deliberate calls a few hundred lines apart. When it matches no
     * route at that URL (a verb this extractor did not read, a computed method), the URL alone gives
     * either one route or a genuine ambiguity to report, never a guess between candidates.
     *
     * A URL no route has as it is may still be one a route takes as a parameter:
     * `axios.delete('/admin/books/7')` is `DELETE /admin/books/{book}`. A route at the URL as it is
     * always wins, so `/admin/books/featured` stays the page of that name.
     *
     * @return string|string[]|null the route key, the candidates of an ambiguity, or null for no route
     */
    private function matchUri(string $url, ?string $verb, SqliteStore $store): string|array|null
    {
        if ($verb !== null && $store->findNodeByKey(Key::route($verb, $url)) !== null) {
            return Key::route($verb, $url);
        }
        $candidates = array_map(static fn (array $c): string => (string) $c['key'], $store->findRoutesByUri($url));

        return match (count($candidates)) {
            0 => $this->matchParameters($url, $verb, $store),
            1 => $candidates[0],
            default => $candidates,
        };
    }

    /**
     * The routes that take a literal URL with a parameter: each parameter segment stands for one
     * literal segment (an optional one, for none), the other segments are equal. Among
     * several, the route of the call's verb first, then the one with the most literal segments; a
     * tie is an ambiguity. A route made only of parameters (`/{slug}`) is left out, since it would
     * take any URL. A last segment that ends like a file (`logo.png`, `list.json`) is not taken by a
     * parameter, only by a route that writes the extension (`/exports/{name}.json`). A `where()`
     * constraint on the parameter is not read.
     *
     * @return string|string[]|null
     */
    private function matchParameters(string $url, ?string $verb, SqliteStore $store): string|array|null
    {
        $path = '/'.trim((string) preg_replace('/[?#].*$/s', '', $url), '/');
        $file = preg_match(self::FILE_SEGMENT, $path) === 1;
        $matching = [];
        foreach ($this->routePatterns($store) as $route) {
            if ($file && $route['last_parameter']) {
                continue;
            }
            if (preg_match($route['pattern'], $path) === 1) {
                $matching[] = $route;
            }
        }
        if ($verb !== null) {
            $sameVerb = array_values(array_filter($matching, static fn (array $r): bool => in_array(strtoupper($verb), $r['verbs'], true)));
            if ($sameVerb !== []) {
                $matching = $sameVerb;
            }
        }
        if ($matching === []) {
            return null;
        }
        $most = max(array_column($matching, 'literals'));
        $best = array_values(array_filter($matching, static fn (array $r): bool => $r['literals'] === $most));

        return count($best) === 1 ? $best[0]['key'] : array_column($best, 'key');
    }

    /** @return array<int, array{key: string, verbs: string[], pattern: string, literals: int, last_parameter: bool}> the routes with at least one parameter and one literal segment */
    private function routePatterns(SqliteStore $store): array
    {
        if ($this->routePatterns !== null) {
            return $this->routePatterns;
        }
        $this->routePatterns = [];
        $rows = $store->pdo()->query("SELECT key FROM nodes WHERE type = 'route' ORDER BY key");
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_COLUMN) : [] as $key) {
            if (preg_match('/^route:(\S+) (\/.*)$/', (string) $key, $m) !== 1) {
                continue;
            }
            $regex = '';
            $literals = 0;
            $parameters = 0;
            $lastParameter = false;
            foreach (explode('/', trim($m[2], '/')) as $segment) {
                $lastParameter = false;
                if (preg_match('/^\{[^}]+\?\}$/', $segment) === 1) {
                    $regex .= '(?:/[^/]+)?';
                    $parameters++;
                    $lastParameter = true;
                } elseif (preg_match('/^\{[^}]+\}$/', $segment) === 1) {
                    $regex .= '/[^/]+';
                    $parameters++;
                    $lastParameter = true;
                } elseif (str_contains($segment, '{')) {
                    $parts = preg_split('/\{[^}]+\}/', $segment) ?: [$segment];
                    $regex .= '/'.implode('[^/]+', array_map(static fn (string $p): string => preg_quote($p, '#'), $parts));
                    $parameters++;
                } else {
                    $regex .= '/'.preg_quote($segment, '#');
                    $literals++;
                }
            }
            if ($parameters > 0 && $literals > 0) {
                $this->routePatterns[] = ['key' => (string) $key, 'verbs' => explode('|', $m[1]), 'pattern' => '#^'.$regex.'$#', 'literals' => $literals, 'last_parameter' => $lastParameter];
            }
        }

        return $this->routePatterns;
    }

    /**
     * A URL with runtime parts (`/admin/books/{}`): the routes of the same shape, by verb first,
     * the same way as a literal one. A runtime part only stands for a parameter segment: it never
     * matches a literal segment, so `/admin/settings/${tab}` does not pick one of the settings
     * pages.
     *
     * @return string|string[]|null
     */
    private function matchShape(string $url, ?string $verb, SqliteStore $store): string|array|null
    {
        $candidates = $this->routesByShape($store)[RouteShape::of($url)] ?? [];
        if ($verb !== null) {
            $sameVerb = array_values(array_filter($candidates, static fn (array $c): bool => $c['verb'] === $verb));
            if (count($sameVerb) === 1) {
                return $sameVerb[0]['key'];
            }
            if (count($sameVerb) > 1) {
                return array_column($sameVerb, 'key');
            }
        }

        return match (count($candidates)) {
            0 => null,
            1 => $candidates[0]['key'],
            default => array_column($candidates, 'key'),
        };
    }

    /** @return array<string, array<int, array{key: string, verb: string}>> */
    private function routesByShape(SqliteStore $store): array
    {
        if ($this->routesByShape !== null) {
            return $this->routesByShape;
        }
        $this->routesByShape = [];
        $rows = $store->pdo()->query("SELECT key FROM nodes WHERE type = 'route' ORDER BY key");
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_COLUMN) : [] as $key) {
            if (preg_match('/^route:(\S+) (\/.*)$/', (string) $key, $m) === 1) {
                $this->routesByShape[RouteShape::of($m[2])][] = ['key' => (string) $key, 'verb' => $m[1]];
            }
        }

        return $this->routesByShape;
    }

    /**
     * Every HTTP call in the file: its offset, the source of its URL argument, the source of what
     * names its verb (null when the call shape names it, or when nothing does), the verb to use
     * when that is absent, the source of the request body (where `_method` would be), and the
     * `baseURL` of the axios client it goes through, when it has one.
     *
     * @return array<int, array{0: int, 1: string, 2: ?string, 3: ?string, 4: ?string, 5: ?string}>
     */
    private function callSites(string $content, JsScope $scope): array
    {
        $sites = [];

        // fetch(url, { method }): no `method` key means GET, the Fetch API's own default.
        foreach ($this->heads($content, '/\bfetch\s*\(/') as [$offset, $args]) {
            $sites[] = [$offset, $args[0], ...$this->verbFromOptions($scope, $args[1] ?? null, ['method'], 'body'), null];
        }

        // client.get(url), client.request({...}), client(url | {...}) for axios and every
        // axios.create() client this file can name.
        $isClient = static fn (array $m): bool => $scope->isClient($m[1]);
        foreach ($this->heads($content, '/(?<![\w$.])(?:(?:window|globalThis)\s*\.\s*)?([A-Za-z_$][\w$]*)\s*\.\s*('.self::CLIENT_VERBS.')\s*\(/i', $isClient) as [$offset, $args, $m]) {
            $base = $scope->clientBase($m[1]);
            if (strtolower($m[2]) === 'request') {
                $site = $this->objectForm($scope, $args[0], ['method'], 'data');
                if ($site !== null) {
                    $sites[] = [$offset, ...$site, $base];
                }

                continue;
            }
            $sites[] = [$offset, $args[0], null, strtoupper($m[2]), $args[1] ?? null, $base];
        }
        foreach ($this->heads($content, '/(?<![\w$.])(?:(?:window|globalThis)\s*\.\s*)?([A-Za-z_$][\w$]*)\s*\(/', $isClient) as [$offset, $args, $m]) {
            $base = $scope->clientBase($m[1]);
            $site = $this->objectForm($scope, $args[0], ['method'], 'data');
            $sites[] = $site !== null ? [$offset, ...$site, $base] : [$offset, $args[0], ...$this->verbFromOptions($scope, $args[1] ?? null, ['method'], 'data'), $base];
        }

        // $.ajax({ url, type | method }) or $.ajax(url, { ... }), GET by default like axios.
        foreach ($this->heads($content, '/(?:\$|\bjQuery)\s*\.\s*ajax\s*\(/') as [$offset, $args]) {
            $site = $this->objectForm($scope, $args[0], ['method', 'type'], 'data');
            $sites[] = $site !== null ? [$offset, ...$site, null] : [$offset, $args[0], ...$this->verbFromOptions($scope, $args[1] ?? null, ['method', 'type'], 'data'), null];
        }

        foreach ($this->heads($content, '/(?:\$|\bjQuery)\s*\.\s*(get|post|getJSON)\s*\(/i') as [$offset, $args, $m]) {
            $sites[] = [$offset, $args[0], null, strtolower($m[1]) === 'post' ? 'POST' : 'GET', $args[1] ?? null, null];
        }

        return $sites;
    }

    /**
     * Each match of `$pattern` (which must end at a call's `(`) with the call's arguments; a call
     * whose arguments cannot be read, or that has none, is left out, and so is one `$keep` turns
     * down before its arguments are read.
     *
     * @param  ?\Closure(string[]): bool  $keep
     * @return array<int, array{0: int, 1: string[], 2: string[]}>
     */
    private function heads(string $content, string $pattern, ?\Closure $keep = null): array
    {
        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }
        $heads = [];
        foreach ($matches as $match) {
            $groups = array_map(static fn (array $g): string => $g[0], $match);
            if ($keep !== null && ! $keep($groups)) {
                continue;
            }
            [$text, $offset] = $match[0];
            $args = JsReader::arguments($content, $offset + strlen($text) - 1);
            if ($args === null || $args === [] || $args[0][0] === '') {
                continue;
            }
            $heads[] = [$offset, array_column($args, 0), $groups];
        }

        return $heads;
    }

    /**
     * `{ url, method, data }` as a call site's URL, verb and body sources; null when `$expr` is not
     * an object or names no `url`.
     *
     * @param  string[]  $verbKeys
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}|null
     */
    private function objectForm(JsScope $scope, string $expr, array $verbKeys, string $bodyKey): ?array
    {
        $props = $scope->objectProperties($expr);
        if ($props === null || ! isset($props['url'])) {
            return null;
        }

        return [$props['url'], ...$this->verbFromProperties($props, $verbKeys), $props[$bodyKey] ?? null];
    }

    /**
     * @param  string[]  $verbKeys
     * @return array{0: ?string, 1: ?string, 2: ?string} the source naming the verb, the verb to use without one, and the body's source
     */
    private function verbFromOptions(JsScope $scope, ?string $options, array $verbKeys, string $bodyKey): array
    {
        if ($options === null) {
            return [null, 'GET', null];
        }
        $props = $scope->objectProperties($options);
        if ($props === null) {
            // Options this file does not spell out (a variable, a spread): the verb is unknown.
            return [null, null, null];
        }

        return [...$this->verbFromProperties($props, $verbKeys), $props[$bodyKey] ?? null];
    }

    /**
     * @param  array<string, string>  $props
     * @param  string[]  $verbKeys
     * @return array{0: ?string, 1: ?string}
     */
    private function verbFromProperties(array $props, array $verbKeys): array
    {
        foreach ($verbKeys as $key) {
            if (isset($props[$key])) {
                return [$props[$key], null];
            }
        }

        return [null, 'GET'];
    }

    /**
     * The (URL, verb) pairs a call makes. When the URL and the verb are both a ternary on the same
     * condition (`id ? '/x/'+id : '/x'` with `id ? 'PUT' : 'POST'`), each branch keeps its own
     * verb; a ternary on one side only gives every combination; on different conditions the verb
     * is unknown. A POST whose body sets `_method` takes the verb it asks for (Laravel's method
     * spoofing), branch by branch the same way.
     *
     * @return array<int, array{0: array{url: string, runtime: int, condition: ?string, branch: ?int, lead?: string}, 1: ?string}>
     */
    private function pair(JsScope $scope, string $urlExpr, ?string $verbExpr, ?string $defaultVerb, ?string $body, ?string $base = null): array
    {
        $urls = $scope->urls($urlExpr, $base);
        if ($urls === []) {
            return [];
        }
        $verbs = $verbExpr !== null ? $scope->verbs($verbExpr) : [['verb' => $defaultVerb, 'condition' => null, 'branch' => null]];
        if ($body !== null && count($verbs) === 1 && $verbs[0]['verb'] === 'POST') {
            $verbs = $scope->spoofedVerbs($body) ?? $verbs;
        }
        $pairs = [];
        foreach ($urls as $url) {
            foreach ($verbs as $verb) {
                if ($url['condition'] !== null && $verb['condition'] !== null) {
                    if ($url['condition'] !== $verb['condition']) {
                        $pairs[$url['url'].' '] = [$url, null];

                        continue;
                    }
                    if ($url['branch'] !== $verb['branch']) {
                        continue;
                    }
                }
                $pairs[$url['url'].' '.$verb['verb']] = [$url, $verb['verb']];
            }
        }

        return array_values($pairs);
    }

    private function modules(SourceFile $file): ?JsModules
    {
        $rootLength = strlen($file->absolutePath) - strlen($file->relativePath);
        if ($rootLength <= 0 || ! str_ends_with($file->absolutePath, $file->relativePath)) {
            return null;
        }

        return $this->modules ??= new JsModules(substr($file->absolutePath, 0, $rootLength));
    }

    private static function shortened(string $source): string
    {
        $source = (string) preg_replace('/\s+/', ' ', $source);

        return strlen($source) > 200 ? substr($source, 0, 197).'...' : $source;
    }

    private function lineAt(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }
}
