<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Mapin\Mcp\Adapters\PathToolAdapter;
use Mapin\Mcp\Adapters\RouteToolAdapter;
use Mapin\Mcp\MapinServer;
use Mapin\Mcp\ToolSpec;

// A required argument the caller leaves out used to reach the tool as a PHP warning,
// 'Undefined array key "route"', which named the key but not what to send or how. Every tool now
// turns that call down before it runs, the same way on the MCP server and on mapin:query.

it('turns down, on every MCP tool, a call that leaves out a required argument, naming it and how to send it', function () {
    /** @var list<class-string> $adapters */
    $adapters = (new ReflectionClass(MapinServer::class))->getProperty('tools')->getDefaultValue();

    $checked = 0;
    foreach ($adapters as $adapter) {
        /** @var ToolSpec $spec */
        $spec = (fn () => $this->toolSpec())->call(app($adapter));
        $required = array_keys(array_filter($spec->arguments(), fn (array $arg): bool => $arg['required']));
        if ($required === []) {
            continue;
        }

        MapinServer::tool($adapter, [])
            ->assertHasErrors([
                'Mapin: the '.$spec->name().' tool needs ',
                ...array_map(fn (string $name): string => '"'.$name.'" (', $required),
                'Call it again with',
            ])
            ->assertDontSee('Undefined array key');
        $checked++;
    }

    // find, node, callers, callees, impact, path, route, screen, effects, skeleton, view, model, docs
    expect($checked)->toBeGreaterThanOrEqual(13);
});

it('names every missing argument with what it is, and an example of the call', function () {
    MapinServer::tool(PathToolAdapter::class, [])->assertHasErrors([
        'Mapin: the path tool needs "from" (Starting node key) and "to" (Target node key). '
            .'Call it again with them in the arguments, e.g. {"from":"...","to":"..."}.',
    ]);
});

it('names only what is missing, and counts a blank or null argument as missing', function () {
    MapinServer::tool(PathToolAdapter::class, ['from' => 'class:App\\Models\\Book', 'to' => '  '])
        ->assertHasErrors(['Mapin: the path tool needs "to" (Target node key). Call it again with it in the arguments, e.g. {"to":"..."}.'])
        ->assertDontSee('"from"');

    MapinServer::tool(RouteToolAdapter::class, ['route' => null])
        ->assertHasErrors(['Mapin: the route tool needs "route" (Route name, or "METHOD /uri")']);
});

it('turns down the same call on mapin:query, saying how to pass the argument there', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(Artisan::call('mapin:query', ['tool' => 'effects', '--arg' => []]))->toBe(1);
    expect(Artisan::output())->toContain('Mapin: the effects tool needs "route" (Route name, URL or path, or "METHOD /uri"). Run it again with --arg=route=<value>');

    expect(Artisan::call('mapin:query', ['tool' => 'path', '--arg' => ['from=class:App\\Models\\Book', 'to=']]))->toBe(1);
    expect(Artisan::output())->toContain('Mapin: the path tool needs "to" (Target node key). Run it again with --arg=to=<value>');

    // Optional arguments still get their defaults, and a call with everything it needs still runs.
    expect(Artisan::call('mapin:query', ['tool' => 'stats', '--arg' => []]))->toBe(0);
});
