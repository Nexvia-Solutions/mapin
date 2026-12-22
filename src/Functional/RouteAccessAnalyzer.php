<?php

declare(strict_types=1);

namespace Mapin\Functional;

use Mapin\Access\AccessCheckDetector;
use Mapin\Functional\Contracts\AccessProvider;
use Mapin\Store\SqliteStore;

/**
 * What protects each route (SPEC.md section 4.4). For every route, GET or not, it collects every
 * access control the graph can show and says where it came from:
 *
 * - the route's own middleware, read by the access providers (and the controller's, which the
 *   router never lists: `$this->middleware()` in a constructor);
 * - the checks written in the handler, and in the methods it calls (`handler_depth` hops, one by
 *   default, the same reach the screens use to find their view);
 * - the checks of the controller's constructor that run for the route: those inside a closure given
 *   to `$this->middleware()` (with its `only` and `except`), and those written in the constructor
 *   itself when the constructor runs after the route's middleware (see constructorRunsAfterMiddleware());
 * - for a screen, the checks the view itself makes (`@can`, `hasRole` in a template), kept apart:
 *   they hide a button, they do not stop a request.
 *
 * A control counts as protecting the route when it can stop the request: it comes from middleware,
 * or its `guard` is `strict` or `branch` (see ReferenceVisitor::guardKind()). A check that is only
 * a returned or stored value is `weak`: listed, and not counted. The result says "a control is
 * reachable from the handler", which is the most a static reading can say; it does not prove that
 * every path through the handler goes through it.
 */
final class RouteAccessAnalyzer
{
    /** A callee reached for a hop is only trusted at or above this confidence (SPEC.md 3.3). */
    private const MIN_CONFIDENCE = 0.8;

    /** Middleware that only authenticates or shapes the request: never an access control. */
    private const DEFAULT_AUTHENTICATION = [
        'web', 'api', 'auth', 'auth.basic', 'auth.session', 'guest', 'verified', 'throttle', 'signed', 'password.confirm',
        'cache.headers', 'bindings', 'precognitive', 'authenticate', 'authenticatesession', 'ensureemailisverified',
        'throttlerequests', 'validatesignature', 'requirepassword', 'substitutebindings', 'redirectifauthenticated',
    ];

    /** @var array<int, array<int, array<string,mixed>>> from node id => checks written in that node */
    private array $checksByNode = [];

    /** @var array<int, array<string,mixed>> method node id => controller middleware declared in it */
    private array $controllerMiddleware = [];

    /** @var array<string, string[]> class key => keys of the classes it extends, nearest first */
    private array $ancestors = [];

    /** @var array<string, bool> class key => whether its constructor runs after the route's middleware */
    private array $afterMiddleware = [];

    /** Tells a declared check method (`hasModuleAccess`, an overridden `can`) whose body the walk does not enter. */
    private readonly AccessCheckDetector $checkMethods;

    private \PDOStatement $metaOf;

    private \PDOStatement $callees;

    private \PDOStatement $constructorOf;

    private \PDOStatement $parentOf;

    private \PDOStatement $viewFile;

    private \PDOStatement $includesOf;

    private readonly \PDO $pdo;

    /**
     * @param  AccessProvider[]  $providers
     * @param  array<string,mixed>  $settings  `config('mapin.authorization')`
     */
    public function __construct(
        SqliteStore $store,
        private readonly array $providers,
        private readonly array $settings = [],
    ) {
        $this->pdo = $store->pdo();
        $this->checkMethods = new AccessCheckDetector((array) ($settings['calls'] ?? []));
    }

