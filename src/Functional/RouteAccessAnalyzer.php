<?php

declare(strict_types=1);

namespace Mapin\Functional;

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
    }

    /**
     * @param  array<string, array<string,mixed>>  $routes  every route: key, id, method, uri, name, middleware, action, handler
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

            $unclassified = [];
            foreach ($middleware as $name) {
                $kind = $this->classify($name, $handled);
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

        $blocking = array_values(array_filter($controls, static fn (array $c): bool => $c['guard'] !== 'value'));
        $weak = array_values(array_filter($controls, static fn (array $c): bool => $c['guard'] === 'value'));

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
        if ($start === false) {
            return [];
        }

        $found = [];
        $seen = [(int) $start => true];
        // Each step carries the gate of the call that reached it: `strict` at the handler itself, then
        // the call site's own (see ReferenceVisitor::callGate()), or null when a call's result decides nothing.
        $frontier = [[(int) $start, $handlerKey, 'strict']];
        for ($hop = 0; $hop <= $depth; $hop++) {
            $next = [];
            foreach ($frontier as [$id, $key, $gate]) {
                foreach ($this->checksByNode[$id] ?? [] as $check) {
                    if ($check['ui']) {
                        continue;
                    }
                    // A helper that only returns the answer is the caller's guard when the caller acts on it.
                    $guard = $check['guard'] === 'value' && $gate !== null && $hop > 0 ? $gate : $check['guard'];
                    $found[] = $this->control($check['kind'], $check['name'], $check['mechanism'], $guard, $hop === 0 ? 'handler' : ($hop === 1 ? 'one_hop' : 'hop_'.$hop), $key, $check['file'], $check['line'], $check['action']);
                }
                if ($hop === $depth) {
                    continue;
                }
                $this->callees->execute([$id, self::MIN_CONFIDENCE]);
                $gates = [];
                $callees = [];
                foreach ($this->callees->fetchAll(\PDO::FETCH_ASSOC) as $callee) {
                    $calleeId = (int) $callee['id'];
                    $callees[$calleeId] = (string) $callee['key'];
                    $edgeGate = json_decode((string) ($callee['meta'] ?? ''), true)['gate'] ?? null;
                    if ($edgeGate !== null && ($gates[$calleeId] ?? null) !== 'strict') {
                        $gates[$calleeId] = $edgeGate;
                    }
                }
                foreach ($callees as $calleeId => $calleeKey) {
                    if (! isset($seen[$calleeId])) {
                        $seen[$calleeId] = true;
                        $next[] = [$calleeId, $calleeKey, $gate !== null ? ($gates[$calleeId] ?? null) : null];
                    }
                }
            }
            $frontier = $next;
        }

        return $found;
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
    private function classify(string $middleware, array $handled): string
    {
        if (in_array($middleware, $handled, true)) {
            return 'handled';
        }
        $base = strtolower($this->baseName($middleware));
        $short = strtolower(substr($base, (int) strrpos('\\'.$base, '\\')));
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
