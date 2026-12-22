<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Mapin\BuildRunner;
use Mapin\Extract\Js\TypeStripper;
use Mapin\Graph\RouteShape;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

/**
 * Express routes (SPEC.md section 4.10), on tests/Fixtures/express-app: an invented staff app with
 * an app that mounts routers (by import, by an inline require, as a property of a module, a
 * sub-app), middleware registered before and after a mount, a check written as a middleware call
 * and as a constant that holds one, handlers in place, wrapped and built by a factory, a second
 * app in ES modules, a raw http server whose route is declared, a test that makes an app of its
 * own, and a panel that calls the API through an axios client with a baseURL. The build runs
 * without booting anything, the way the standalone host runs it.
 */
function expressProject(): string
{
    $project = sys_get_temp_dir().'/mapin-express-'.bin2hex(random_bytes(6));
    File::copyDirectory(dirname(__DIR__).'/Fixtures/express-app', $project);

    return $project;
}

function expressBuild(string $project, bool $full = true): SqliteStore
{
    (new BuildRunner(new TypeStripper))->run($project, $project.'/.mapin/graph.sqlite', [''], [], [], $full, functionalOptions: [
        'authorization' => ['calls' => [['name' => 'requireRight', 'checks' => [['kind' => 'permission', 'arg' => 0]]]], 'authentication_middleware' => ['requireUser']],
        'routes' => [
            ['method' => 'POST', 'uri' => '/webhook', 'handler' => 'src/webhook.js#receive'],
            ['method' => 'GET', 'uri' => '/gone', 'handler' => 'src/webhook.js#nothing'],
        ],
    ]);

    return new SqliteStore($project.'/.mapin/graph.sqlite');
}

/** @return array<string, array<string,mixed>> route key => meta */
function expressRoutes(SqliteStore $store): array
{
    $routes = [];
    foreach ($store->pdo()->query("SELECT key, meta FROM nodes WHERE type = 'route' ORDER BY key")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $routes[$row['key']] = json_decode((string) $row['meta'], true);
    }

    return $routes;
}

/** @return array<string, string> route key => handler key */
function expressHandlers(SqliteStore $store): array
{
    return $store->pdo()->query(
        "SELECT r.key, h.key FROM edges e JOIN nodes r ON r.id = e.from_id JOIN nodes h ON h.id = e.to_id WHERE e.type = 'routes_to'",
    )->fetchAll(PDO::FETCH_KEY_PAIR);
}

beforeEach(function () {
    $this->project = expressProject();
});

afterEach(function () {
    File::deleteDirectory($this->project);
});

it('puts the routes of every app together across the routers it mounts', function () {
    $routes = expressRoutes(expressBuild($this->project));

    expect(array_keys($routes))->toBe([
        'route:GET /admin/ping',
        'route:GET /api/accounts/status',
        'route:GET /api/notes',
        'route:GET /api/reports',
        'route:GET /api/staff',
        'route:GET /extras/after',
        'route:GET /extras/audit',
        'route:GET /extras/closed',
        'route:GET /extras/demo',
        'route:GET /extras/guarded',
        'route:GET /extras/spread',
        'route:GET /extras/unknown',
        'route:GET /gone',
        'route:GET /health',
        'route:GET /w/daily',
        'route:PATCH /api/staff/:id',
        'route:POST /api/accounts/lock',
        'route:POST /api/notes',
        'route:POST /api/session',
        'route:POST /api/staff/:id/promote',
        'route:POST /hooks/payments',
        'route:POST /webhook',
    ]);
    // The test's own app is no route of the project; a sub-app mounted by another is no root.
    expect($routes)->not->toHaveKey('route:GET /fake')->not->toHaveKey('route:GET /ping');

    $staff = $routes['route:PATCH /api/staff/:id'];
    expect($staff['origin'])->toBe('express')
        ->and($staff['file'])->toBe('src/api.js')
        ->and($staff['line'])->toBe(34)
        ->and($staff['methods'])->toBe(['PATCH'])
        ->and($staff['mounted'])->toBe(['src/server.js:app', 'src/api.js:router']);
    expect($routes['route:POST /webhook']['origin'])->toBe('declared');
});

it('applies middleware in the order it is registered, also across a mount', function () {
    $routes = expressRoutes(expressBuild($this->project));

    // Before requireUser, in the router and in the open router mounted before it.
    expect($routes['route:POST /api/session']['middleware'])->toBe(['logger.requestId', 'gate']);
    expect($routes['route:GET /api/accounts/status']['middleware'])->toBe(['logger.requestId', 'gate']);
    // After it. The closed router's own `use(audit)` runs for every request that goes through it,
    // so it stays in front of what the parent registers after mounting it, as in Express.
    expect($routes['route:POST /api/accounts/lock']['middleware'])->toBe(['logger.requestId', 'gate', 'requireUser', 'audit']);
    expect($routes['route:GET /api/staff']['middleware'])->toBe(['logger.requestId', 'gate', 'requireUser', 'audit', 'requireRight("view_staff")']);
    // A path a middleware was mounted on is its scope: /api's gate does not reach /health.
    expect($routes['route:GET /health']['middleware'])->toBe(['logger.requestId']);
    expect($routes['route:GET /w/daily'])->not->toHaveKey('middleware');
});

