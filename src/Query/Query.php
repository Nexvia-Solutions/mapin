<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Analysis\GraphProjection;
use Mapin\Analysis\Hubs;
use Mapin\Functional\Translation\Translations;
use Mapin\Graph\NodeType;
use Mapin\Store\BuildFeatures;
use Mapin\Store\SqliteStore;

/**
 * The one query service backing both the CLI and the MCP server (SPEC.md section 6): one method
 * per tool in section 6.1, each returning a QueryResult, plus envelope() to wrap that result in the
 * response contract every tool shares. Callers (CLI commands, Mcp\Tools\*) own presentation - a
 * table for a terminal, structured content for an MCP response - this class only ever returns data.
 */
final class Query
{
    /**
     * Edge types impact() walks backward. Structural edges (routes_to, renders, ...) carry no
     * confidence of their own - they are read from the source, not inferred - so min_confidence
     * only filters `calls` edges in practice.
     */
    private const REVERSE_IMPACT_EDGE_TYPES = [
        'calls', 'routes_to', 'renders', 'dispatches', 'schedules', 'listens',
        'observes', 'injects', 'instantiates', 'resolves', 'links_route',
        'includes', 'uses_component', 'documents', 'requests',
        'served_by', 'displays', 'opens', 'imports',
    ];

    private readonly NameAliases $aliases;

    public function __construct(
        private readonly SqliteStore $store,
        private readonly string $projectRoot,
        private readonly GitStatus $git = new GitStatus,
    ) {
        $this->aliases = new NameAliases($store);
    }

    /**
     * An exact hit is anything the search term identifies outright: the node's key or full name, a
     * class's short name (the three base rules), or one of the other spellings NameAliases knows -
     * `Class::method`, a route's name or URI, a middleware alias, a trailing run of namespace
     * segments, an Artisan command name. Every returned row says which rule matched it in
     * `matched_by`; `confidence` is 1.0 for all of them because each is an equality test.
     */
    public function find(string $name, ?NodeType $type, bool $fuzzy): QueryResult
    {
        $rows = $this->store->findNodes($name, $type);
        $exact = array_map(
            fn (array $row): array => [...$row, 'matched_by' => $this->baseRule($row, $name)],
            $this->exactMatches($rows, $name),
        );
        $seen = array_column($exact, 'key');
        foreach ($this->aliases->resolve($name, $type) as $row) {
            if (! in_array($row['key'], $seen, true)) {
                $exact[] = $row;
            }
        }

        if ($exact !== []) {
            return QueryResult::found($exact, confidence: 1.0);
        }
        if (! $fuzzy) {
            return QueryResult::notFound($this->toSuggestions($rows));
        }

        // Same promise as the exact path: every row says why it came back. Here the answer is
        // "a look-alike you asked for", which is also why the confidence is 0.6, not 1.0.
        return $rows === []
            ? QueryResult::notFound()
            : QueryResult::found(array_map(static fn (array $row): array => [...$row, 'matched_by' => 'fuzzy'], $rows), confidence: 0.6);
    }

    /**
     * SPEC.md 6.1 lists "short class name" as an exact lookup target alongside key and FQCN, not
     * something that needs fuzzy: true - a class node's own `name` is its full FQCN, so matching
     * the segment after the last backslash is what makes a bare "TenantContext" an exact hit
     * against "Fixture\Services\TenantContext" without also matching "Tenant". Shared by find()
     * and model() (both take "FQCN or short class name") - model() used to skip this and just take
     * findNodes()'s first LIKE-ranked row, which a real, large application's data showed is a real
     * bug, not a hypothetical: searching for a real Eloquent model by its short name matched an
     * unrelated console command whose class name happened to contain the same substring instead,
     * because neither is an exact hit against the literal search string under the old rule, so
     * whichever LIKE match SQLite happened to return first won.
     *
     * @param  array<int, array<string,mixed>>  $rows
     * @return array<int, array<string,mixed>>
     */
    private function exactMatches(array $rows, string $name): array
    {
        return array_values(array_filter($rows, static function (array $r) use ($name): bool {
            if ($r['key'] === $name || $r['name'] === $name) {
                return true;
            }
            $shortName = str_contains($r['name'], '\\') ? substr($r['name'], (int) strrpos($r['name'], '\\') + 1) : $r['name'];

            return $shortName === $name;
        }));
    }

