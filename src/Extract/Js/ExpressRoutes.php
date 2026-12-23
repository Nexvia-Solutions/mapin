<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;
use Mapin\Graph\Resolution;
use Mapin\Store\SqliteStore;

/**
 * The routes of the Express apps of a build (SPEC.md section 4.10), put together from what
 * JsSymbolReader kept of every module: which apps and routers it makes, and what it registers on
 * them, in order. Like Laravel's routes, they are not tied to one file, so they are rebuilt in full
 * on every build, after pass 1, once every module's table and symbol is in the graph, and before
 * pass 2, so a call from the browser (`api.get('/staff')`) finds the route it requests.
 *
 * An app is a root unless another app mounts it. Each registration is read in the order the code
 * makes it, the way Express runs it: middleware a router or an app registers (`use()` with no
 * router) applies to every route registered after it under the same path, also routes of a router
 * mounted later. That is what puts an open router in front of the login check and the rest behind it.
 *
 * Only what the code says is followed: a router that is a local of the module or an export of a
 * module of the graph, a handler that is a function of the graph. A path built at runtime, a
 * `use()` of a module that is not there (it may have been a router), a handler the graph should
 * have and does not: an unresolved row, never a guessed route.
 *
 * A project can declare routes the code does not register with Express (a raw `http` server, a
 * framework Mapin does not read), with their handler as `path#export`: they become route nodes too.
 */
final class ExpressRoutes
{
    private const MAX_DEPTH = 8;

    private const VERBS = ['get' => 'GET', 'post' => 'POST', 'put' => 'PUT', 'patch' => 'PATCH', 'delete' => 'DELETE', 'options' => 'OPTIONS', 'head' => 'HEAD', 'all' => 'ANY'];

    /** Confidence of a route whose handler is a function that returns it (`lockFactory('lock')`). */
    private const FACTORY_CONFIDENCE = 0.6;

    /** @var array<string, array<string,mixed>> path => the module's `js` table */
    private array $modules = [];

    /** @var array<string, list<array<string,mixed>>> "path#local" => registrations on that app or router */
    private array $registrations = [];

    /** @var array<string, list<array<string,mixed>>> path => registrations inside a function or a loop, which are not placed */
    private array $missed = [];

    /** @var array<string, array{name: string, checks: list<array{kind: string, arg: int}>}> lowercase function name => declared check */
    private array $checks = [];

    /** @var array<string, Node> */
    private array $nodes = [];

    /** @var list<Edge> */
    private array $edges = [];

    /** @var array<string, list<UnresolvedRow>> path => rows */
    private array $unresolved = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, true> unresolved rows already written */
    private array $reported = [];

    private readonly JsSymbols $symbols;

    /**
     * @param  array<int, array<string,mixed>>  $authorizationCalls  `mapin.authorization.calls`
     * @param  array<int, mixed>  $declared  `mapin.routes`
     */
    public function __construct(
        private readonly SqliteStore $store,
        array $authorizationCalls = [],
        private readonly array $declared = [],
    ) {
        $this->symbols = new JsSymbols($store);
        foreach ($authorizationCalls as $call) {
            $name = is_array($call) && is_string($call['name'] ?? null) ? $call['name'] : null;
            if ($name === null) {
                continue;
            }
            $checks = [];
            foreach ((array) ($call['checks'] ?? []) as $check) {
                if (is_array($check) && in_array($check['kind'] ?? null, ['permission', 'role', 'module'], true) && is_int($check['arg'] ?? null)) {
                    $checks[] = ['kind' => (string) $check['kind'], 'arg' => $check['arg']];
                }
            }
            if ($checks !== []) {
                // `Class::method` names a PHP check; a JS middleware is called by its bare name.
                $dotted = str_replace('::', '.', $name);
                $bare = substr($dotted, (int) strrpos('.'.$dotted, '.'));
                $this->checks[strtolower($bare)] = ['name' => $name, 'checks' => $checks];
            }
        }
    }

