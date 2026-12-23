<?php

declare(strict_types=1);

namespace Mapin\Functional;

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Arr;
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Functional\Contracts\AccessProvider;
use Mapin\Functional\Contracts\MenuProvider;
use Mapin\Functional\Script\ScriptModules;
use Mapin\Functional\Script\ScriptScreens;
use Mapin\Functional\Script\StoredRequests;
use Mapin\Functional\Surface\RouteIndex;
use Mapin\Functional\Surface\SurfaceReader;
use Mapin\Functional\Translation\ContainerTranslations;
use Mapin\Functional\Translation\FileTranslations;
use Mapin\Functional\Translation\Translations;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;
use Mapin\Store\SqliteStore;

/**
 * The functional layer (SPEC.md section 4.3): what the application shows its user, derived from
 * the graph the build just stored instead of from files, so it is rebuilt whole on every build,
 * the same way the route table is. Nothing here is incremental, and nothing needs to be: it reads
 * routes, handlers and rendered views that are already in the store, a few thousand rows, and
 * every node and edge it writes carries no file of its own.
 *
 * A screen is a GET route whose handler renders a view, directly or through one method it calls.
 * Menu entries, modules and permissions come only from the providers the host registered.
 *
 * Each screen also gets the fields and actions of its view (SPEC.md 4.4), read from the Blade
 * source and the views it includes: no field of a screen is stored by any file, so they too are
 * rebuilt whole on every build.
 */
final class FunctionalLayer
{
    /** A callee reached for one hop is only trusted at or above this confidence (SPEC.md 3.3). */
    private const ONE_HOP_MIN_CONFIDENCE = 0.8;

    /** How many unresolved menu entries the stored report keeps. The count is always complete. */
    private const REPORT_SAMPLE = 100;

    public const REPORT_META_KEY = 'functional_report';

    /** Where the per-route access analysis is kept (SPEC.md section 4.4), read by `mapin:access`. */
    public const ACCESS_META_KEY = 'access_report';

    private readonly \PDO $pdo;

    /**
     * @param  MenuProvider[]  $menuProviders
     * @param  AccessProvider[]  $accessProviders
     * @param  array<string,mixed>  $options  `authorization` (SPEC.md section 4.4), `locale`, `components` and `help_attributes`, see config/mapin.php
     */
    public function __construct(
        private readonly SqliteStore $store,
        private readonly string $root,
        private readonly array $menuProviders,
        private readonly array $accessProviders,
        private readonly TitleResolver $titles = new TitleResolver,
        private readonly array $options = [],
    ) {
        $this->pdo = $store->pdo();
    }

    /** @return array<string,mixed> the report that is also stored under REPORT_META_KEY; `nodes` and `edges` are what this call wrote */
    public function build(ExtractionContext $ctx): array
    {
        $report = ['nodes' => 0, 'edges' => 0, 'screens' => 0, 'screens_from_view' => 0, 'screens_from_menu' => 0, 'menu_items' => 0, 'menu_unresolved' => 0, 'menu_unresolved_sample' => [], 'provider_errors' => []];

        $routes = $this->getRoutes();
        $screens = $this->viewScreens($routes);
        $report['screens_from_view'] = count($screens);

        $menu = $this->collectMenu($ctx, $routes, $screens, $report);
        $report['menu_items'] = count($menu['items']);
        $report['screens_from_menu'] = count($menu['promoted']);
        $screens = [...$screens, ...$menu['promoted']];
        $report['screens'] = count($screens);

        $viewsByRoute = [];
        foreach ($screens as $screen) {
            $viewsByRoute[$screen['route_key']] = array_values(array_unique(array_map(static fn (array $v): string => $v['name'], $screen['views'])));
        }
        $analysis = (new RouteAccessAnalyzer($this->store, $this->accessProviders, (array) ($this->options['authorization'] ?? [])))->analyze($this->getRoutes(false), $viewsByRoute);
        foreach ($analysis['provider_errors'] as $error) {
            $report['provider_errors'][] = $error;
        }
        foreach ($screens as $screen) {
            if (isset($analysis['routes'][$screen['route_key']])) {
                $analysis['routes'][$screen['route_key']]['screen'] = ['key' => $screen['key'], 'title' => $screen['title'], 'view' => $screen['view']];
            }
        }
        $report['access'] = $this->accessSummary($analysis['routes']);
        $surfaces = $this->readSurfaces($screens, $ctx, $report);

        [$report['nodes'], $report['edges']] = $this->store->transaction(function () use ($screens, $menu, $analysis, $surfaces): array {
            $this->store->clearFunctionalData();

            return $this->write($screens, $menu['items'], $analysis['routes'], $surfaces);
        });

        $this->store->setMeta(self::REPORT_META_KEY, (string) json_encode($report));
        $this->store->setMeta(self::ACCESS_META_KEY, (string) json_encode(['routes' => array_values($analysis['routes'])], JSON_UNESCAPED_SLASHES));

        return $report;
    }