    /** @param  array<string,mixed>  $row */
    private function baseRule(array $row, string $name): string
    {
        return match (true) {
            $row['key'] === $name => 'key',
            $row['name'] === $name => 'name',
            default => 'short_name',
        };
    }

    public function node(string $key): QueryResult
    {
        $rows = $this->store->findNodes($key);
        $node = null;
        foreach ($rows as $row) {
            if ($row['key'] === $key) {
                $node = $row;
                break;
            }
        }
        if ($node === null) {
            return QueryResult::notFound($this->toSuggestions($rows));
        }

        $pdo = $this->store->pdo();

        return QueryResult::found([
            'key' => $node['key'],
            'name' => $node['name'],
            'type' => $node['type'],
            'file' => $node['file_path'],
            'line' => $node['line'] !== null ? (int) $node['line'] : null,
            'meta' => json_decode((string) ($node['meta'] ?? '{}'), true) ?? [],
            'outgoing_edges' => $this->edgeTypeCounts($pdo, 'from_id', (int) $node['id']),
            'incoming_edges' => $this->edgeTypeCounts($pdo, 'to_id', (int) $node['id']),
        ]);
    }

    /**
     * @param  bool  $includeTests  whether callers in a test (a node marked `test`, SPEC.md section 4.9) count
     */
    public function callers(string $key, int $depth, float $minConfidence, bool $includeTests = false): QueryResult
    {
        if ($this->store->findNodeByKey($key) === null) {
            return QueryResult::notFound($this->toSuggestions($this->store->findNodes($key)));
        }

        $depth = max(1, $depth);
        $visited = [$key => true];
        $frontier = [$key];
        $callers = [];

        for ($level = 0; $level < $depth && $frontier !== []; $level++) {
            $next = [];
            foreach ($frontier as $currentKey) {
                foreach ($this->store->callersOf($currentKey) as $edge) {
                    if ((float) $edge['confidence'] < $minConfidence || (! $includeTests && self::isTest($edge['from_meta'] ?? null))) {
                        continue;
                    }
                    $callers[] = [
                        'key' => $edge['from_key'],
                        'name' => $edge['from_name'],
                        'type' => $edge['from_type'],
                        'edge_type' => $edge['type'],
                        'resolution' => $edge['resolution'],
                        'confidence' => $edge['confidence'] !== null ? (float) $edge['confidence'] : null,
                        'depth' => $level + 1,
                    ];
                    if (! isset($visited[$edge['from_key']])) {
                        $visited[$edge['from_key']] = true;
                        $next[] = $edge['from_key'];
                    }
                }
            }
            $frontier = $next;
        }

        return QueryResult::found($callers);
    }

    public function callees(string $key, int $depth): QueryResult
    {
        if ($this->store->findNodeByKey($key) === null) {
            return QueryResult::notFound($this->toSuggestions($this->store->findNodes($key)));
        }

        $depth = max(1, $depth);
        $visited = [$key => true];
        $frontier = [$key];
        $callees = [];

        for ($level = 0; $level < $depth && $frontier !== []; $level++) {
            $next = [];
            foreach ($frontier as $currentKey) {
                foreach ($this->store->calleesOf($currentKey) as $edge) {
                    $callees[] = [
                        'key' => $edge['to_key'],
                        'name' => $edge['to_name'],
                        'type' => $edge['to_type'],
                        'edge_type' => $edge['type'],
                        'resolution' => $edge['resolution'],
                        'confidence' => $edge['confidence'] !== null ? (float) $edge['confidence'] : null,
                        'depth' => $level + 1,
                    ];
                    if (! isset($visited[$edge['to_key']])) {
                        $visited[$edge['to_key']] = true;
                        $next[] = $edge['to_key'];
                    }
                }
            }
            $frontier = $next;
        }

        return QueryResult::found($callees);
    }