it('hangs each route from its handler: in place, wrapped, imported, or built by a factory', function () {
    $store = expressBuild($this->project);
    $handlers = expressHandlers($store);

    expect($handlers)->toMatchArray([
        'route:GET /health' => 'function:src/server.js#app.get /health',
        'route:POST /api/session' => 'function:src/auth.js#signIn',
        'route:GET /api/staff' => 'function:src/api.js#router.get /staff',
        'route:POST /api/staff/:id/promote' => 'function:src/api.js#router.post /staff/:id/promote',
        'route:PATCH /api/staff/:id' => 'function:src/api.js#updateStaff',
        'route:GET /api/notes' => 'function:src/api.js#listNotes',
        'route:POST /api/notes' => 'function:src/api.js#addNote',
        'route:GET /api/reports' => 'function:src/reports.js#summary',
        'route:GET /api/accounts/status' => 'function:src/accounts.js#status',
        'route:POST /api/accounts/lock' => 'function:src/accounts.js#lockFactory',
        'route:POST /hooks/payments' => 'function:src/hooks.js#receive',
        'route:GET /admin/ping' => 'function:src/admin.js#ping',
        'route:GET /w/daily' => 'function:src/worker/reports.mjs#daily',
        'route:POST /webhook' => 'function:src/webhook.js#receive',
    ]);
    // A factory says less than a function the route runs itself.
    $lock = $store->pdo()->query("SELECT e.confidence, e.meta FROM edges e JOIN nodes r ON r.id = e.from_id WHERE e.type = 'routes_to' AND r.key = 'route:POST /api/accounts/lock'")->fetch(PDO::FETCH_ASSOC);
    expect((float) $lock['confidence'])->toBe(0.6)->and(json_decode($lock['meta'], true))->toBe(['factory' => true]);

    // The function in place is a symbol of its own: what it calls is its, not the module's.
    $callees = (new Query($store, $this->project))->callees('function:src/api.js#router.get /staff', 1)->result;
    expect(array_column($callees, 'key'))->toContain('function:src/api.js#listStaff');
});

it('reads a check written as a middleware call, also through a constant that holds one', function () {
    $store = expressBuild($this->project);
    $routes = expressRoutes($store);

    expect($routes['route:GET /api/staff']['controls'])->toBe([['kind' => 'permission', 'name' => 'view_staff', 'via' => 'requireRight', 'middleware' => 'requireRight("view_staff")']]);
    expect($routes['route:POST /api/staff/:id/promote']['controls'])->toBe([['kind' => 'permission', 'name' => 'manage_staff', 'via' => 'requireRight', 'middleware' => 'requireBoss']]);
    expect($routes['route:GET /api/notes'])->not->toHaveKey('controls');

    $access = (new Query($store, $this->project))->access(['route' => 'route:POST /api/staff/:id/promote'])->result['route'];
    expect($access['protected'])->toBeTrue()
        ->and($access['controls'][0]['kind'])->toBe('permission')
        ->and($access['controls'][0]['name'])->toBe('manage_staff')
        ->and($access['controls'][0]['mechanism'])->toBe('middleware:requireRight');
    // requireUser is declared as authentication and requireBoss was read as a check: what is
    // left is the middleware the project never classified.
    expect($access['unclassified_middleware'])->toBe(['logger.requestId', 'gate', 'audit']);
});

it('reports a path only known at runtime and a declared handler that is not there', function () {
    $store = expressBuild($this->project);

    $rows = $store->pdo()->query("SELECT f.path, u.kind, u.expression FROM unresolved u JOIN files f ON f.id = u.file_id WHERE u.receiver_hint = 'express' AND u.kind NOT IN ('registers', 'uses_middleware')")->fetchAll(PDO::FETCH_NUM);
    expect($rows)->toBe([['src/api.js', 'route_path', 'dynamicPath']]);

    $warnings = $store->pdo()->query('SELECT warning FROM build_warnings')->fetchAll(PDO::FETCH_COLUMN);
    expect(implode("\n", $warnings))->toContain('express: the handler of GET /gone in mapin.routes, src/webhook.js#nothing, is not a function of the graph');
});

it('flattens an array of middleware, as Express does, and reads the checks in it', function () {
    $routes = expressRoutes(expressBuild($this->project));

    expect($routes['route:GET /extras/audit']['middleware'])->toBe(['logger.requestId', 'requireUser', 'requireRight("see_audit")'])
        ->and($routes['route:GET /extras/audit']['controls'][0]['name'])->toBe('see_audit');
});