    /**
     * Every GET route node (or, with `$onlyGet` false, every route node), keyed by node key.
     *
     * @return array<string, array{id:int, key:string, method:string, methods:string[], uri:string, name:?string, middleware:string[], action:?string, view:?string, handler:?string}>
     */
    private function getRoutes(bool $onlyGet = true): array
    {
        $handlerOf = [];
        foreach ($this->pdo->query("SELECT e.from_id, t.key FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'routes_to'") ?: [] as $row) {
            $handlerOf[(int) $row['from_id']] = $row['key'];
        }

        $routes = [];
        $rows = $this->pdo->query("SELECT id, key, meta FROM nodes WHERE type = 'route' ORDER BY key");
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            if ($onlyGet && ! in_array('GET', (array) ($meta['methods'] ?? []), true)) {
                continue;
            }
            $uri = (string) preg_replace('/^\S+\s+\//', '', $row['key'], 1);
            $routes[$row['key']] = [
                'id' => (int) $row['id'],
                'key' => $row['key'],
                'method' => (string) preg_replace('/^route:(\S+)\s.*$/', '$1', $row['key']),
                'methods' => array_values(array_map('strval', (array) ($meta['methods'] ?? []))),
                'handler' => $handlerOf[(int) $row['id']] ?? null,
                'uri' => $uri,
                'name' => ($meta['name'] ?? null) !== null && $meta['name'] !== '' ? (string) $meta['name'] : null,
                'middleware' => array_values(array_filter((array) ($meta['middleware'] ?? []), 'is_string')),
                'action' => isset($meta['action']) ? (string) $meta['action'] : null,
                'view' => isset($meta['view']) && is_string($meta['view']) ? $meta['view'] : null,
                // Express and declared routes (SPEC.md section 4.10): where they come from, and the
                // checks their middleware makes, read when the routes were put together.
                'origin' => isset($meta['origin']) ? (string) $meta['origin'] : null,
                'controls' => array_values(array_filter((array) ($meta['controls'] ?? []), 'is_array')),
            ];
        }

