<?php

declare(strict_types=1);

namespace Mapin\Extract\Routes;

use Illuminate\Routing\Route as IlluminateRoute;
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Contracts\Fragment;
use Mapin\Extract\SymbolIndex;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;

/**
 * Reads the booted router's route collection directly - not a per-file extractor like PhpExtractor
 * (SPEC.md's own extractor table lists its input as "booted router", not a set of files). Cheap
 * enough (iterating already-registered Route objects, no parsing) that BuildRunner re-runs it on
 * every build a booted context is available for, rather than trying to hash-diff it.
 */
final class RouteExtractor
{
    public function requiresBoot(): bool
    {
        return true;
    }

    public function extract(ExtractionContext $ctx, SymbolIndex $index): Fragment
    {
        if ($ctx->router === null) {
            return new Fragment;
        }

        $routes = $ctx->router->getRoutes();
        if (! $routes instanceof \Traversable) {
            // The interface does not require it, but every real Laravel router returns a
            // RouteCollection, which does (Countable, IteratorAggregate) - this is a real, cheap
            // safety check, not a formality to satisfy static analysis.
            return new Fragment;
        }

        $nodes = [];
        $edges = [];
        $middlewareNodes = [];
        $middlewareAliases = $ctx->router->getMiddleware();
        /** @var array<string, array{error: string, routes: string[]}> $unreadable controller class => why and which routes */
        $unreadable = [];

        foreach ($routes as $route) {
            /** @var IlluminateRoute $route */
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $method = $methods[0] ?? $route->methods()[0] ?? 'GET';
            $uri = $route->uri();
            $routeKey = Key::route($method, $uri);

            $action = $route->getActionName();
            $middlewareComplete = true;
            try {
                $middleware = $route->gatherMiddleware();
            } catch (\Throwable $e) {
                // Laravel builds the controller to ask for the middleware its constructor declares
                // ($this->middleware()), and a constructor can do anything: read a setting from the
                // database, resolve a service that does. Against an app with an empty or missing
                // database that throws, and before this it took the whole build down with it (a
                // real open-source app crashed on its login controller, found 2026-12-15).
                // `php artisan route:list` fails on the same apps. The route's own middleware
                // is still known; only the constructor's is lost, and the warning says where.
                $middleware = $route->middleware();
                $middlewareComplete = false;
                $class = ltrim(explode('@', $action, 2)[0], '\\');
                $unreadable[$class] ??= ['error' => $this->describe($e), 'routes' => []];
                $unreadable[$class]['routes'][] = $method.' /'.ltrim($uri, '/');
            }

            $meta = [
                'name' => $route->getName(),
                'action' => $action,
                'middleware' => $middleware,
                'domain' => $route->getDomain(),
                'methods' => $methods,
            ];
            if (! $middlewareComplete) {
                $meta['middleware_incomplete'] = true;
            }
            // `Route::view('/about', 'pages.about')` has no controller: the view is a default of the
            // route itself, and the functional layer needs it (SPEC.md section 4.3).
            $defaultView = $route->defaults['view'] ?? null;
            if (ltrim($action, '\\') === 'Illuminate\\Routing\\ViewController' && is_string($defaultView)) {
                $meta['view'] = $defaultView;
            }
            $nodes[] = new Node(NodeType::Route, $method.' /'.ltrim($uri, '/'), $routeKey, meta: $meta);

            $target = $this->controllerTarget($action, $index);
            if ($target !== null) {
                $edges[] = new Edge(EdgeType::RoutesTo, $routeKey, $target);
            }

            foreach ($middleware as $alias) {
                if (! is_string($alias)) {
                    // Route::middleware() also accepts a Closure or a middleware object directly,
                    // not just registered string aliases - real code does this (found while
                    // validating against a real application's full route table, not the fixture
                    // app, which only ever exercised string aliases). Neither has a name stable
                    // across builds to key a graph node on, so there is nothing meaningful to record.
                    continue;
                }
                $resolvedClass = $middlewareAliases[$alias] ?? (str_contains($alias, ':') ? ($middlewareAliases[explode(':', $alias, 2)[0]] ?? null) : null);
                $middlewareKey = Key::middleware($alias);
                // Keyed by $middlewareKey, not pushed - the same alias is used by many routes, and a
                // route count's worth of duplicate Node objects for one real middleware inflated the
                // build report's node count by ~11,000 on a real application (found 2026-09-08),
                // even though upsertNodes() already collapsed them to the correct single row.
                $middlewareNodes[$middlewareKey] = new Node(NodeType::Middleware, $alias, $middlewareKey, meta: array_filter(['class' => $resolvedClass]));
                $edges[] = new Edge(EdgeType::UsesMiddleware, $routeKey, $middlewareKey);
            }
        }

        return new Fragment([...$nodes, ...array_values($middlewareNodes)], $edges, $this->warningsFor($unreadable));
    }

    /**
     * One warning per controller, not per route: a login controller alone serves a dozen routes.
     * Every warning starts with "routes: " so the store can tell them apart from per-file ones
     * and drop them on the next build that reads the router without them.
     *
     * @param  array<string, array{error: string, routes: string[]}>  $unreadable
     * @return string[]
     */
    private function warningsFor(array $unreadable): array
    {
        ksort($unreadable);
        $warnings = [];
        foreach ($unreadable as $class => $info) {
            $routes = $info['routes'];
            sort($routes);
            $shown = array_slice($routes, 0, 5);
            $more = count($routes) - count($shown);
            $warnings[] = sprintf(
                'routes: %s could not be built to read the middleware its constructor declares (%s). %d %s only the middleware declared on the route itself: %s%s. To get the rest, declare it with %s, which Mapin reads without building the controller, or build against a database the constructor can read.',
                $class,
                $info['error'],
                count($routes),
                count($routes) === 1 ? 'route keeps' : 'routes keep',
                implode(', ', $shown),
                $more > 0 ? " and {$more} more" : '',
                'HasMiddleware::middleware()',
            );
        }

        return $warnings;
    }

    /**
     * The exception class and the first line of its message, without what a database error adds
     * after it (connection name, the SQL and its bindings): warnings are exported to a file that
     * hosts commit (`mapin:warnings`), and bound values can be real data.
     */
    private function describe(\Throwable $e): string
    {
        $message = strtok($e->getMessage(), "\n");
        $message = is_string($message) ? $message : '';
        $cut = strpos($message, ' (Connection: ');
        if ($cut !== false) {
            $message = substr($message, 0, $cut);
        }
        if (strlen($message) > 160) {
            $message = substr($message, 0, 157).'...';
        }

        return (new \ReflectionClass($e))->getShortName().($message !== '' ? ': '.$message : '');
    }

    private function controllerTarget(string $action, SymbolIndex $index): ?string
    {
        if ($action === 'Closure') {
            return null;
        }
        if (str_contains($action, '@')) {
            [$controller, $method] = explode('@', $action, 2);
            $controller = ltrim($controller, '\\');
        } else {
            // An invokable controller: Route::get(..., SomeController::class) with no explicit
            // method - Laravel calls __invoke() on it, and getActionName() reports just the bare
            // class name here, the same shape a Closure action can take in other Laravel versions
            // (ruled out above) - isProject()+findMethod() below reject anything that isn't a real
            // project class with an __invoke method, so a genuine Closure never falls through here.
            $controller = ltrim($action, '\\');
            $method = '__invoke';
        }
        if (! $index->isProject($controller)) {
            return null;
        }
        $found = $index->findMethod($controller, $method);
        if ($found === null || ! $index->isProject($found[0])) {
            return null;
        }

        return Key::method($found[0], $found[1]['name']);
    }
}