    /**
     * @param  bool  $includeTests  whether what reaches the node only from a test (a node marked `test`) counts
     */
    public function impact(string $key, int $depth, float $minConfidence, bool $includeTests = false): QueryResult
    {
        $node = $this->store->findNodeByKey($key) ?? ($this->store->findNodes($key)[0] ?? null);
        if ($node === null) {
            return QueryResult::notFound($this->toSuggestions($this->store->findNodes($key)));
        }

        $depth = max(1, $depth);
        $pdo = $this->store->pdo();
        $placeholders = implode(',', array_fill(0, count(self::REVERSE_IMPACT_EDGE_TYPES), '?'));
        $stmt = $pdo->prepare(
            "SELECT source.id, source.key, source.name, source.type, source.meta, edges.type AS edge_type, edges.confidence
             FROM edges JOIN nodes source ON source.id = edges.from_id
             WHERE edges.to_id = ? AND edges.type IN ({$placeholders})
                AND (edges.confidence IS NULL OR edges.confidence >= ?)",
        );

        // A class key on its own is a near-useless seed for reverse reachability: nothing points
        // at a class directly except `documents` (a doc mentioning it by name) - `routes_to`,
        // `calls`, and everything else this method walks target the class's own METHOD nodes, not
        // the class itself. Seeding the frontier with every method the class `declares` too - the
        // same depth as the class, so a route calling one of them still reports depth 1 - is what
        // "impact of a class" actually has to mean; without this, a class-level query silently
        // returned found:true with routes/methods/classes all empty even for a controller with
        // dozens of real routes reaching it, which is a misleading answer, not an honest one
        // (found from a real session's report: mapin_impact on a whole controller class came back
        // with real doc mentions but zero code-level impact, for a class confirmed by direct query
        // to have 30+ real routes_to edges - just none of them pointing at the class node itself).
        $seedIds = [(int) $node['id']];
        if ($node['type'] === NodeType::ClassLike->value) {
            $methodStmt = $pdo->prepare(
                "SELECT target.id FROM edges JOIN nodes target ON target.id = edges.to_id
                 WHERE edges.from_id = ? AND edges.type = 'declares' AND target.type = 'method'",
            );
            $methodStmt->execute([(int) $node['id']]);
            $seedIds = [...$seedIds, ...array_map('intval', $methodStmt->fetchAll(\PDO::FETCH_COLUMN))];
        }
        // The same for a JavaScript module: what it declares, and the methods of its classes, is
        // what the rest of the code calls; the file itself is only what imports it.
        if ($node['type'] === NodeType::File->value) {
            $declared = $pdo->prepare(
                "SELECT target.id FROM edges JOIN nodes target ON target.id = edges.to_id
                 WHERE edges.from_id = ? AND edges.type = 'declares' AND target.type IN ('function', 'class')
                 UNION
                 SELECT method.id FROM edges JOIN nodes cls ON cls.id = edges.to_id
                 JOIN edges d ON d.from_id = cls.id AND d.type = 'declares'
                 JOIN nodes method ON method.id = d.to_id AND method.type = 'method'
                 WHERE edges.from_id = ? AND edges.type = 'declares' AND cls.type = 'class'",
            );
            $declared->execute([(int) $node['id'], (int) $node['id']]);
            $seedIds = [...$seedIds, ...array_map('intval', $declared->fetchAll(\PDO::FETCH_COLUMN))];
        }

        $visited = array_fill_keys($seedIds, true);
        $frontier = $seedIds;
        $found = [];

        for ($level = 1; $level <= $depth && $frontier !== []; $level++) {
            $next = [];
            foreach ($frontier as $id) {
                $stmt->execute([$id, ...self::REVERSE_IMPACT_EDGE_TYPES, $minConfidence]);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    if (! $includeTests && self::isTest($row['meta'])) {
                        continue;
                    }
                    $rowId = (int) $row['id'];
                    $found[$row['key']] ??= [
                        'key' => $row['key'],
                        'name' => $row['name'],
                        'type' => $this->classify($row['type'], $row['meta']),
                        'depth' => $level,
                        'via' => $row['edge_type'],
                    ];
                    if (! isset($visited[$rowId])) {
                        $visited[$rowId] = true;
                        $next[] = $rowId;
                    }
                }
            }
            $frontier = $next;
        }

        $grouped = ['routes' => [], 'screens' => [], 'menu_items' => [], 'views' => [], 'jobs' => [], 'commands' => [], 'methods' => [], 'functions' => [], 'classes' => [], 'docs' => [], 'js_files' => []];
        foreach ($found as $item) {
            $bucket = match ($item['type']) {
                'route' => 'routes',
                'screen' => 'screens',
                'menu_item' => 'menu_items',
                'view' => 'views',
                'job' => 'jobs',
                'command' => 'commands',
                'method' => 'methods',
                'function' => 'functions',
                'section' => 'docs',
                'file' => 'js_files',
                default => 'classes',
            };
            $grouped[$bucket][] = ['key' => $item['key'], 'name' => $item['name'], 'depth' => $item['depth'], 'via' => $item['via']];
        }