    /**
     * @return array{nodes: Node[], edges: Edge[], unresolved: array<string, list<UnresolvedRow>>, warnings: string[]}
     */
    public function build(): array
    {
        $this->load();

        $mounted = [];
        foreach ($this->registrations as $object => $registrations) {
            [$path] = explode('#', $object, 2);
            foreach ($registrations as $registration) {
                if ($registration['method'] !== 'use') {
                    continue;
                }
                foreach ($registration['args'] ?? [] as $arg) {
                    $router = $this->routerOf($path, $arg);
                    if ($router !== null && $router !== $object) {
                        $mounted[$router] = true;
                    }
                }
            }
        }
        foreach ($this->modules as $path => $table) {
            foreach ((array) ($table['express']['objects'] ?? []) as $local => $kind) {
                $object = $path.'#'.$local;
                if ($kind === 'app' && ! isset($mounted[$object])) {
                    $stack = [];
                    $this->mount($object, '', $stack, [$path.':'.$local], []);
                }
            }
        }
        foreach ($this->missed as $path => $registrations) {
            foreach ($registrations as $registration) {
                $method = (string) $registration['method'];
                $member = $method === 'use' ? 'use' : (self::VERBS[$method] ?? strtoupper($method)).(isset($registration['path']) ? ' '.$registration['path'] : '');
                $this->unresolved($path, (int) $registration['line'], 'registers', (string) $registration['text'], $member);
            }
        }
        $this->declaredRoutes();

        return ['nodes' => array_values($this->nodes), 'edges' => $this->edges, 'unresolved' => $this->unresolved, 'warnings' => $this->warnings];
    }

