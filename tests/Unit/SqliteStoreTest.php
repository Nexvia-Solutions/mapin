<?php

declare(strict_types=1);

use Mapin\Extract\Contracts\SourceFile;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;
use Mapin\Store\SqliteStore;

/**
 * Pure store-level tests, no Laravel app boot (same reasoning as LouvainTest/CommunityDetectorTest):
 * SqliteStore only ever needs a real file path.
 */
function sqliteStoreTestStore(): SqliteStore
{
    return new SqliteStore(sys_get_temp_dir().'/mapin-sqlite-store-test-'.bin2hex(random_bytes(6)).'.sqlite');
}

it('insertEdges counts every row SQLite\'s own null-distinct UNIQUE index actually keeps, not a PHP-side tuple dedup', function () {
    // Regression for a real bug (found 2026-09-08 verifying the middleware-count fix above against
    // a real application: the reported total came up 88 short of SqliteStore::counts()['edges']).
    // edges.line is nullable, and SQLite's own UNIQUE(type, from_id, to_id, file_id, line) treats
    // every NULL as distinct from every other NULL (standard SQL null-handling) - two Edge objects
    // sharing (type, from_id, to_id, file_id) with line: null are NOT the same row on conflict, they
    // are two real rows the table genuinely keeps. A first fix attempt built a PHP string key from
    // those same five columns and counted unique keys - correct for edges with a real line number,
    // silently wrong for line: null, because "null" concatenates the same way every time in PHP.
    $store = sqliteStoreTestStore();
    $store->upsertNodes([
        new Node(NodeType::ClassLike, 'App\A', 'class:App\A'),
        new Node(NodeType::ClassLike, 'App\B', 'class:App\B'),
    ], null);
    $ids = $store->nodeIds(['class:App\A', 'class:App\B']);

    // Same type, same from/to, no file (like a route or binding edge), no line - the exact shape
    // RouteExtractor's own uses_middleware edges take, and the shape that hid this in a real build.
    $edges = [
        new Edge(EdgeType::Calls, 'class:App\A', 'class:App\B', line: null),
        new Edge(EdgeType::Calls, 'class:App\A', 'class:App\B', line: null),
    ];

    $reported = $store->insertEdges($edges, $ids, null);

    $real = (int) $store->pdo()->query('SELECT COUNT(*) FROM edges')->fetchColumn();
    expect($reported)->toBe($real)
        ->and($real)->toBe(2); // SQLite really does keep both rows - this is not itself a bug to fix.
});

it('insertEdges still collapses a genuine duplicate edge (same file and line, both non-null) to the one row ON CONFLICT keeps', function () {
    // A real conflict only fires when every column in the UNIQUE tuple is non-null and equal - a
    // null file_id (the previous test) is already enough on its own for SQLite to treat two
    // otherwise-identical rows as distinct, regardless of line. This test needs a real file_id to
    // actually exercise the ON CONFLICT DO UPDATE path this method's own SQL declares.
    $store = sqliteStoreTestStore();
    $store->upsertNodes([
        new Node(NodeType::ClassLike, 'App\A', 'class:App\A'),
        new Node(NodeType::ClassLike, 'App\B', 'class:App\B'),
    ], null);
    $ids = $store->nodeIds(['class:App\A', 'class:App\B']);
    $fileId = $store->upsertFile(new SourceFile('app/A.php', '/tmp/app/A.php', 'php', 'deadbeef'), 100);

    $edges = [
        new Edge(EdgeType::Calls, 'class:App\A', 'class:App\B', line: 10),
        new Edge(EdgeType::Calls, 'class:App\A', 'class:App\B', line: 10),
    ];

    $reported = $store->insertEdges($edges, $ids, $fileId);

    $real = (int) $store->pdo()->query('SELECT COUNT(*) FROM edges')->fetchColumn();
    expect($reported)->toBe($real)
        ->and($real)->toBe(1);
});