        return QueryResult::found($grouped);
    }

    /** result.path is a list of {from, to, edge_type, confidence} steps, or null if none was found within max_depth. */
    public function path(string $from, string $to, int $maxDepth): QueryResult
    {
        $fromNode = $this->store->findNodeByKey($from);
        $toNode = $this->store->findNodeByKey($to);
        if ($fromNode === null || $toNode === null) {
            $suggestions = [
                ...($fromNode === null ? $this->toSuggestions($this->store->findNodes($from)) : []),
                ...($toNode === null ? $this->toSuggestions($this->store->findNodes($to)) : []),
            ];

            return QueryResult::notFound($suggestions);
        }

        if ($from === $to) {
            return QueryResult::found(['path' => [], 'length' => 0]);
        }

        $maxDepth = max(1, $maxDepth);
        $visited = [$from => true];
        $frontier = [$from];
        /** @var array<string, array{from: string, edge_type: string, confidence: ?float}> $parent */
        $parent = [];
        $reached = false;

        for ($level = 0; $level < $maxDepth && $frontier !== [] && ! $reached; $level++) {
            $next = [];
            foreach ($frontier as $currentKey) {
                foreach ($this->store->calleesOf($currentKey) as $edge) {
                    $childKey = $edge['to_key'];
                    if (isset($visited[$childKey])) {
                        continue;
                    }
                    $visited[$childKey] = true;
                    $parent[$childKey] = [
                        'from' => $currentKey,
                        'edge_type' => $edge['type'],
                        'confidence' => $edge['confidence'] !== null ? (float) $edge['confidence'] : null,
                    ];
                    if ($childKey === $to) {
                        $reached = true;
                        break 2;
                    }
                    $next[] = $childKey;
                }
            }
            $frontier = $next;
        }

        if (! $reached) {
            return QueryResult::found(['path' => null, 'length' => null, 'max_depth' => $maxDepth]);
        }

        $steps = [];
        $cursor = $to;
        while ($cursor !== $from) {
            $step = $parent[$cursor];
            $steps[] = ['from' => $step['from'], 'to' => $cursor, 'edge_type' => $step['edge_type'], 'confidence' => $step['confidence']];
            $cursor = $step['from'];
        }
        $steps = array_reverse($steps);

        return QueryResult::found(['path' => $steps, 'length' => count($steps)]);
    }

    public function route(string $uriOrName): QueryResult
    {
        $node = str_contains($uriOrName, ' ')
            ? $this->store->findNodeByKey('route:'.strtoupper(explode(' ', $uriOrName, 2)[0]).' /'.ltrim(explode(' ', $uriOrName, 2)[1], '/'))
            : $this->store->findRouteByName($uriOrName);

        // A bare URI ("api/v1/cart") with no HTTP method names the route only when exactly one
        // method serves it. Several is a real ambiguity, so the candidates come back as
        // suggestions to pick from instead of one of them being chosen.
        if ($node === null && ! str_contains($uriOrName, ' ') && str_contains($uriOrName, '/')) {
            $byUri = $this->store->findRoutesByUri($uriOrName);
            if (count($byUri) > 1) {
                return QueryResult::notFound($this->toSuggestions($byUri));
            }
            $node = $byUri[0] ?? null;
        }

        if ($node === null) {
            return QueryResult::notFound();
        }

        $meta = json_decode((string) ($node['meta'] ?? '{}'), true) ?? [];
        $renders = $this->store->pdo()->prepare(
            "SELECT targets.name AS view FROM edges JOIN nodes targets ON targets.id = edges.to_id
             JOIN nodes source ON source.id = edges.from_id
             WHERE edges.type = 'renders' AND source.key IN (
                SELECT nodes.key FROM edges JOIN nodes ON nodes.id = edges.to_id WHERE edges.type = 'routes_to' AND edges.from_id = ?
             )",
        );
        $renders->execute([$node['id']]);
        $handler = $this->store->pdo()->prepare(
            "SELECT nodes.key FROM edges JOIN nodes ON nodes.id = edges.to_id WHERE edges.type = 'routes_to' AND edges.from_id = ? LIMIT 1",
        );
        $handler->execute([$node['id']]);
        $handlerKey = $handler->fetchColumn();

        return QueryResult::found([
            'key' => $node['key'],
            'name' => $meta['name'] ?? null,
            'action' => $meta['action'] ?? null,
            'middleware' => $meta['middleware'] ?? [],
            'domain' => $meta['domain'] ?? null,
            'views' => array_column($renders->fetchAll(\PDO::FETCH_ASSOC), 'view'),
            'handler' => $handlerKey !== false ? (string) $handlerKey : null,
        ] + array_filter([
            // An Express or declared route (SPEC.md section 4.10): where it is registered, the
            // apps and routers it is mounted through, the checks its middleware makes, and the
            // conditions of the top-level `if`s it is registered under.
            'origin' => $meta['origin'] ?? null,
            'file' => $meta['file'] ?? null,
            'line' => $meta['line'] ?? null,
            'mounted' => $meta['mounted'] ?? null,
            'controls' => $meta['controls'] ?? null,
            'when' => $meta['when'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== []));
    }

    /**
     * SPEC.md section 6.1: the technical sheet of one screen. See ScreenLookup for the rules that
     * turn a route name, URL, title or menu text into a screen.
     */
    public function screen(string $input): QueryResult
    {
        return (new ScreenLookup($this->store))->lookup($input);
    }

    /**
     * SPEC.md section 6.1: what protects each route, from the analysis the last build stored. See
     * AccessLookup for the arguments.
     *
     * @param  array{route?: ?string, only?: ?string, writes?: bool, prefix?: ?string, limit?: int}  $args
     */
    public function access(array $args): QueryResult
    {
        return (new AccessLookup($this->store))->lookup($args);
    }

    /**
     * What happens when a route runs (SPEC.md 4.8): the models and tables it writes, what it
     * dispatches, sends and calls outside, where it redirects and what it tells the user.
     * `$route` is a name, a URL, "METHOD /uri" or a route key.
     */
    public function effects(string $route, int $depth = 3, ?Translations $translations = null): QueryResult
    {
        $route = trim($route);
        if (str_starts_with($route, 'route:')) {
            $route = substr($route, 6);
        }
        $found = $this->route($route);
        if (! $found->found) {
            return $found;
        }
        $effects = (new RouteEffects($this->store, max(0, $depth), $translations))->forRoute((string) $found->result['key']);

        return $effects === null ? QueryResult::notFound() : QueryResult::found($effects, confidence: 1.0);
    }

    /**
     * A journey (SPEC.md section 4.11): what a click sends, writes and wakes, where the user lands and where
     * what was saved is seen. `$start` is a route (name, URL, "METHOD /uri" or key), an action key
     * (`action:...`) or a screen key (`screen:...`, which lists the actions that write).
     */
    public function journey(string $start, int $depth = RouteEffects::DEPTH, ?Translations $translations = null, int $limit = Journey::LIMIT, int $hookLimit = Journey::HOOK_LIMIT, int $readDepth = Journey::READ_DEPTH, int $columnLimit = Journey::COLUMN_LIMIT, int $moreNames = Journey::MORE_NAMES): QueryResult
    {
        $start = trim($start);
        $journey = new Journey($this->store, $this->projectRoot, max(0, $depth), $translations, max(0, $limit), max(0, $hookLimit), max(0, $readDepth), max(0, $columnLimit), max(0, $moreNames));
        if (str_starts_with($start, 'action:')) {
            $result = $journey->fromAction($start);

            return $result === null ? QueryResult::notFound() : QueryResult::found($result, confidence: 1.0);
        }
        if (str_starts_with($start, 'screen:')) {
            $result = $journey->fromScreen($start);

            return $result === null ? QueryResult::notFound() : QueryResult::found($result, confidence: 1.0);
        }
        $found = $this->route(str_starts_with($start, 'route:') ? substr($start, 6) : $start);
        if (! $found->found) {
            return $found;
        }
        $result = $journey->fromRoute((string) $found->result['key']);

        return $result === null ? QueryResult::notFound() : QueryResult::found($result, confidence: 1.0);
    }

    /**
     * The skeleton of a screen's sheet (SPEC.md 4.5): the screen's sheet plus its fields, actions,
     * neighbours and a fingerprint. `$translations` asks for another language than the build's.
     */
    public function skeleton(string $input, ?Translations $translations = null, int $effectsDepth = RouteEffects::DEPTH, int $effectsListed = 8, ?Translations $messages = null): QueryResult
    {
        $found = (new ScreenLookup($this->store))->lookup($input);
        if (! $found->found) {
            return $found;
        }

        return QueryResult::found((new ScreenSkeleton($this->store, $translations, $effectsDepth, $effectsListed, $messages))->build((array) $found->result), confidence: 1.0);
    }

    public function view(string $name): QueryResult
    {
        $key = 'view:'.$name;
        $node = $this->store->findNodeByKey($key);
        if ($node === null) {
            return QueryResult::notFound();
        }

        $pdo = $this->store->pdo();

        return QueryResult::found([
            'key' => $node['key'],
            'rendered_by' => $this->relatedKeys($pdo, 'renders', toId: (int) $node['id']),
            'includes' => $this->relatedKeys($pdo, 'includes', fromId: (int) $node['id']),
            'included_by' => $this->relatedKeys($pdo, 'includes', toId: (int) $node['id']),
            'components' => $this->relatedKeys($pdo, 'uses_component', fromId: (int) $node['id']),
            'links_to_routes' => $this->relatedKeys($pdo, 'links_route', fromId: (int) $node['id']),
        ]);
    }

    public function model(string $name): QueryResult
    {
        $rows = $this->store->findNodes($name, NodeType::ClassLike);
        $exact = $this->exactMatches($rows, $name);
        // model() has no fuzzy escape hatch (SPEC.md 6.1 gives it just `name`), so unlike find()
        // there is nowhere to fall back to - one exact match proceeds, anything else (zero, or
        // more than one short name colliding across namespaces) is reported as not found with
        // candidates rather than silently picking whichever row came back first.
        if (count($exact) !== 1) {
            return QueryResult::notFound($this->toSuggestions($exact !== [] ? $exact : $rows));
        }
        $node = $exact[0];

        $pdo = $this->store->pdo();
        $table = $this->relatedKeys($pdo, 'maps_table', fromId: (int) $node['id']);
        $relations = $this->relationsFrom($pdo, (int) $node['id']);
        $observers = $this->relatedKeys($pdo, 'observes', toId: (int) $node['id']);
        $touchedByFiles = $table !== [] ? $this->tablesTouchedIn($pdo, $table[0]) : [];
        $callers = $pdo->prepare('SELECT COUNT(*) FROM edges WHERE type = ? AND to_id = ?');
        $callers->execute(['calls', $node['id']]);

        return QueryResult::found([
            'key' => $node['key'],
            'table' => $table[0] ?? null,
            'relations' => $relations,
            'observers' => $observers,
            'migrations_touching_table' => $touchedByFiles,
            'call_sites' => (int) $callers->fetchColumn(),
        ]);
    }

    /**
     * SPEC.md section 6.1: "sections that document the node, and nodes documented by a section" -
     * both directions of the same `documents` edge, read off whichever side `$key` turns out to be.
     * A class/route/view/table/file key only ever has `documented_by` entries (nothing documents a
     * section); a section key only ever has `documents` entries (a section is never itself
     * documented). Nothing but a real `documents` edge is reported either way - see
     * MarkdownExtractor's own docblock for why an ambiguous mention lands in `unresolved` instead.
     */
    public function docs(string $key): QueryResult
    {
        $node = $this->store->findNodeByKey($key);
        if ($node === null) {
            return QueryResult::notFound($this->toSuggestions($this->store->findNodes($key)));
        }

        $pdo = $this->store->pdo();

        return QueryResult::found([
            'key' => $node['key'],
            'documented_by' => $this->relatedKeys($pdo, 'documents', toId: (int) $node['id']),
            'documents' => $this->relatedKeys($pdo, 'documents', fromId: (int) $node['id']),
        ]);
    }

    /**
     * SPEC.md section 6.1: "highest degree nodes, facades excluded". Built off the exact same
     * projection CommunityDetector uses (GraphProjection), so a node's degree here always matches
     * what CommunityDetector's own hub-percentile step saw - never a second, drifted notion of
     * degree. `bridges` (SPEC.md section 8's "betweenness-lite") is only present once
     * `mapin:communities` has run; a fresh graph reports every hub with `bridges: null`, not zero,
     * so a caller can tell "not computed" apart from "genuinely bridges nothing".
     *
     * @param  string[]|null  $types  NodeType values to restrict results to, or null for any type
     */
    public function hubs(int $limit, ?array $types = null): QueryResult
    {
        $graph = GraphProjection::build($this->store);
        $stats = Hubs::compute($graph, $this->store->communityMembership());
        $nodeRows = $this->store->nodesByIds(array_keys($stats));

        $items = [];
        foreach ($stats as $id => $s) {
            $row = $nodeRows[$id] ?? null;
            if ($row === null || ($types !== null && ! in_array($row['type'], $types, true))) {
                continue;
            }
            $items[] = [
                'key' => $row['key'],
                'name' => $row['name'],
                'type' => $row['type'],
                'degree' => $s['degree'],
                'bridges' => $s['bridges'],
            ];
        }
        usort($items, static fn (array $a, array $b): int => ($b['degree'] <=> $a['degree']) ?: ($a['key'] <=> $b['key']));

        return QueryResult::found(array_slice($items, 0, max(1, $limit)));
    }

    /**
     * SPEC.md section 6.1: "community membership summary; requires `mapin:communities` to have
     * run". Reports not found, with no result to fall back on, until it has - communities are never
     * computed on demand from a query (SPEC.md section 8: analysis "runs on the stored graph, never
     * during extraction", and a query is even further removed from extraction than that). Per-node
     * membership is not duplicated here: it already surfaces through `node()`'s own generic
     * `meta.community` field once CommunityDetector has written it.
     */
    public function communities(): QueryResult
    {
        $summary = $this->store->getMeta('communities_summary');
        if ($summary === null) {
            return QueryResult::notFound();
        }

        return QueryResult::found([
            'communities' => json_decode($summary, true) ?? [],
            'computed_at' => $this->store->getMeta('communities_computed_at'),
            'resolution' => $this->store->getMeta('communities_resolution'),
        ]);
    }

    public function unresolved(?string $file, ?string $member, int $limit): QueryResult
    {
        $rows = $this->store->unresolvedRows($file, $member, max(1, $limit));

        return QueryResult::found(array_map(static fn (array $r): array => [
            'file' => $r['file_path'],
            'line' => $r['line'] !== null ? (int) $r['line'] : null,
            'kind' => $r['kind'],
            'expression' => $r['expression'],
            'receiver_hint' => $r['receiver_hint'],
            'member' => $r['member'],
            'candidates' => $r['candidates'] !== null ? json_decode((string) $r['candidates'], true) : null,
        ], $rows));
    }

    public function stats(): QueryResult
    {
        return QueryResult::found([
            'counts' => $this->store->counts(),
            'last_build' => $this->store->lastBuild(),
            'functional' => $this->store->functionalStats(),
        ]);
    }

    /**
     * CLI-only report for `mapin:docs` (SPEC.md section 9), not a section 6.1 tool in its own
     * right - `docs {key}` is the shared CLI/MCP tool; this is the build-side counterpart to it,
     * the same way `stats` reports on the whole graph after `mapin:build`.
     */
    public function docsSummary(): QueryResult
    {
        return QueryResult::found($this->store->docsCounts());
    }

    /**
     * Wraps a QueryResult in the response contract every tool shares (SPEC.md section 6): found
     * results carry the result and, when set, a confidence; not-found results carry suggestions
     * instead, labelled as such and never substituted for a real answer. The graph block (build
     * staleness) is attached either way, so a caller always knows how current the answer is.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function envelope(string $tool, array $args, QueryResult $result): array
    {
        $graph = $this->graphBlock();

        if (! $result->found) {
            // Purely local (query_misses lives in this project's own graph.sqlite, same as every
            // other table) - never sent anywhere on its own. `mapin:misses` (SPEC.md section 13)
            // is the only thing that ever reads this, and only when a human runs it explicitly.
            $this->store->recordQueryMiss($tool, $args, $result->suggestions);

            return [
                'found' => false,
                'query' => ['tool' => $tool, ...$args],
                'suggestions' => $result->suggestions,
                'graph' => $graph,
            ];
        }

        $response = [
            'found' => true,
            'query' => ['tool' => $tool, ...$args],
            'result' => $result->result,
            'graph' => $graph,
        ];
        if ($result->confidence !== null) {
            $response['confidence'] = $result->confidence;
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function graphBlock(): array
    {
        $lastBuild = $this->store->lastBuild();
        $builtCommit = $lastBuild['commit_hash'] ?? null;
        // A graph built before this version still answers, without what this version keeps.
        $features = $lastBuild === null ? null : $this->store->getMeta(BuildFeatures::META_KEY);
        $missing = $lastBuild === null ? [] : BuildFeatures::missing($features);

        return [
            'built_commit' => $builtCommit,
            'head_commit' => $this->git->headCommit($this->projectRoot),
            'files_changed_since_build' => $this->git->filesChangedSince($this->projectRoot, $builtCommit),
            'built_at' => $lastBuild['finished_at'] ?? null,
            ...($missing === [] ? [] : ['full_build' => ['missing' => array_keys($missing), 'advice' => BuildFeatures::advice($features)]]),
        ];
    }

    /**
     * @param  array<int, array<string,mixed>>  $rows
     * @return array<int, array{key: string, score: float}>
     */
    private function toSuggestions(array $rows): array
    {
        return array_map(static fn (array $r): array => ['key' => $r['key'], 'score' => 0.6], array_slice($rows, 0, 5));
    }

    /** @return array<string,int> */
    private function edgeTypeCounts(\PDO $pdo, string $column, int $nodeId): array
    {
        $stmt = $pdo->prepare("SELECT type, COUNT(*) c FROM edges WHERE {$column} = ? GROUP BY type");
        $stmt->execute([$nodeId]);

        return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** @return array<string,mixed>|null */
    /** @return string[] */
    private function relatedKeys(\PDO $pdo, string $edgeType, ?int $fromId = null, ?int $toId = null): array
    {
        if ($fromId !== null) {
            $stmt = $pdo->prepare('SELECT targets.key FROM edges JOIN nodes targets ON targets.id = edges.to_id WHERE edges.type = ? AND edges.from_id = ?');
            $stmt->execute([$edgeType, $fromId]);
        } else {
            $stmt = $pdo->prepare('SELECT source.key FROM edges JOIN nodes source ON source.id = edges.from_id WHERE edges.type = ? AND edges.to_id = ?');
            $stmt->execute([$edgeType, $toId]);
        }

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array<int,array{relation:string,target:string}> */
    private function relationsFrom(\PDO $pdo, int $nodeId): array
    {
        $stmt = $pdo->prepare(
            "SELECT targets.key AS target, json_extract(edges.meta, '$.relation') AS relation
             FROM edges JOIN nodes targets ON targets.id = edges.to_id
             WHERE edges.type = 'relates' AND edges.from_id = ?",
        );
        $stmt->execute([$nodeId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return string[] migration files with a touches_table edge to this table */
    private function tablesTouchedIn(\PDO $pdo, string $tableKey): array
    {
        $stmt = $pdo->prepare(
            "SELECT DISTINCT files.path FROM edges
             JOIN nodes t ON t.key = ?
             JOIN files ON files.id = edges.file_id
             WHERE edges.type = 'touches_table' AND edges.to_id = t.id",
        );
        $stmt->execute([$tableKey]);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Job/command are not distinct node types (they are `class` nodes); this is a lightweight, one-hop heuristic, not the full category system SPEC.md section 3.4 describes. */
    /** Whether a node's meta marks it as part of a test. */
    private static function isTest(mixed $metaJson): bool
    {
        if (! is_string($metaJson) || ! str_contains($metaJson, '"test"')) {
            return false;
        }
        $meta = json_decode($metaJson, true);

        return is_array($meta) && ($meta['test'] ?? false) === true;
    }

    private function classify(string $nodeType, ?string $metaJson): string
    {
        if ($nodeType !== 'class') {
            return $nodeType;
        }
        $meta = json_decode($metaJson ?? '{}', true) ?? [];
        foreach ($meta['interfaces'] ?? [] as $interface) {
            if (str_ends_with($interface, 'ShouldQueue')) {
                return 'job';
            }
        }
        if (str_ends_with((string) ($meta['parent'] ?? ''), '\Command') || $meta['parent'] === 'Illuminate\Console\Command') {
            return 'command';
        }

        return 'class';
    }
}