    /** The table of every module that makes an Express app or router; tests are left out. */
    private function load(): void
    {
        $rows = $this->store->pdo()->query("SELECT name, meta FROM nodes WHERE type = 'file' AND meta LIKE '%\"express\":%'");
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $meta = json_decode((string) $row['meta'], true);
            if (! is_array($meta) || ! empty($meta['test']) || ! is_array($meta['js']['express'] ?? null)) {
                continue;
            }
            $path = (string) $row['name'];
            $this->modules[$path] = $meta['js'];
            foreach ((array) ($meta['js']['express']['registrations'] ?? []) as $registration) {
                if (is_array($registration)) {
                    $this->registrations[$path.'#'.$registration['on']][] = $registration;
                }
            }
            $missed = array_values(array_filter((array) ($meta['js']['express']['missed'] ?? []), 'is_array'));
            if ($missed !== []) {
                $this->missed[$path] = $missed;
            }
        }
        ksort($this->modules);
    }

    /**
     * Walks one app or router, mounted at `$prefix`, with the middleware the request has gone
     * through on the way (`$stack`, shared with the caller: what a router registers stays in
     * effect for what its parent registers after mounting it).
     *
     * @param  list<array<string,mixed>>  $stack
     * @param  list<string>  $via  the apps and routers on the way, as `path:local`
     * @param  array<string, true>  $seen  routers already open on this path, against a cycle
     * @param  list<string>  $when  the conditions of the top-level `if`s the mounts on the way are under
     */
    private function mount(string $object, string $prefix, array &$stack, array $via, array $seen, array $when = []): void
    {
        if (isset($seen[$object]) || count($seen) > self::MAX_DEPTH) {
            return;
        }
        $seen[$object] = true;
        [$path] = explode('#', $object, 2);
        foreach ($this->registrations[$object] ?? [] as $registration) {
            $line = (int) $registration['line'];
            if (! array_key_exists('path', $registration) && isset($registration['path_text'])) {
                $this->unresolved($path, $line, 'route_path', (string) $registration['path_text'], $registration['method']);

                continue;
            }
            $here = self::join($prefix, (string) ($registration['path'] ?? ''));
            $args = (array) ($registration['args'] ?? []);
            $conditions = [...$when, ...array_map('strval', (array) ($registration['when'] ?? []))];
            $condition = $conditions === [] ? [] : ['when' => $conditions];
            if ($registration['method'] === 'use') {
                foreach ($args as $arg) {
                    $router = $this->routerOf($path, $arg);
                    if ($router !== null) {
                        [$routerPath, $routerLocal] = explode('#', $router, 2);
                        $this->mount($router, $here, $stack, [...$via, $routerPath.':'.$routerLocal], $seen, $conditions);

                        continue;
                    }
                    if (isset($arg['binding']) && $this->isMissingModule($path, $arg)) {
                        $this->unresolved($path, $line, 'mounts', (string) ($arg['text'] ?? ''), null);
                    }
                    if (isset($arg['spread'])) {
                        $this->unresolved($path, $line, 'uses_middleware', (string) $arg['text'], 'use');
                    }
                    $stack[] = $this->middleware($path, $arg, $line) + ['scope' => $here] + $condition;
                }

                continue;
            }
            $verb = self::VERBS[$registration['method']] ?? null;
            if ($verb === null || $args === []) {
                continue;
            }
            $handler = array_pop($args);
            $chain = array_values(array_filter($stack, static fn (array $m): bool => self::under($here, (string) $m['scope'])));
            foreach ($args as $arg) {
                if (isset($arg['spread'])) {
                    // A spread of what only runtime knows: its checks cannot be read.
                    $this->unresolved($path, $line, 'uses_middleware', (string) $arg['text'], $verb.' /'.ltrim($here, '/'));
                }
                $chain[] = $this->middleware($path, $arg, $line) + $condition;
            }
            $this->route($verb, $here, $path, $line, $chain, $this->handler($path, $handler), $handler, $via, $conditions);
        }
    }

    /**
     * @param  list<array<string,mixed>>  $chain
     * @param  ?array{key: string, resolution: Resolution, confidence: float, via: ?string, deps: string[], factory: bool}  $handler
     * @param  array<string,mixed>  $handlerArg
     * @param  list<string>  $via
     * @param  list<string>  $when  the conditions it is registered under: it exists only when they hold
     */
    private function route(string $verb, string $uri, string $path, int $line, array $chain, ?array $handler, array $handlerArg, array $via, array $when = []): void
    {
        $handlerText = (string) ($handlerArg['text'] ?? '');
        $key = Key::route($verb, $uri);
        $methods = $verb === 'ANY' ? ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] : [$verb];
        if (isset($this->nodes[$key])) {
            // Express answers with the first route that matches: a later one at the same verb and
            // path only runs if the first calls next(). It is counted, not made a route.
            $meta = $this->nodes[$key]->meta;
            $meta['also'] = [...(array) ($meta['also'] ?? []), $path.':'.$line];
            $this->nodes[$key] = $this->nodes[$key]->withMeta($meta);

            return;
        }

        $controls = [];
        foreach ($chain as $order => $middleware) {
            foreach ($middleware['controls'] ?? [] as $control) {
                // A check registered under an `if` only runs when the condition holds.
                $controls[] = $control + ['middleware' => $middleware['text']] + (isset($middleware['when']) ? ['when' => $middleware['when']] : []);
            }
            if (isset($middleware['key'])) {
                $this->edges[] = new Edge(EdgeType::UsesMiddleware, $key, (string) $middleware['key'], null, null, $middleware['resolution'], (float) $middleware['confidence'], array_filter([
                    'text' => $middleware['text'],
                    'order' => $order,
                    'file' => $middleware['file'],
                    'line' => $middleware['line'],
                    'via' => $middleware['via'] ?? null,
                    'when' => $middleware['when'] ?? null,
                ], static fn ($v): bool => $v !== null), $middleware['deps']);
            }
        }
        if ($handler !== null) {
            $this->edges[] = new Edge(EdgeType::RoutesTo, $key, $handler['key'], null, null, $handler['resolution'], $handler['confidence'], array_filter([
                'via' => $handler['via'],
                'factory' => $handler['factory'] ? true : null,
            ], static fn ($v): bool => $v !== null), $handler['deps']);
        } elseif (isset($handlerArg['spread']) || $this->isMissing($path, $handlerArg)) {
            // A handler from a package (`cors()`) or one only known at runtime says nothing; one
            // the graph should have and does not (an export that is not there) is reported.
            $this->unresolved($path, $line, 'routes_to', $handlerText, $verb.' /'.ltrim($uri, '/'));
        }

        $this->nodes[$key] = new Node(NodeType::Route, $verb.' /'.ltrim($uri, '/'), $key, null, null, array_filter([
            'origin' => 'express',
            'methods' => $methods,
            'middleware' => array_map(static fn (array $m): string => (string) $m['text'], $chain),
            'action' => $handlerText !== '' ? $handlerText : null,
            'file' => $path,
            'line' => $line,
            'mounted' => $via,
            'controls' => $controls,
            'when' => $when,
        ], static fn ($v): bool => $v !== null && $v !== []));
    }

    /**
     * The app or router an argument of `use()` is, as `path#local`: a local of the module, or an
     * export of a module of the graph that is one (`require('./reports')`, `accounts.openRouter`).
     *
     * @param  array<string,mixed>  $arg
     */
    private function routerOf(string $path, array $arg, int $depth = 0): ?string
    {
        if (isset($arg['router'])) {
            return isset($this->modules[$path]['express']['objects'][$arg['router']]) ? $path.'#'.$arg['router'] : null;
        }
        $binding = $arg['binding'] ?? null;
        if (! is_array($binding) || $depth > self::MAX_DEPTH || ! JsSymbols::isRelative((string) $binding['spec'])) {
            return null;
        }
        $target = $this->symbols->resolveSpecifier($path, (string) $binding['spec']);
        if ($target === null || ! isset($this->modules[$target])) {
            return null;
        }
        $table = $this->modules[$target];
        $member = isset($arg['member']) ? (string) $arg['member'] : null;
        $imported = (string) ($binding['imported'] ?? '*');
        $esm = ($table['format'] ?? 'script') === 'esm';
        if ($imported === '*' || ($imported === 'default' && ! $esm)) {
            $entry = $member !== null ? ($table['exports'][$member] ?? null) : ($esm ? null : ($table['module_value'] ?? null));
        } elseif ($member !== null) {
            return null;
        } else {
            $entry = $table['exports'][$imported] ?? null;
        }
        if (! is_array($entry)) {
            return null;
        }
        if (isset($entry['local']) && isset($table['express']['objects'][$entry['local']])) {
            return $target.'#'.$entry['local'];
        }

        return isset($entry['binding']) ? $this->routerOf($target, ['binding' => $entry['binding']], $depth + 1) : null;
    }

    /** @param array<string,mixed> $arg */
    private function isMissingModule(string $path, array $arg): bool
    {
        $spec = (string) ($arg['binding']['spec'] ?? '');

        return JsSymbols::isRelative($spec) && $this->symbols->resolveSpecifier($path, $spec) === null;
    }

    /**
     * One middleware as the route lists it: its source, the function of the graph it runs (the
     * one a call like `requireRight('x')` returns it from, or the one `wrap(fn)` hands on),
     * and the access checks it makes, read from `mapin.authorization.calls`.
     *
     * @param  array<string,mixed>  $arg
     * @return array<string,mixed>
     */
    private function middleware(string $path, array $arg, int $line): array
    {
        $out = ['text' => self::shortened((string) ($arg['text'] ?? '')), 'file' => $path, 'line' => $line];
        $call = isset($arg['const']) ? (array) ($arg['value'] ?? []) : $arg;
        $found = $this->functionOf($path, $arg);
        if ($found !== null) {
            $out += ['key' => $found['key'], 'resolution' => $found['resolution'], 'confidence' => $found['confidence'], 'deps' => $found['deps'], 'via' => $found['via'] ?? ($found['factory'] ? 'factory' : null)];
        }
        if (isset($call['callee'])) {
            $controls = $this->controls($path, $call);
            if ($controls !== []) {
                $out['controls'] = $controls;
            }
        }

        return $out;
    }

    /**
     * The checks a middleware call makes when its function is one `mapin.authorization.calls`
     * declares: `requireRight('manage_staff')` with `{"name": "requireRight",
     * "checks": [{"kind": "permission", "arg": 0}]}` is the permission `manage_staff`.
     *
     * @param  array<string,mixed>  $call
     * @return list<array{kind: string, name: string, via: string}>
     */
    private function controls(string $path, array $call): array
    {
        $names = [strtolower(substr((string) $call['callee'], (int) strrpos('.'.(string) $call['callee'], '.')))];
        if (isset($call['call']) && is_array($call['call'])) {
            $found = $this->symbols->resolveReference($path, $call['call']);
            if ($found['kind'] === 'symbol' && $found['key'] !== null) {
                $names[] = strtolower(substr($found['key'], (int) strrpos($found['key'], '#') + 1));
            }
        }
        $declared = null;
        foreach ($names as $name) {
            $declared ??= $this->checks[$name] ?? null;
        }
        if ($declared === null) {
            return [];
        }
        $controls = [];
        foreach ($declared['checks'] as $check) {
            $value = $call['strings'][$check['arg']] ?? null;
            $controls[] = ['kind' => $check['kind'], 'name' => is_string($value) ? $value : '(dynamic)', 'via' => $declared['name']];
        }

        return $controls;
    }

    /**
     * The handler of a route: the last function it is given.
     *
     * @param  array<string,mixed>  $arg
     * @return ?array{key: string, resolution: Resolution, confidence: float, via: ?string, deps: string[], factory: bool}
     */
    private function handler(string $path, array $arg): ?array
    {
        return $this->functionOf($path, $arg);
    }

    /**
     * The function of the graph an argument runs: a function written in place, a name or an
     * import that is one, the one function a wrapper is given (`wrap(login)`, `wrap(async (req,
     * res) => ...)`), or, for a call given no function (`lockFactory('lock')`,
     * `requireRight('x')`), the function that builds it, at a lower confidence.
     *
     * @param  array<string,mixed>  $arg
     * @return ?array{key: string, resolution: Resolution, confidence: float, via: ?string, deps: string[], factory: bool}
     */
    private function functionOf(string $path, array $arg, int $depth = 0): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        if (isset($arg['fn'])) {
            return ['key' => (string) $arg['fn'], 'resolution' => Resolution::StaticCall, 'confidence' => 1.0, 'via' => null, 'deps' => [], 'factory' => false];
        }
        if (isset($arg['const'])) {
            return $this->functionOf($path, (array) ($arg['value'] ?? []), $depth + 1);
        }
        if (isset($arg['callee'])) {
            $inner = [];
            foreach ((array) ($arg['args'] ?? []) as $argument) {
                if (is_array($argument) && ! empty($argument['unnamed'])) {
                    // A function written in place in a constant's call (`const h = wrap(async ...)`)
                    // is not a symbol: the route runs it, and there is nothing to point at.
                    return null;
                }
                $found = is_array($argument) ? $this->functionOf($path, $argument, $depth + 1) : null;
                if ($found !== null && ! $found['factory']) {
                    $inner[] = $found;
                }
            }
            if (count($inner) === 1) {
                return ['via' => (string) $arg['callee']] + $inner[0];
            }
            if (! isset($arg['call']) || ! is_array($arg['call'])) {
                return null;
            }
            $found = $this->symbols->resolveReference($path, $arg['call']);

            return self::isFunction($found)
                ? ['key' => (string) $found['key'], 'resolution' => $found['resolution'], 'confidence' => self::FACTORY_CONFIDENCE, 'via' => null, 'deps' => $found['deps'], 'factory' => true]
                : null;
        }
        if (! isset($arg['symbol']) && ! isset($arg['binding']) && ! isset($arg['this']) && ! isset($arg['instance'])) {
            return null;
        }
        $target = $arg;
        unset($target['text']);
        $found = $this->symbols->resolveReference($path, $target);

        return self::isFunction($found)
            ? ['key' => (string) $found['key'], 'resolution' => $found['resolution'], 'confidence' => $found['resolution']->baseConfidence(), 'via' => null, 'deps' => $found['deps'], 'factory' => false]
            : null;
    }

    /**
     * Whether an argument names something the graph should have and does not: a module that is
     * not there, or an export or method a module of the graph does not declare.
     *
     * @param  array<string,mixed>  $arg
     */
    private function isMissing(string $path, array $arg, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        if (isset($arg['const'])) {
            return $this->isMissing($path, (array) ($arg['value'] ?? []), $depth + 1);
        }
        if (isset($arg['callee'])) {
            if (isset($arg['call']) && is_array($arg['call']) && $this->symbols->resolveReference($path, $arg['call'])['kind'] === 'missing') {
                return true;
            }
            foreach ((array) ($arg['args'] ?? []) as $argument) {
                if (is_array($argument) && $this->isMissing($path, $argument, $depth + 1)) {
                    return true;
                }
            }

            return false;
        }
        if (! isset($arg['symbol']) && ! isset($arg['binding']) && ! isset($arg['this']) && ! isset($arg['instance'])) {
            return false;
        }
        $target = $arg;
        unset($target['text']);

        return $this->symbols->resolveReference($path, $target)['kind'] === 'missing';
    }

    /** @param array{kind: string, key: ?string} $found */
    private static function isFunction(array $found): bool
    {
        return $found['kind'] === 'symbol' && $found['key'] !== null
            && (str_starts_with($found['key'], 'function:') || str_starts_with($found['key'], 'method:'));
    }

    /**
     * Routes a project declares in `mapin.routes`: `{"method": "POST", "uri": "/webhook",
     * "handler": "src/webhook.js#handleEvent"}`, with `middleware` (a list of names) when it has.
     */
    private function declaredRoutes(): void
    {
        foreach ($this->declared as $i => $route) {
            $method = is_array($route) && is_string($route['method'] ?? null) ? strtoupper($route['method']) : null;
            $uri = is_array($route) && is_string($route['uri'] ?? null) ? $route['uri'] : null;
            if ($method === null || $uri === null || ! is_array($route)) {
                $this->warnings[] = 'express: entry '.$i.' of mapin.routes needs a "method" and a "uri"; it was left out.';

                continue;
            }
            $key = Key::route($method, $uri);
            $handlerText = is_string($route['handler'] ?? null) ? $route['handler'] : null;
            $handlerKey = $handlerText !== null ? $this->declaredHandler($handlerText) : null;
            if ($handlerText !== null && $handlerKey === null) {
                $this->warnings[] = 'express: the handler of '.$method.' /'.ltrim($uri, '/').' in mapin.routes, '.$handlerText.', is not a function of the graph. Write it as path#name, the path relative to the project.';
            }
            if ($handlerKey !== null) {
                $this->edges[] = new Edge(EdgeType::RoutesTo, $key, $handlerKey, null, null, Resolution::StaticCall, 1.0, ['declared' => true]);
            }
            $this->nodes[$key] = new Node(NodeType::Route, $method.' /'.ltrim($uri, '/'), $key, null, null, array_filter([
                'origin' => 'declared',
                'methods' => [$method],
                'middleware' => array_values(array_filter((array) ($route['middleware'] ?? []), 'is_string')),
                'action' => $handlerText,
                'name' => is_string($route['name'] ?? null) ? $route['name'] : null,
            ], static fn ($v): bool => $v !== null && $v !== []));
        }
    }

    /** `src/webhook.js#handleEvent`: the function of that name the module declares or exports. */
    private function declaredHandler(string $handler): ?string
    {
        $hash = strrpos($handler, '#');
        if ($hash === false) {
            return null;
        }
        $path = (string) preg_replace('#^(\./)+#', '', substr($handler, 0, $hash));
        $name = substr($handler, $hash + 1);
        foreach ([JsSymbolReader::functionKey($path, $name), str_contains($name, '::') ? 'method:'.$path.'#'.$name : null] as $key) {
            if ($key !== null && $this->store->findNodeByKey($key) !== null) {
                return $key;
            }
        }
        if ($this->store->findNodeByKey(Key::file($path)) === null) {
            return null;
        }
        $found = $this->symbols->exported($path, $name);

        return self::isFunction($found) ? (string) $found['key'] : null;
    }

    private function unresolved(string $path, int $line, string $kind, string $expression, ?string $member): void
    {
        // A router mounted twice would report the same thing twice.
        $key = implode('|', [$path, $line, $kind, $expression, $member]);
        if (isset($this->reported[$key])) {
            return;
        }
        $this->reported[$key] = true;
        $this->unresolved[$path][] = new UnresolvedRow($path, $line, $kind, self::shortened($expression), 'express', $member);
    }

    /** A path under a mount, the way Express joins them: `/api` and `/staff` make `/api/staff`. */
    private static function join(string $prefix, string $path): string
    {
        $joined = rtrim($prefix, '/').'/'.ltrim($path, '/');
        $joined = rtrim($joined, '/');

        return $joined === '' ? '/' : $joined;
    }

    /** Whether a route at `$uri` is under the path a middleware was registered at. */
    private static function under(string $uri, string $scope): bool
    {
        $scope = rtrim($scope, '/');

        return $scope === '' || $uri === $scope || str_starts_with($uri, $scope.'/');
    }

    private static function shortened(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', trim($text));

        return mb_strlen($text, 'UTF-8') > 120 ? mb_substr($text, 0, 117, 'UTF-8').'...' : $text;
    }
}