it('expands an array a constant of the module holds, also spread, and reports a spread it cannot read', function () {
    $store = expressBuild($this->project);
    $routes = expressRoutes($store);

    foreach (['route:GET /extras/guarded', 'route:GET /extras/spread'] as $key) {
        expect($routes[$key]['middleware'])->toBe(['logger.requestId', 'requireUser', 'requireRight("see_reports")'])
            ->and($routes[$key]['controls'][0]['name'])->toBe('see_reports');
    }
    expect($routes['route:GET /extras/unknown']['middleware'])->toBe(['logger.requestId', '...rights.guards']);

    $rows = $store->pdo()->query(
        "SELECT f.path, u.line, u.member, u.expression FROM unresolved u JOIN files f ON f.id = u.file_id WHERE u.receiver_hint = 'express' AND u.kind = 'uses_middleware'",
    )->fetchAll(PDO::FETCH_NUM);
    expect($rows)->toBe([['src/extras.js', 48, 'GET /extras/unknown', '...rights.guards']]);
});

it('reads a route registered under a top-level if, marked with its condition', function () {
    $store = expressBuild($this->project);
    $routes = expressRoutes($store);

    expect($routes['route:GET /extras/demo']['when'])->toBe(['process.env.DEMO'])
        ->and($routes['route:GET /extras/closed']['when'])->toBe(['!(process.env.DEMO)', 'process.env.CLOSED'])
        ->and($routes['route:GET /extras/after'])->not->toHaveKey('when');
    expect(expressHandlers($store)['route:GET /extras/demo'])->toBe('function:src/extras.js#demo');

    // A check that only runs when the condition holds is listed, not counted as protection.
    $access = (new Query($store, $this->project))->access(['route' => 'route:GET /extras/demo'])->result['route'];
    expect($access['protected'])->toBeFalse()
        ->and($access['weak'][0]['name'])->toBe('demo')
        ->and($access['weak'][0]['guard'])->toBe('when');
    expect((new Query($store, $this->project))->route('GET /extras/demo')->result['when'])->toBe(['process.env.DEMO']);
});

it('reports a registration inside a function, in a loop or on a router a function makes, with its line', function () {
    $store = expressBuild($this->project);

    $rows = $store->pdo()->query(
        "SELECT f.path, u.line, u.member, u.expression FROM unresolved u JOIN files f ON f.id = u.file_id WHERE u.receiver_hint = 'express' AND u.kind = 'registers' ORDER BY u.line",
    )->fetchAll(PDO::FETCH_NUM);

    expect($rows)->toBe([
        ['src/extras.js', 21, 'POST /later', 'router.post("/later", audit)'],
        ['src/extras.js', 26, 'GET "/loop-" + n', 'router.get("/loop-" + n, audit)'],
        ['src/extras.js', 31, 'GET /made', 'made.get("/made", audit)'],
        // Two on one line are two rows.
        ['src/extras.js', 51, 'GET /fast', 'router.get("/fast", audit)'],
        ['src/extras.js', 51, 'POST /slow', 'router.post("/slow", audit)'],
    ]);
    // None of them is made a route, and a parameter named router is not the module's.
    expect(expressRoutes($store))->not->toHaveKey('route:POST /extras/later')->not->toHaveKey('route:GET /extras/made/made');
});

it('links the calls of the panel through the client baseURL', function () {
    $store = expressBuild($this->project);

    $requests = $store->pdo()->query(
        "SELECT e.line, r.key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes r ON r.id = e.to_id WHERE e.type = 'requests' AND f.key = 'file:panel/Staff.jsx' ORDER BY e.line",
    )->fetchAll(PDO::FETCH_NUM);

    expect($requests)->toBe([
        [8, 'route:POST /api/session'],
        [9, 'route:GET /api/staff'],
        [10, 'route:PATCH /api/staff/:id'],
        // An env var with a string to fall back on reads as that string.
        [12, 'route:GET /api/notes'],
        // A baseURL only known at runtime (the page's own origin) leaves the URL as it is.
        [13, 'route:GET /health'],
    ]);
});

it('puts the routes together again on an incremental build', function () {
    expressBuild($this->project);

    $api = $this->project.'/src/api.js';
    file_put_contents($api, str_replace(
        "router.route(\"/notes\")\n  .get(wrap(listNotes))\n  .post(wrap(addNote));",
        'router.get("/archive", wrap(listNotes));',
        (string) file_get_contents($api),
    ));
    $store = expressBuild($this->project, full: false);
    $routes = expressRoutes($store);

    expect($routes)->toHaveKey('route:GET /api/archive')
        ->not->toHaveKey('route:GET /api/notes')
        ->not->toHaveKey('route:POST /api/notes');
    expect(expressHandlers($store)['route:GET /api/archive'])->toBe('function:src/api.js#listNotes');
    // Every other route is still there, with its handler.
    expect($routes)->toHaveKey('route:GET /w/daily')->toHaveKey('route:POST /webhook');
    expect(expressHandlers($store))->toHaveKey('route:POST /api/session');
});

it('reads an Express parameter as a parameter of the route shape', function (string $uri, string $shape) {
    expect(RouteShape::of($uri))->toBe($shape);
})->with([
    ['/api/staff/:id', 'api/staff/{}'],
    ['/api/staff/:id?/notes', 'api/staff/{}/notes'],
    ['/files/:name(\\d+)', 'files/{}'],
    ['admin/books/{book}/cover', 'admin/books/{}/cover'],
    ['/api/time:now', 'api/time:now'],
]);