        return $routes;
    }

    /**
     * Screens found the way the SPEC defines them: a GET route that ends in a rendered view.
     *
     * @param  array<string, array<string,mixed>>  $routes
     * @return array<string, array<string,mixed>> screen key => screen
     */
    private function viewScreens(array $routes): array
    {
        $handlers = [];
        foreach ($this->pdo->query("SELECT e.from_id, t.id, t.key FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'routes_to'") ?: [] as $row) {
            $handlers[(int) $row['from_id']] = ['id' => (int) $row['id'], 'key' => $row['key']];
        }

        /** @var array<int, array<int, array{name:string, key:string, line:int}>> $renders */
        $renders = [];
        foreach ($this->pdo->query("SELECT e.from_id, v.name, v.key, COALESCE(e.line, 0) AS line FROM edges e JOIN nodes v ON v.id = e.to_id WHERE e.type = 'renders' AND v.type = 'view' ORDER BY e.line") ?: [] as $row) {
            $renders[(int) $row['from_id']][] = ['name' => $row['name'], 'key' => $row['key'], 'line' => (int) $row['line']];
        }

        $callees = $this->pdo->prepare(
            "SELECT t.id FROM edges e JOIN nodes t ON t.id = e.to_id
             WHERE e.type = 'calls' AND e.from_id = ? AND t.type = 'method' AND (e.confidence IS NULL OR e.confidence >= ?)
             ORDER BY t.key",
        );

        $screens = [];
        $usedKeys = [];
        foreach ($routes as $route) {
            $handler = $handlers[$route['id']] ?? null;
            $views = [];
            if ($handler !== null) {
                foreach ($renders[$handler['id']] ?? [] as $view) {
                    $views[$view['name']] ??= ['name' => $view['name'], 'via' => 'handler'];
                }
                if ($views === []) {
                    $callees->execute([$handler['id'], self::ONE_HOP_MIN_CONFIDENCE]);
                    foreach ($callees->fetchAll(\PDO::FETCH_COLUMN) as $calleeId) {
                        foreach ($renders[(int) $calleeId] ?? [] as $view) {
                            $views[$view['name']] ??= ['name' => $view['name'], 'via' => 'one_hop'];
                        }
                    }
                }
            }
            $source = 'view';
            if ($views === [] && $route['view'] !== null) {
                $views[$route['view']] = ['name' => $route['view'], 'via' => 'route_view'];
                $source = 'route_view';
            }
            if ($views === []) {
                continue;
            }

            $screen = $this->screenFor($route, $handler['key'] ?? null, array_values($views), $source, $usedKeys);
            $screens[$screen['key']] = $screen;
        }

        return $screens;
    }

    /**
     * @param  array<string,mixed>  $route
     * @param  array<int, array{name:string, via:string}>  $views
     * @param  array<string,bool>  $usedKeys
     * @return array<string,mixed>
     */
    private function screenFor(array $route, ?string $handlerKey, array $views, string $source, array &$usedKeys): array
    {
        $key = Key::screen($route['name'] ?? 'GET /'.$route['uri']);
        if (isset($usedKeys[$key])) {
            // Two routes can carry the same name; the URI is what tells them apart.
            $key = Key::screen('GET /'.$route['uri']);
        }
        $usedKeys[$key] = true;

        $primary = $views[0]['name'] ?? null;
        $title = null;
        $layout = null;
        if ($primary !== null) {
            $title = $this->titleOf($primary);
            $layout = $this->layoutOf($primary);
        }

        return [
            'key' => $key,
            'route_key' => $route['key'],
            'route_name' => $route['name'],
            'uri' => '/'.$route['uri'],
            'title' => $title,
            'title_source' => $title !== null ? 'view' : null,
            'view' => $primary,
            'views' => $views,
            'layout' => $layout,
            'handler' => $handlerKey,
            'source' => $source,
            'middleware' => $route['middleware'],
            'action' => $route['action'],
        ];
    }

    private function titleOf(string $viewName): ?string
    {
        $path = $this->viewFile($viewName);
        if ($path === null) {
            return null;
        }
        $contents = @file_get_contents($this->root.'/'.$path);

        return $contents === false ? null : $this->titles->resolve($contents);
    }

    private function viewFile(string $viewName): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT f.path FROM nodes v JOIN files f ON f.id = v.file_id WHERE v.key = ?
             UNION
             SELECT SUBSTR(src.key, 6) FROM nodes v JOIN edges e ON e.to_id = v.id AND e.type = 'declares'
             JOIN nodes src ON src.id = e.from_id AND src.type = 'file' WHERE v.key = ?",
        );
        $key = Key::view($viewName);
        $stmt->execute([$key, $key]);
        $path = $stmt->fetchColumn();
        if (is_string($path) && $path !== '') {
            return $path;
        }

        // A view nothing in the graph points a file at (it is only rendered, never declared by a
        // Blade file Mapin read): the Laravel convention is the last resort.
        if (! str_contains($viewName, '::')) {
            $conventional = 'resources/views/'.str_replace('.', '/', $viewName).'.blade.php';
            if (is_file($this->root.'/'.$conventional)) {
                return $conventional;
            }
        }

        return null;
    }

    private function layoutOf(string $viewName): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT t.name, e.meta FROM edges e JOIN nodes v ON v.id = e.from_id JOIN nodes t ON t.id = e.to_id
             WHERE v.key = ? AND e.type = 'includes' ORDER BY e.line",
        );
        $stmt->execute([Key::view($viewName)]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            if (($meta['directive'] ?? null) === 'extends') {
                return $row['name'];
            }
        }

        return null;
    }

    /**
     * Runs every MenuProvider and turns the entries into menu items, working out which GET route
     * each one opens. A route that opens from the menu but did not qualify as a screen is promoted
     * to one (`source: menu`), because the menu is what the user sees: if it says "this is a page",
     * it is one, even when the controller reaches its view through code Mapin cannot follow.
     *
     * @param  array<string, array<string,mixed>>  $routes
     * @param  array<string, array<string,mixed>>  $screens
     * @param  array<string,mixed>  $report
     * @return array{items: array<string, array<string,mixed>>, promoted: array<string, array<string,mixed>>}
     */
    private function collectMenu(ExtractionContext $ctx, array $routes, array $screens, array &$report): array
    {
        $routeByName = [];
        $routeByUri = [];
        foreach ($routes as $route) {
            if ($route['name'] !== null) {
                $routeByName[$route['name']] ??= $route['key'];
            }
            $routeByUri[$route['uri']] ??= $route['key'];
        }
        $screenByRoute = [];
        foreach ($screens as $screen) {
            $screenByRoute[$screen['route_key']] = $screen['key'];
        }

        $items = [];
        $promoted = [];
        $usedScreenKeys = array_fill_keys(array_keys($screens), true);

        foreach ($this->menuProviders as $provider) {
            try {
                $entries = $provider->menu($ctx);
            } catch (\Throwable $e) {
                $report['provider_errors'][] = $provider::class.': '.$e->getMessage();

                continue;
            }

            $walk = function (array $entries, array $labels, array $slugs, ?string $parentKey) use (&$walk, &$items, &$promoted, &$screenByRoute, &$usedScreenKeys, &$report, $routes, $routeByName, $routeByUri): void {
                foreach (array_values($entries) as $index => $entry) {
                    /** @var MenuEntry $entry */
                    $itemLabels = [...$labels, $entry->label];
                    $itemSlugs = [...$slugs, Slug::of($entry->label)];
                    $key = Key::menuItem(implode('/', $itemSlugs));

                    // The same label under the same parent twice is the same item: a menu written as
                    // alternatives (one branch per condition) has to count once.
                    $items[$key] ??= [
                        'key' => $key,
                        'label' => $entry->label,
                        'path' => $itemLabels,
                        'order' => $index + 1,
                        'icon' => $entry->icon,
                        'route' => $entry->route,
                        'url' => $entry->url,
                        'parent' => $parentKey,
                        'opens' => [],
                    ];
                    $items[$key]['icon'] ??= $entry->icon;

                    $target = $this->menuTarget($entry, $routeByName, $routeByUri);
                    if ($target !== null) {
                        if (! isset($screenByRoute[$target])) {
                            $route = $routes[$target];
                            $screen = $this->screenFor($route, $this->handlerOf($route['id']), [], 'menu', $usedScreenKeys);
                            $screen['title'] = $entry->label;
                            $screen['title_source'] = 'menu';
                            $promoted[$screen['key']] = $screen;
                            $screenByRoute[$target] = $screen['key'];
                        }
                        $items[$key]['opens'][$screenByRoute[$target]] = true;
                    } elseif ($entry->route !== null || $this->isInternalUrl($entry->url)) {
                        $report['menu_unresolved']++;
                        if (count($report['menu_unresolved_sample']) < self::REPORT_SAMPLE) {
                            $report['menu_unresolved_sample'][] = ['path' => $itemLabels, 'target' => $entry->route ?? $entry->url];
                        }
                    }

                    $walk($entry->children, $itemLabels, $itemSlugs, $key);
                }
            };
            $walk($entries, [], [], null);
        }

        return ['items' => $items, 'promoted' => $promoted];
    }

    /**
     * @param  array<string,string>  $routeByName
     * @param  array<string,string>  $routeByUri
     */
    private function menuTarget(MenuEntry $entry, array $routeByName, array $routeByUri): ?string
    {
        if ($entry->route !== null && isset($routeByName[$entry->route])) {
            return $routeByName[$entry->route];
        }
        if ($entry->url !== null && $this->isInternalUrl($entry->url)) {
            $path = trim((string) (parse_url($entry->url, PHP_URL_PATH) ?? ''), '/');

            return $routeByUri[$path] ?? null;
        }

        return null;
    }

    /** A path or an absolute URL, as opposed to `#`, `javascript:` or an empty href. */
    private function isInternalUrl(?string $url): bool
    {
        if ($url === null || $url === '' || $url === '#' || str_starts_with($url, 'javascript:') || str_starts_with($url, 'mailto:')) {
            return false;
        }

        return trim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/') !== '';
    }

    private function handlerOf(int $routeId): ?string
    {
        $stmt = $this->pdo->prepare("SELECT t.key FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'routes_to' AND e.from_id = ?");
        $stmt->execute([$routeId]);
        $key = $stmt->fetchColumn();

        return is_string($key) ? $key : null;
    }

    /**
     * What each screen's main view shows: fields, actions and the forms that tie them together.
     *
     * @param  array<string, array<string,mixed>>  $screens
     * @param  array<string,mixed>  $report
     * @return array<string, array<string,mixed>> screen key => the reader's answer, with every target resolved against the routes
     */
    private function readSurfaces(array $screens, ExtractionContext $ctx, array &$report): array
    {
        $translations = $this->translations($ctx);
        $report['locale'] = $translations->locale();
        $report += ['fields' => 0, 'actions' => 0, 'screens_with_fields' => 0, 'fields_with_label' => 0, 'fields_with_label_candidate' => 0, 'forms' => 0, 'forms_without_target' => 0, 'actions_to_route' => 0, 'missing_translation_keys' => 0, 'missing_translation_keys_sample' => [], 'unknown_components' => [], 'view_limits' => []];

        /** @var array<string,string|null> $sources */
        $sources = [];
        $reader = new SurfaceReader(
            function (string $name) use (&$sources): ?string {
                if (! array_key_exists($name, $sources)) {
                    $path = $this->viewFile($name);
                    $contents = $path !== null ? @file_get_contents($this->root.'/'.$path) : false;
                    $sources[$name] = $contents === false ? null : $contents;
                }

                return $sources[$name];
            },
            $translations,
            array_map('strval', (array) ($this->options['components'] ?? [])),
            array_values(array_map('strval', (array) ($this->options['help_attributes'] ?? ['data-help', 'data-ayuda']))),
            $this->scriptScreens(),
        );
        $routes = new RouteIndex($this->store);
        $report += ['script_screens' => 0, 'script_actions' => 0, 'script_actions_to_route' => 0];

        $surfaces = [];
        $byView = [];
        $missing = [];
        ksort($screens);
        foreach ($screens as $key => $screen) {
            if ($screen['view'] === null) {
                continue;
            }
            $read = $byView[$screen['view']] ??= $reader->read($screen['view'], $this->layoutSources($screen['view'], $sources));

            foreach ($read['actions'] as &$action) {
                $found = $routes->resolve($action['target'], $action['kind'] === 'link' ? 'GET' : $action['method']);
                $action['target_route'] = $found['key'] ?? null;
                $action['target_via'] = $found['via'] ?? null;
                // Where a script sends it, from its data attributes: every route they name.
                $action['data_routes'] = [];
                foreach ($action['target'] === null ? $action['data_targets'] : [] as $target) {
                    $hit = $routes->resolve($target, $action['method'], $action['method'] === null);
                    if ($hit !== null) {
                        $action['data_routes'][$hit['key']] ??= ['via' => $hit['via'], 'attr' => $target['attr']];
                    }
                }
                if ($action['data_routes'] !== []) {
                    $action['target_route'] = (string) array_key_first($action['data_routes']);
                    $action['target_via'] = $action['data_routes'][$action['target_route']]['via'];
                }
                $action['script_routes'] = self::scriptRoutes($action['script'] ?? null);
            }
            unset($action);
            foreach ($read['forms'] as &$form) {
                $found = $routes->resolve($form['target'], $form['method']);
                $form['target_route'] = $found['key'] ?? null;
                $form['target_name'] = $form['target']['route'] ?? null;
                $form['target_path'] = $form['target']['path'] ?? null;
                unset($form['target']);
            }
            unset($form);

            $surfaces[$key] = [...$read, 'locale' => $translations->locale()];

            $report['fields'] += count($read['fields']);
            $report['actions'] += count($read['actions']);
            $report['screens_with_fields'] += $read['fields'] !== [] ? 1 : 0;
            $report['fields_with_label'] += count(array_filter($read['fields'], static fn (array $f): bool => $f['label'] !== null));
            $report['fields_with_label_candidate'] += count(array_filter($read['fields'], static fn (array $f): bool => $f['label'] === null && $f['label_candidate'] !== null));
            $report['forms'] += count($read['forms']);
            $report['forms_without_target'] += count(array_filter($read['forms'], static fn (array $f): bool => $f['target_route'] === null && $f['target_name'] === null && $f['target_path'] === null));
            $report['actions_to_route'] += count(array_filter($read['actions'], static fn (array $a): bool => $a['target_route'] !== null || $a['script_routes'] !== []));
            $report['script_screens'] += $read['scripts'] !== [] ? 1 : 0;
            $report['script_actions'] += count(array_filter($read['actions'], static fn (array $a): bool => $a['script'] !== null));
            $report['script_actions_to_route'] += count(array_filter($read['actions'], static fn (array $a): bool => $a['script_routes'] !== []));
            foreach ($read['unknown_components'] as $tag => $n) {
                $report['unknown_components'][$tag] = ($report['unknown_components'][$tag] ?? 0) + $n;
            }
            foreach ($read['limits'] as $limit) {
                $report['view_limits'][$limit['kind']] = ($report['view_limits'][$limit['kind']] ?? 0) + 1;
            }
            foreach ($read['missing_keys'] as $k) {
                $missing[$k] = true;
            }
        }
        arsort($report['unknown_components']);
        $report['unknown_components'] = array_slice($report['unknown_components'], 0, 40, true);
        ksort($missing);
        $report['missing_translation_keys'] = count($missing);
        $report['missing_translation_keys_sample'] = array_slice(array_keys($missing), 0, self::REPORT_SAMPLE);

        return $surfaces;
    }

    /**
     * @param  array<string,Node>  $nodes
     * @param  Edge[]  $edges
     * @param  array<string,mixed>|null  $surface
     */
    private function writeSurface(string $screenKey, ?array $surface, array &$nodes, array &$edges): void
    {
        if ($surface === null) {
            return;
        }
        $screenId = substr($screenKey, strlen('screen:'));

        foreach ($surface['fields'] as $field) {
            $key = Key::field($screenId, $field['ident']);
            $meta = array_filter(Arr::except($field, ['ident']), static fn ($v): bool => $v !== null && $v !== [] && $v !== false);
            // A field is required or it is not: false is an answer, not an absence.
            $meta['required'] = (bool) $field['required'];
            $nodes[$key] = new Node(NodeType::Field, $field['label'] ?? $field['name'] ?? $field['ident'], $key, meta: $meta);
            $edges[] = new Edge(EdgeType::HasField, $screenKey, $key);
        }
        foreach ($surface['actions'] as $action) {
            $key = Key::action($screenId, $action['ident']);
            $meta = array_filter(Arr::except($action, ['ident', 'target', 'data_targets', 'data_routes', 'script', 'script_routes']), static fn ($v): bool => $v !== null && $v !== [] && $v !== false);
            if (($action['script'] ?? null) !== null) {
                $meta['script'] = self::scriptMeta($action['script']);
            }
            if (is_array($action['target'])) {
                $meta['target_name'] = $action['target']['route'];
                $meta['target_path'] = $action['target']['path'];
                $meta = array_filter($meta, static fn ($v): bool => $v !== null);
            }
            if (($action['data_targets'] ?? []) !== []) {
                $meta['data_targets'] = array_map(static fn (array $t): array => array_filter($t, static fn ($v): bool => $v !== null), $action['data_targets']);
            }
            $nodes[$key] = new Node(NodeType::Action, $action['label'] ?? $action['ident'], $key, meta: $meta);
            $edges[] = new Edge(EdgeType::HasAction, $screenKey, $key);
            if (($action['data_routes'] ?? []) !== []) {
                foreach ($action['data_routes'] as $routeKey => $hit) {
                    $edges[] = new Edge(EdgeType::SubmitsTo, $key, (string) $routeKey, meta: array_filter(['method' => $action['method'], 'via' => 'data', 'attr' => $hit['attr'], 'resolved_by' => $hit['via']]));
                }
            } elseif ($action['target_route'] !== null) {
                $edges[] = new Edge(EdgeType::SubmitsTo, $key, $action['target_route'], meta: array_filter(['method' => $action['method'], 'via' => $action['kind'] === 'link' ? 'link' : 'form', 'resolved_by' => $action['target_via']]));
            }
            foreach ($action['script_routes'] ?? [] as $routeKey => $hit) {
                if ($routeKey === $action['target_route'] || isset($action['data_routes'][$routeKey])) {
                    continue;
                }
                $edges[] = new Edge(EdgeType::SubmitsTo, $key, (string) $routeKey, meta: array_filter(['via' => 'script', 'possible' => $hit['possible'] ?: null, 'how' => $hit['possible'] ? $hit['how'] : null, 'chain' => $hit['chain'], 'at' => $hit['at']], static fn ($v): bool => $v !== null && $v !== []));
            }
        }
    }

    /**
     * The routes a drawn control's handlers reach, one entry per route, in the order the handler
     * sends them; of two ways to one route, the certain one, then the shorter chain.
     *
     * @param  array<string,mixed>|null  $script  what ScriptHandlers answered
     * @return array<string, array{possible: bool, how: string, chain: string[], at: string}>
     */
    private static function scriptRoutes(?array $script): array
    {
        $out = [];
        foreach ($script['requests'] ?? [] as $request) {
            $entry = ['possible' => (bool) $request['possible'], 'how' => (string) $request['how'], 'chain' => array_values($request['via']), 'at' => $request['file'].':'.$request['line']];
            $current = $out[$request['route']] ?? null;
            if ($current === null || [$entry['possible'], count($entry['chain'])] < [$current['possible'], count($current['chain'])]) {
                $out[$request['route']] = $entry;
            }
        }

        // In the order the handler sends them: the first is where the action goes.
        return $out;
    }

    /**
     * What is kept on the action node of what its handlers do: the handler, where the browser is
     * sent, the requests whose URL depends on a value this reader could not know, and what it did
     * not follow (`limits`).
     *
     * @param  array<string,mixed>  $script
     * @return array<string,mixed>
     */
    private static function scriptMeta(array $script): array
    {
        return array_filter([
            'handler' => $script['handler'] !== '' ? $script['handler'] : null,
            'at' => $script['file'] !== '' ? $script['file'].':'.$script['line'] : null,
            'navigates' => array_values(array_unique(array_column($script['navigates'], 'url'))),
            'unbound' => array_values(array_unique(array_map(static fn (array $u): string => '${'.$u['lead'].'}'.$u['url'].' at '.$u['file'].':'.$u['line'], $script['unbound']))),
            'unresolved' => $script['unresolved'],
            'limits' => array_values($script['limits'] ?? []),
        ], static fn ($v): bool => $v !== null && $v !== []);
    }

    /**
     * The scripts reader, or null when `functional.scripts.enabled` is off.
     */
    private function scriptScreens(): ?ScriptScreens
    {
        $options = (array) ($this->options['scripts'] ?? []);
        if (! (bool) ($options['enabled'] ?? true)) {
            return null;
        }

        return new ScriptScreens(
            new ScriptModules($this->root, (int) ($options['memory_budget'] ?? 3_000_000)),
            new StoredRequests($this->store),
            (int) ($options['max_depth'] ?? 16),
            (int) ($options['handler_depth'] ?? 4),
        );
    }

    /**
     * The sources of the layouts a view extends, nearest first: the scripts of a screen are often
     * loaded there.
     *
     * @param  array<string, string|null>  $sources  the reader's cache of view sources
     * @return string[]
     */
    private function layoutSources(string $viewName, array &$sources): array
    {
        $out = [];
        $seen = [$viewName => true];
        $current = $viewName;
        for ($i = 0; $i < 5 && ($layout = $this->layoutOf($current)) !== null && ! isset($seen[$layout]); $i++) {
            $seen[$layout] = true;
            if (! array_key_exists($layout, $sources)) {
                $path = $this->viewFile($layout);
                $contents = $path !== null ? @file_get_contents($this->root.'/'.$path) : false;
                $sources[$layout] = $contents === false ? null : $contents;
            }
            if ($sources[$layout] !== null) {
                $out[] = $sources[$layout];
            }
            $current = $layout;
        }

        return $out;
    }

    private function translations(ExtractionContext $ctx): Translations
    {
        $locale = isset($this->options['locale']) ? (string) $this->options['locale'] : null;
        if ($ctx->container !== null) {
            try {
                /** @var Translator $translator */
                $translator = $ctx->container->make('translator');

                return new ContainerTranslations($translator, $locale ?? $translator->getLocale());
            } catch (\Throwable) {
                // No translator in this container: the language files on disk are what is left.
            }
        }

        return new FileTranslations($this->root, $locale ?? 'en', 'en');
    }

    /**
     * @param  array<string, array<string,mixed>>  $screens
     * @param  array<string, array<string,mixed>>  $menuItems
     * @param  array<string, array<string,mixed>>  $analysis  route key => RouteAccessAnalyzer record
     * @param  array<string, array<string,mixed>>  $surfaces  screen key => what the screen's view shows (see readSurfaces)
     * @return array{0: int, 1: int} nodes and edges written
     */
    private function write(array $screens, array $menuItems, array $analysis, array $surfaces = []): array
    {
        $nodes = [];
        $edges = [];

        foreach ($analysis as $routeKey => $record) {
            $this->accessGraph($routeKey, $record, $nodes, $edges);
        }

        foreach ($screens as $key => $screen) {
            $nodes[$key] = new Node(NodeType::Screen, $screen['title'] ?? $screen['route_name'] ?? 'GET '.$screen['uri'], $key, meta: [
                'title' => $screen['title'],
                'title_source' => $screen['title_source'],
                'uri' => $screen['uri'],
                'route_name' => $screen['route_name'],
                'view' => $screen['view'],
                'views' => $screen['views'],
                'layout' => $screen['layout'],
                'handler' => $screen['handler'],
                'source' => $screen['source'],
                'forms' => $surfaces[$key]['forms'] ?? [],
                'limits' => $surfaces[$key]['limits'] ?? [],
                'surface_locale' => $surfaces[$key]['locale'] ?? null,
            ]);
            $edges[] = new Edge(EdgeType::ServedBy, $key, $screen['route_key']);
            $this->writeSurface($key, $surfaces[$key] ?? null, $nodes, $edges);
            if ($screen['view'] !== null) {
                $edges[] = new Edge(EdgeType::Displays, $key, Key::view($screen['view']));
            }
            if (isset($analysis[$screen['route_key']])) {
                $this->accessGraph($key, $analysis[$screen['route_key']], $nodes, $edges);
            }
        }

        foreach ($menuItems as $key => $item) {
            $nodes[$key] = new Node(NodeType::MenuItem, $item['label'], $key, meta: array_filter([
                'label' => $item['label'],
                'path' => $item['path'],
                'order' => $item['order'],
                'icon' => $item['icon'],
            ], static fn ($v): bool => $v !== null));
            if ($item['parent'] !== null) {
                $edges[] = new Edge(EdgeType::ChildOf, $key, $item['parent']);
            }
            foreach (array_keys($item['opens']) as $screenKey) {
                $edges[] = new Edge(EdgeType::Opens, $key, $screenKey);
            }
        }

        // A declared permission says which one it belongs under: `child_of` when both are on a route.
        foreach ($nodes as $key => $node) {
            $parent = $node->type === NodeType::Permission ? ($node->meta['parent'] ?? null) : null;
            if (is_string($parent) && isset($nodes[Key::permission($parent)]) && Key::permission($parent) !== $key) {
                $edges[] = new Edge(EdgeType::ChildOf, $key, Key::permission($parent));
            }
        }

        // Written in two steps because insertEdges needs the ids of nodes that did not exist before this call.
        $this->store->upsertNodes(array_values($nodes), null);
        $keys = array_values(array_unique([
            ...array_keys($nodes),
            ...array_map(static fn (Edge $e): string => $e->fromKey, $edges),
            ...array_map(static fn (Edge $e): string => $e->toKey, $edges),
        ]));
        $written = $this->store->insertEdges($edges, $this->store->nodeIds($keys), null);
        $this->store->deleteUnusedAccessNodes();

        return [count($nodes), $written];
    }

    /**
     * The `requires_permission`, `belongs_to_module` and `requires_role` edges of one route or
     * screen: one edge per target, however many ways the route reaches it, with the ways in its
     * meta. A weak check (only a returned value) is not a requirement and gets no edge.
     *
     * @param  array<string,mixed>  $record
     * @param  array<string, Node>  $nodes
     * @param  Edge[]  $edges
     */
    private function accessGraph(string $fromKey, array $record, array &$nodes, array &$edges): void
    {
        $grouped = [];
        foreach ($record['controls'] as $control) {
            if (! in_array($control['kind'], ['permission', 'module', 'role', 'dynamic'], true)) {
                continue;
            }
            $grouped[$control['kind'] === 'dynamic' ? 'dynamic:(dynamic)' : $control['kind'].':'.$control['name']][] = $control;
        }
        foreach ($grouped as $controls) {
            $first = $controls[0];
            [$type, $targetKey, $edgeType, $name] = match ($first['kind']) {
                'module' => [NodeType::Module, Key::module($first['name']), EdgeType::BelongsToModule, $first['name']],
                'role' => [NodeType::Role, Key::role($first['name']), EdgeType::RequiresRole, $first['name']],
                'dynamic' => [NodeType::Permission, Key::DYNAMIC_PERMISSION, EdgeType::RequiresPermission, '(dynamic)'],
                default => [NodeType::Permission, Key::permission($first['name']), EdgeType::RequiresPermission, $first['name']],
            };
            $source = null;
            foreach ($controls as $control) {
                $source ??= $control['source'];
            }
            $label = $type === NodeType::Module ? $source : null;
            $declared = ['label' => null, 'parent' => null];
            foreach ($controls as $control) {
                $declared['label'] ??= $control['label'] ?? null;
                $declared['parent'] ??= $control['parent'] ?? null;
            }
            $nodes[$targetKey] ??= new Node($type, $label ?? $name, $targetKey, meta: match ($type) {
                NodeType::Permission => ['source' => $source ?? 'code'] + array_filter($declared, static fn (?string $v): bool => $v !== null),
                NodeType::Module => array_filter(['label' => $label]),
                default => [],
            });
            $edges[] = new Edge($edgeType, $fromKey, $targetKey, meta: array_filter([
                'source' => $type === NodeType::Module ? null : ($source ?? $first['mechanism']),
                'mechanisms' => array_values(array_unique(array_column($controls, 'mechanism'))),
                'via' => array_values(array_unique(array_column($controls, 'via'))),
            ]));
        }
    }

    /**
     * @param  array<string, array<string,mixed>>  $analysis
     * @return array<string,int>
     */
    private function accessSummary(array $analysis): array
    {
        $summary = ['routes' => count($analysis), 'protected' => 0, 'unprotected' => 0, 'write_routes' => 0, 'write_protected' => 0, 'write_unprotected' => 0, 'weak_only' => 0];
        foreach ($analysis as $record) {
            $isWrite = (bool) array_diff($record['methods'] ?? [$record['method']], ['GET', 'HEAD', 'OPTIONS']);
            $summary[$record['protected'] ? 'protected' : 'unprotected']++;
            if ($isWrite) {
                $summary['write_routes']++;
                $summary[$record['protected'] ? 'write_protected' : 'write_unprotected']++;
            }
            if (! $record['protected'] && $record['weak'] !== []) {
                $summary['weak_only']++;
            }
        }

        return $summary;
    }
}