    /**
     * @param  array<string, array<string,mixed>>  $routes  every route: key, id, method, uri, name, middleware, action, handler, and for an Express route its origin and controls
     * @param  array<string, string[]>  $viewsByRoute  route key => names of the views its screen renders
     * @return array{routes: array<string, array<string,mixed>>, provider_errors: string[]}
     */
    public function analyze(array $routes, array $viewsByRoute): array
    {
        $this->loadChecks();
        $this->prepare();

        $depth = max(0, (int) ($this->settings['handler_depth'] ?? 1));
        $errors = [];
        $result = [];

        foreach ($routes as $key => $route) {
            $handler = $route['handler'];
            $handlerMethod = $handler !== null && preg_match('/::([^:]+)$/', $handler, $m) === 1 ? $m[1] : null;
            $controller = $handler !== null ? $this->controllerMiddlewareFor($handler, (string) $handlerMethod) : [];

            $middleware = [...$route['middleware'], ...array_map(static fn (array $c): string => $c['name'], $controller)];
            $info = new RouteInfo($route['method'], $route['uri'], $route['name'], $middleware, $route['action']);

            $controls = [];
            $handled = [];
            foreach ($this->providers as $provider) {
                try {
                    $access = $provider->accessFor($info);
                } catch (\Throwable $e) {
                    $errors[$provider::class] = $e->getMessage();

                    continue;
                }
                foreach ($access->modules as $module) {
                    $controls[] = $this->control('module', $module->slug, $module->mechanism, 'middleware', 'middleware', source: $module->label);
                }
                foreach ($access->permissions as $permission) {
                    $controls[] = $this->control('permission', $permission->name, $permission->mechanism, 'middleware', 'middleware', source: $permission->source, label: $permission->label, parent: $permission->parent);
                }
                foreach ($access->roles as $role) {
                    $controls[] = $this->control('role', $role->name, $role->mechanism, 'middleware', 'middleware', source: $role->source);
                }
                $handled = [...$handled, ...$access->handledMiddleware];
            }
            // An Express middleware that is a check `mapin.authorization.calls` declares
            // (`requireRight('x')`): read when the routes were put together (SPEC.md 4.10).
            // One registered under a top-level `if` only runs when the condition holds: weak.
            foreach ($route['controls'] ?? [] as $control) {
                $controls[] = $this->control((string) $control['kind'], (string) $control['name'], 'middleware:'.$control['via'], isset($control['when']) ? 'when' : 'middleware', 'middleware', source: $control['middleware'] ?? null);
                $handled[] = (string) ($control['middleware'] ?? '');
            }

            $unclassified = [];
            foreach ($middleware as $name) {
                $kind = $this->classify($name, $handled, ($route['origin'] ?? null) === 'express');
                if ($kind === 'access') {
                    $controls[] = $this->control('middleware', $name, 'middleware:'.$this->baseName($name), 'middleware', 'middleware');
                } elseif ($kind === 'unclassified') {
                    $unclassified[] = $name;
                }
            }

            if ($handler !== null) {
                foreach ($this->handlerChecks($handler, $depth) as $check) {
                    $controls[] = $check;
                }
                foreach ($this->constructorChecks($handler, (string) $handlerMethod, $depth) as $check) {
                    $controls[] = $check;
                }
            }

            $ui = [];
            foreach ($viewsByRoute[$key] ?? [] as $view) {
                foreach ($this->viewChecks($view) as $check) {
                    $ui[] = $check;
                }
            }

            $result[$key] = $this->assemble($route, $controls, $ui, $unclassified);
        }

        return ['routes' => $result, 'provider_errors' => array_map(static fn (string $class, string $message): string => $class.': '.$message, array_keys($errors), array_values($errors))];
    }

    /**
     * @param  array<string,mixed>  $route
     * @param  array<int, array<string,mixed>>  $controls
     * @param  array<int, array<string,mixed>>  $ui
     * @param  string[]  $unclassified
     * @return array<string,mixed>
     */
    private function assemble(array $route, array $controls, array $ui, array $unclassified): array
    {
        $unique = [];
        foreach ($controls as $control) {
            $unique[implode('|', [$control['kind'], $control['name'], $control['mechanism'], $control['through'], $control['line'] ?? 0])] ??= $control;
        }
        $controls = array_values($unique);

        $blocking = array_values(array_filter($controls, static fn (array $c): bool => ! in_array($c['guard'], ['value', 'when'], true)));
        $weak = array_values(array_filter($controls, static fn (array $c): bool => in_array($c['guard'], ['value', 'when'], true)));

        return [
            'route' => $route['key'],
            'method' => $route['method'],
            'methods' => $route['methods'],
            'uri' => '/'.ltrim($route['uri'], '/'),
            'name' => $route['name'],
            'handler' => $route['handler'],
            'middleware' => $route['middleware'],
            'controls' => $blocking,
            'weak' => $weak,
            'ui' => $ui,
            'unclassified_middleware' => array_values(array_unique($unclassified)),
            'protected' => $blocking !== [],
        ];
    }