it('findNodes surfaces an exact short-name match even when 25+ other nodes share the same substring', function () {
    // Regression for a real bug (found 2026-09-08 via mapin:find "ServiceOrder" against a real
    // application's graph: found: false for a model that genuinely exists). The old ORDER BY only
    // compared the search term against a node's full `key` ("class:App\Models\ServiceOrder" is
    // never equal to "ServiceOrder"), so it was a no-op for the single most common way this method
    // is called - searching by short name. With 226 real nodes matching `LIKE '%ServiceOrder%'`
    // (other classes it's a substring of, their methods, files, doc mentions), whichever 25 SQLite
    // happened to return first never had to include the real node, and Query::exactMatches() never
    // got a chance to see it - correct in itself, but only as good as what findNodes() hands it.
    $store = sqliteStoreTestStore();

    $decoys = [];
    for ($i = 0; $i < 30; $i++) {
        // Every decoy contains "ServiceOrder" as a substring (matching the LIKE clause) but none
        // is an exact key or short-name match - the same shape as ServiceOrderController,
        // ServiceOrderRepository, method:App\Models\ServiceOrder::save, etc. in the real graph.
        $decoys[] = new Node(NodeType::ClassLike, "App\\Models\\ServiceOrder{$i}", "class:App\\Models\\ServiceOrder{$i}");
    }
    $store->upsertNodes($decoys, null);

    // Inserted last, so it has the highest rowid - it would be the first one dropped by a plain
    // `LIMIT 25` over insertion order, exactly the failure mode this fix targets.
    $store->upsertNodes([
        new Node(NodeType::ClassLike, 'App\Models\ServiceOrder', 'class:App\Models\ServiceOrder'),
    ], null);

    // No type filter, matching how Query::find() calls this in the common case (mapin:find without
    // --type): with a type filter, SQLite can walk the nodes_type(type, name) index in name order,
    // which happens to put the exact-length "ServiceOrder" before the "ServiceOrder0".."29" decoys
    // and would mask the bug. Real unresolved searches mix multiple node types, so no type filter
    // is the realistic case - and the one the original report actually hit.
    $results = $store->findNodes('ServiceOrder');

    $keys = array_column($results, 'key');
    expect($keys)->toContain('class:App\Models\ServiceOrder');
});

it('recordQueryMiss writes one row, JSON-encoding args and suggestions', function () {
    $store = sqliteStoreTestStore();

    $store->recordQueryMiss('find', ['name' => 'Whatever', 'fuzzy' => false], [
        ['key' => 'class:App\Whatevs', 'score' => 0.8],
    ]);

    $rows = $store->unexportedQueryMisses();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['tool'])->toBe('find');
    expect(json_decode((string) $rows[0]['args'], true))->toBe(['name' => 'Whatever', 'fuzzy' => false]);
    expect(json_decode((string) $rows[0]['suggestions'], true))->toBe([['key' => 'class:App\Whatevs', 'score' => 0.8]]);
    expect($rows[0]['occurred_at'])->toBeString();
});

it('unexportedQueryMisses only returns rows markQueryMissesExported has not already covered', function () {
    $store = sqliteStoreTestStore();
    $store->recordQueryMiss('find', ['name' => 'A'], []);
    $store->recordQueryMiss('route', ['name' => 'B'], []);

    $firstBatch = $store->unexportedQueryMisses();
    expect($firstBatch)->toHaveCount(2);

    $store->markQueryMissesExported([$firstBatch[0]['id']], gmdate('c'));

    $remaining = $store->unexportedQueryMisses();
    expect($remaining)->toHaveCount(1)
        ->and($remaining[0]['id'])->toBe($firstBatch[1]['id']);

    // A third miss recorded after the export still shows up untouched - marking is scoped to the
    // exact ids passed in, not "everything as of some point in time".
    $store->recordQueryMiss('view', ['name' => 'C'], []);
    expect($store->unexportedQueryMisses())->toHaveCount(2);
});

it('recordBuildWarnings upserts by the warning text itself, never duplicating a warning that recurs across builds', function () {
    // The real recurrence pattern this is designed for: the SAME broken file produces the SAME
    // warning on every subsequent build until someone fixes it - with mapin:install-hooks that can
    // be many times a day. Unlike query_misses (a fresh row every single occurrence), one distinct
    // warning stays one row.
    $store = sqliteStoreTestStore();

    $store->recordBuildWarnings(['app/Broken.php: Syntax error on line 3']);
    $store->recordBuildWarnings(['app/Broken.php: Syntax error on line 3']);
    $store->recordBuildWarnings(['app/Broken.php: Syntax error on line 3']);

    $rows = $store->unexportedBuildWarnings();
    expect($rows)->toHaveCount(1);
    expect($rows[0]['warning'])->toBe('app/Broken.php: Syntax error on line 3');
    // Three separate calls can fall in two different seconds on a loaded machine, so the
    // timestamps are only ordered, not equal (this was flaky under a full parallel suite).
    expect($rows[0]['last_seen_at'] >= $rows[0]['first_seen_at'])->toBeTrue();
});