    private function loadChecks(): void
    {
        $this->checksByNode = [];
        $this->controllerMiddleware = [];
        $rows = $this->pdo->query(
            "SELECT e.type, e.from_id, e.line, e.meta, t.key AS target, t.type AS target_type, f.path
             FROM edges e JOIN nodes t ON t.id = e.to_id LEFT JOIN files f ON f.id = e.file_id
             WHERE e.type IN ('checks_permission', 'checks_role') OR (e.type = 'uses_middleware' AND e.file_id IS NOT NULL)",
        );
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $fromId = (int) $row['from_id'];
            if ($row['type'] === 'uses_middleware') {
                $this->controllerMiddleware[$fromId][] = [
                    'name' => substr($row['target'], strlen('middleware:')),
                    'only' => (array) ($meta['only'] ?? []),
                    'except' => (array) ($meta['except'] ?? []),
                ];

                continue;
            }
            $targetKey = (string) $row['target'];
            $kind = match (true) {
                $row['type'] === 'checks_role' => 'role',
                $targetKey === 'permission:(dynamic)' => 'dynamic',
                $row['target_type'] === 'module' => 'module',
                default => 'permission',
            };
            $this->checksByNode[$fromId][] = [
                'kind' => $kind,
                'name' => $kind === 'dynamic' ? (string) ($meta['expr'] ?? '') : substr($targetKey, strpos($targetKey, ':') + 1),
                'mechanism' => (string) ($meta['mechanism'] ?? 'unknown'),
                'guard' => (string) ($meta['guard'] ?? 'value'),
                'action' => $meta['action'] ?? null,
                'ui' => (bool) ($meta['ui'] ?? false),
                'scope' => self::scopeOf($meta),
                'answers' => (bool) ($meta['answers'] ?? false),
                'file' => $row['path'],
                'line' => $row['line'] !== null ? (int) $row['line'] : null,
            ];
        }
    }

    private function prepare(): void
    {
        $this->callees = $this->pdo->prepare(
            "SELECT t.id, t.key, e.meta FROM edges e JOIN nodes t ON t.id = e.to_id
             WHERE e.type = 'calls' AND e.from_id = ? AND t.type = 'method' AND (e.confidence IS NULL OR e.confidence >= ?)
             ORDER BY t.key",
        );
        $this->constructorOf = $this->pdo->prepare('SELECT id FROM nodes WHERE key = ?');
        $this->metaOf = $this->pdo->prepare('SELECT meta FROM nodes WHERE key = ?');
        $this->parentOf = $this->pdo->prepare("SELECT t.key FROM edges e JOIN nodes c ON c.id = e.from_id JOIN nodes t ON t.id = e.to_id WHERE e.type = 'extends' AND c.key = ?");
        $this->viewFile = $this->pdo->prepare(
            "SELECT src.id FROM nodes v JOIN edges e ON e.to_id = v.id AND e.type = 'declares'
             JOIN nodes src ON src.id = e.from_id AND src.type = 'file' WHERE v.key = ?",
        );
        $this->includesOf = $this->pdo->prepare(
            "SELECT t.key, e.meta FROM edges e JOIN nodes v ON v.id = e.from_id JOIN nodes t ON t.id = e.to_id
             WHERE e.type = 'includes' AND v.key = ?",
        );
    }

    /**
     * Controller middleware that applies to this method: the constructors of the controller and
     * of its ancestors, minus what `only` and `except` leave out.
     *
     * @return array<int, array{name:string}>
     */
    private function controllerMiddlewareFor(string $handlerKey, string $method): array
    {
        if (! preg_match('/^method:(.*)::[^:]+$/', $handlerKey, $m)) {
            return [];
        }
        $found = [];
        foreach ([$m[1], ...$this->ancestorsOf('class:'.$m[1])] as $index => $classOrKey) {
            $classKey = $index === 0 ? 'class:'.$classOrKey : $classOrKey;
            $this->constructorOf->execute(['method:'.substr($classKey, strlen('class:')).'::__construct']);
            $id = $this->constructorOf->fetchColumn();
            foreach ($id !== false ? ($this->controllerMiddleware[(int) $id] ?? []) : [] as $declared) {
                if ($declared['only'] !== [] && ! in_array($method, $declared['only'], true)) {
                    continue;
                }
                if (in_array($method, $declared['except'], true)) {
                    continue;
                }
                $found[] = ['name' => $declared['name']];
            }
        }

        return $found;
    }

    /** @return string[] */
    private function ancestorsOf(string $classKey, int $guard = 0): array
    {
        if (isset($this->ancestors[$classKey])) {
            return $this->ancestors[$classKey];
        }
        $result = [];
        if ($guard < 10) {
            $this->parentOf->execute([$classKey]);
            foreach ($this->parentOf->fetchAll(\PDO::FETCH_COLUMN) as $parent) {
                $result = [...$result, $parent, ...$this->ancestorsOf($parent, $guard + 1)];
            }
        }

        return $this->ancestors[$classKey] = array_values(array_unique($result));
    }

    /**
     * The checks written in the handler and in what it calls.
     *
     * @return array<int, array<string,mixed>>
     */
    private function handlerChecks(string $handlerKey, int $depth): array
    {
        $this->constructorOf->execute([$handlerKey]);
        $start = $this->constructorOf->fetchColumn();

        return $start === false ? [] : $this->walk((int) $start, $handlerKey, $depth, null);
    }

    /**
     * The checks of the constructors of the controller and of its ancestors that run for this method.
     *
     * @return array<int, array<string,mixed>>
     */
    private function constructorChecks(string $handlerKey, string $method, int $depth): array
    {
        if (! preg_match('/^method:(.*)::[^:]+$/', $handlerKey, $m)) {
            return [];
        }
        $classKey = 'class:'.$m[1];
        $whole = $this->constructorRunsAfterMiddleware($classKey);
        $found = [];
        foreach ([$classKey, ...$this->ancestorsOf($classKey)] as $key) {
            $constructorKey = 'method:'.substr($key, strlen('class:')).'::__construct';
            $this->constructorOf->execute([$constructorKey]);
            $id = $this->constructorOf->fetchColumn();
            if ($id !== false) {
                $found = [...$found, ...$this->walk((int) $id, $constructorKey, $depth, ['method' => $method, 'whole' => $whole])];
            }
        }

        return $found;
    }

    /**
     * Walks `calls` edges from a start node and collects the checks it meets, `$depth` hops away at most.
     * Each step carries the gate of the call that reached it: `strict` at the start, then the call
     * site's own (see ReferenceVisitor::callGate()), or null when a call's result decides nothing.
     * A call made inside `abort_if()` (strict) stops the request however its caller was reached,
     * so it keeps `strict` even under a step with no gate.
     *
     * For a constructor, `$constructor` has the route's method (what a closure middleware's `only` and
     * `except` are checked against) and whether what is written in the constructor itself counts too.
     *
     * @param  array{method: string, whole: bool}|null  $constructor
     * @return array<int, array<string,mixed>>
     */
    private function walk(int $start, string $startKey, int $depth, ?array $constructor): array
    {
        $found = [];
        $seen = [$start => true];
        $frontier = [[$start, $startKey, 'strict']];
        for ($hop = 0; $hop <= $depth; $hop++) {
            $next = [];
            foreach ($frontier as [$id, $key, $gate]) {
                foreach ($this->checksByNode[$id] ?? [] as $check) {
                    // A controller middleware Mapin cannot read is a declaration, not a check of the constructor.
                    if ($check['ui'] || $check['mechanism'] === 'controller_middleware'
                        || ($hop === 0 && $constructor !== null && ! $this->appliesFromConstructor($check['scope'], $constructor))) {
                        continue;
                    }
                    // A helper that only returns the answer is the caller's guard when the caller acts on
                    // it, and weak when it does not. So is a branch that only decides what a helper answers.
                    $answer = $check['guard'] === 'value' || ($check['guard'] === 'branch' && $check['answers']);
                    $guard = $answer && $hop > 0 ? ($gate ?? 'value') : $check['guard'];
                    $found[] = $this->control($check['kind'], $check['name'], $check['mechanism'], $guard, $this->via($hop, $constructor !== null), $key, $check['file'], $check['line'], $check['action']);
                }
                if ($hop === $depth) {
                    continue;
                }
                $this->callees->execute([$id, self::MIN_CONFIDENCE]);
                $gates = [];
                $callees = [];
                foreach ($this->callees->fetchAll(\PDO::FETCH_ASSOC) as $callee) {
                    $meta = json_decode((string) ($callee['meta'] ?? ''), true) ?? [];
                    if ($hop === 0 && $constructor !== null && ! $this->appliesFromConstructor(self::scopeOf($meta), $constructor)) {
                        continue;
                    }
                    $calleeId = (int) $callee['id'];
                    $callees[$calleeId] = (string) $callee['key'];
                    $edgeGate = $meta['gate'] ?? null;
                    if ($edgeGate !== null && ($gates[$calleeId] ?? null) !== 'strict') {
                        $gates[$calleeId] = $edgeGate;
                    }
                }
                foreach ($callees as $calleeId => $calleeKey) {
                    if (isset($seen[$calleeId])) {
                        continue;
                    }
                    $seen[$calleeId] = true;
                    // A declared check is read where it is called; its body is how it answers, not another check.
                    if (preg_match('/^method:(.*)::([^:]+)$/', $calleeKey, $m) === 1 && $this->checkMethods->isCheckMethod($m[1], $m[2])) {
                        continue;
                    }
                    $edgeGate = $gates[$calleeId] ?? null;
                    $next[] = [$calleeId, $calleeKey, $edgeGate === 'strict' ? 'strict' : ($gate !== null ? $edgeGate : null)];
                }
            }
            $frontier = $next;
        }

        return $found;
    }

    /**
     * `$scope` is a closure middleware's, or null for what is written in the constructor itself.
     *
     * @param  array{only: string[], except: string[]}|null  $scope
     * @param  array{method: string, whole: bool}  $constructor
     */
    private function appliesFromConstructor(?array $scope, array $constructor): bool
    {
        if ($scope === null) {
            return $constructor['whole'];
        }

        return ($scope['only'] === [] || in_array($constructor['method'], $scope['only'], true))
            && ! in_array($constructor['method'], $scope['except'], true);
    }

    /**
     * @param  array<string,mixed>  $meta  an edge's meta
     * @return array{only: string[], except: string[]}|null
     */
    private static function scopeOf(array $meta): ?array
    {
        return ($meta['scope'] ?? null) === 'controller'
            ? ['only' => (array) ($meta['only'] ?? []), 'except' => (array) ($meta['except'] ?? [])]
            : null;
    }

    private function via(int $hop, bool $fromConstructor): string
    {
        if ($fromConstructor) {
            return $hop === 0 ? 'controller' : 'controller_hop_'.$hop;
        }

        return $hop === 0 ? 'handler' : ($hop === 1 ? 'one_hop' : 'hop_'.$hop);
    }

    /**
     * Whether the route's middleware has run (so the user is known) when the constructor runs. The
     * router builds a controller before the middleware only to ask it for its own: when the controller
     * has `getMiddleware()` (it extends `Illuminate\Routing\Controller`) and does not implement
     * `HasMiddleware`, whose middleware is static. Any other controller is built when the route is
     * dispatched, after the middleware. Unknown (a class in the chain that is not in the graph): no.
     */
    private function constructorRunsAfterMiddleware(string $classKey): bool
    {
        if (isset($this->afterMiddleware[$classKey])) {
            return $this->afterMiddleware[$classKey];
        }
        $hasGetMiddleware = false;
        $chain = [$classKey, ...$this->ancestorsOf($classKey)];
        foreach ($chain as $index => $key) {
            $this->metaOf->execute([$key]);
            $meta = json_decode((string) $this->metaOf->fetchColumn(), true);
            if (! is_array($meta)) {
                return $this->afterMiddleware[$classKey] = false;
            }
            foreach ((array) ($meta['interfaces'] ?? []) as $interface) {
                if (is_string($interface) && strtolower(ltrim($interface, '\\')) === 'illuminate\routing\controllers\hasmiddleware') {
                    return $this->afterMiddleware[$classKey] = true;
                }
            }
            $methods = (array) ($meta['methods'] ?? []);
            $this->constructorOf->execute(['method:'.substr($key, strlen('class:')).'::getMiddleware']);
            $hasGetMiddleware = $hasGetMiddleware || isset($methods['getmiddleware']) || $this->constructorOf->fetchColumn() !== false;
            if ($index === count($chain) - 1 && is_string($meta['parent'] ?? null) && $meta['parent'] !== '') {
                return $this->afterMiddleware[$classKey] = false;
            }
        }

        return $this->afterMiddleware[$classKey] = ! $hasGetMiddleware;
    }

    /**
     * The checks a view makes, with the partials it includes (three levels; the layout it extends
     * is left out, it is shared by every page).
     *
     * @return array<int, array<string,mixed>>
     */
    private function viewChecks(string $viewName): array
    {
        $found = [];
        $seen = [];
        $queue = [[$viewName, 0]];
        while ($queue !== []) {
            [$name, $level] = array_shift($queue);
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $this->viewFile->execute(['view:'.$name]);
            foreach ($this->viewFile->fetchAll(\PDO::FETCH_COLUMN) as $fileId) {
                foreach ($this->checksByNode[(int) $fileId] ?? [] as $check) {
                    $found[] = $this->control($check['kind'], $check['name'], $check['mechanism'], $check['guard'], $level === 0 ? 'view' : 'partial', 'view:'.$name, $check['file'], $check['line'], $check['action']);
                }
            }
            if ($level >= 3) {
                continue;
            }
            $this->includesOf->execute(['view:'.$name]);
            foreach ($this->includesOf->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
                if (($meta['directive'] ?? null) !== 'extends') {
                    $queue[] = [substr($row['key'], strlen('view:')), $level + 1];
                }
            }
        }

        return $found;
    }

    /** @return array<string,mixed> */
    private function control(string $kind, string $name, string $mechanism, string $guard, string $via, ?string $through = null, ?string $file = null, ?int $line = null, ?string $action = null, ?string $source = null, ?string $label = null, ?string $parent = null): array
    {
        return [
            'kind' => $kind,
            'name' => $name,
            'mechanism' => $mechanism,
            'guard' => $guard,
            'via' => $via,
            'through' => $through ?? 'route',
            'file' => $file,
            'line' => $line,
            'action' => $action,
            'source' => $source,
        ] + array_filter(['label' => $label, 'parent' => $parent], static fn (?string $v): bool => $v !== null);
    }

    /** `access` (a control by itself), `authentication`, `handled` (a provider read it) or `unclassified`. */
    /** @param string[] $handled */
    private function classify(string $middleware, array $handled, bool $express = false): string
    {
        if (in_array($middleware, $handled, true)) {
            return 'handled';
        }
        $base = strtolower($this->baseName($middleware));
        $short = strtolower(substr($base, (int) strrpos('\\'.$base, '\\')));
        if ($express) {
            // An Express middleware is listed as the code names it: `auth.requireUser`,
            // `requireRight("x")`. It is classified by the function's own name.
            $base = strtolower((string) preg_replace('/\s*\(.*$/s', '', $middleware));
            $short = substr($base, (int) strrpos('.'.$base, '.'));
        }
        $authentication = [...self::DEFAULT_AUTHENTICATION, ...array_map('strtolower', (array) ($this->settings['authentication_middleware'] ?? []))];
        if (in_array($base, $authentication, true) || in_array($short, $authentication, true)) {
            return 'authentication';
        }
        $access = array_map('strtolower', (array) ($this->settings['access_middleware'] ?? []));
        if (in_array($base, $access, true) || in_array($short, $access, true)) {
            return 'access';
        }

        return 'unclassified';
    }

    private function baseName(string $middleware): string
    {
        $colon = strpos($middleware, ':');

        return $colon === false ? $middleware : substr($middleware, 0, $colon);
    }
}