it('recordBuildWarnings moves last_seen_at forward on a later build without touching first_seen_at', function () {
    $store = sqliteStoreTestStore();
    $store->recordBuildWarnings(['app/Broken.php: Syntax error on line 3']);

    // Backdate first_seen_at directly (no need to actually wait out gmdate('c')'s 1-second
    // resolution to prove the point) - a build that recurs a while later should confirm the
    // problem is still there (last_seen_at moving forward) without losing when it was first found.
    $store->pdo()->exec("UPDATE build_warnings SET first_seen_at = '2020-01-01T00:00:00+00:00', last_seen_at = '2020-01-01T00:00:00+00:00'");

    $store->recordBuildWarnings(['app/Broken.php: Syntax error on line 3']);
    $row = $store->unexportedBuildWarnings()[0];

    expect($row['first_seen_at'])->toBe('2020-01-01T00:00:00+00:00');
    expect($row['last_seen_at'])->not->toBe('2020-01-01T00:00:00+00:00');
});

it('recordBuildWarnings records two genuinely different warnings as two separate rows', function () {
    $store = sqliteStoreTestStore();

    $store->recordBuildWarnings([
        'app/Broken.php: Syntax error on line 3',
        'resources/views/broken.blade.php: compiled output failed to parse - Syntax error on line 7',
    ]);

    expect($store->unexportedBuildWarnings())->toHaveCount(2);
});

it('unexportedBuildWarnings only returns rows markBuildWarningsExported has not already covered', function () {
    $store = sqliteStoreTestStore();
    $store->recordBuildWarnings(['A: broken', 'B: broken']);

    $firstBatch = $store->unexportedBuildWarnings();
    expect($firstBatch)->toHaveCount(2);

    $store->markBuildWarningsExported([$firstBatch[0]['id']], gmdate('c'));

    $remaining = $store->unexportedBuildWarnings();
    expect($remaining)->toHaveCount(1)
        ->and($remaining[0]['id'])->toBe($firstBatch[1]['id']);
});

it('clearRouteData only clears what the router owns', function () {
    $store = sqliteStoreTestStore();
    $store->upsertNodes([
        new Node(NodeType::Route, 'GET /gone', 'route:GET /gone'),
        new Node(NodeType::Route, 'GET /kept', 'route:GET /kept'),
        new Node(NodeType::Middleware, 'auth', 'middleware:auth'),
        new Node(NodeType::Middleware, 'old.route.only', 'middleware:old.route.only'),
        new Node(NodeType::Middleware, 'can:edit', 'middleware:can:edit'),
        new Node(NodeType::Method, 'Ctl::__construct', 'method:App\Ctl::__construct'),
    ], null);
    $ids = $store->nodeIds(['route:GET /gone', 'route:GET /kept', 'middleware:auth', 'middleware:old.route.only', 'middleware:can:edit', 'method:App\Ctl::__construct']);
    $store->insertEdges([
        new Edge(EdgeType::UsesMiddleware, 'route:GET /kept', 'middleware:auth'),
        new Edge(EdgeType::UsesMiddleware, 'route:GET /gone', 'middleware:old.route.only'),
        new Edge(EdgeType::UsesMiddleware, 'method:App\Ctl::__construct', 'middleware:can:edit', line: 12),
    ], $ids, null);

    $store->clearRouteData(['route:GET /kept', 'middleware:auth']);

    $keys = $store->pdo()->query('SELECT key FROM nodes ORDER BY key')->fetchAll(PDO::FETCH_COLUMN);
    expect($keys)->toBe(['method:App\Ctl::__construct', 'middleware:auth', 'middleware:can:edit', 'route:GET /kept'])
        ->and($store->nodeIds(['route:GET /kept'])['route:GET /kept'])->toBe($ids['route:GET /kept']);

    $edges = $store->pdo()->query("SELECT f.key || ' > ' || t.key FROM edges JOIN nodes f ON f.id = from_id JOIN nodes t ON t.id = to_id")->fetchAll(PDO::FETCH_COLUMN);
    expect($edges)->toBe(['method:App\Ctl::__construct > middleware:can:edit']);
});
