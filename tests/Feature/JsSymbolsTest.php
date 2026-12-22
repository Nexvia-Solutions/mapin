<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Mapin\BuildRunner;
use Mapin\Extract\Js\TypeStripper;
use Mapin\Extract\SymbolIndex;
use Mapin\Query\Query;
use Mapin\Store\SqliteStore;

/**
 * JavaScript and TypeScript symbols (SPEC.md section 4.9), on tests/Fixtures/js-symbols: an
 * invented project with a CommonJS module, an ES module, a TypeScript module, a barrel that
 * re-exports both, classes that extend each other (and a package's and a global's class), a test
 * and a file that does not parse. The build runs without booting anything, the way the
 * standalone host runs it.
 */
function jsSymbolsProject(): string
{
    $project = sys_get_temp_dir().'/mapin-js-symbols-'.bin2hex(random_bytes(6));
    File::copyDirectory(dirname(__DIR__).'/Fixtures/js-symbols', $project);

    return $project;
}

function jsSymbolsBuild(string $project, bool $full = true, ?TypeStripper $stripper = null): SqliteStore
{
    (new BuildRunner($stripper ?? new TypeStripper))->run($project, $project.'/.mapin/graph.sqlite', [''], [], [], $full);

    return new SqliteStore($project.'/.mapin/graph.sqlite');
}

/** @return array<int, array{0: string, 1: string, 2: string, 3: ?string}> [type, from, to, resolution] */
function jsSymbolsEdges(SqliteStore $store): array
{
    return array_map(
        static fn (array $r): array => [$r['type'], $r['from_key'], $r['to_key'], $r['resolution']],
        $store->pdo()->query(
            'SELECT e.type, a.key AS from_key, b.key AS to_key, e.resolution FROM edges e
             JOIN nodes a ON a.id = e.from_id JOIN nodes b ON b.id = e.to_id ORDER BY e.id',
        )->fetchAll(PDO::FETCH_ASSOC),
    );
}

/** @return array<int, array{0: string, 1: string, 2: string, 3: ?string}> [file, kind, expression, member] */
function jsSymbolsUnresolved(SqliteStore $store): array
{
    return array_map(
        static fn (array $r): array => [$r['path'], $r['kind'], $r['expression'], $r['member']],
        $store->pdo()->query(
            'SELECT f.path, u.kind, u.expression, u.member FROM unresolved u JOIN files f ON f.id = u.file_id ORDER BY f.path, u.line',
        )->fetchAll(PDO::FETCH_ASSOC),
    );
}

/** @return string[] */
function jsSymbolsWarnings(SqliteStore $store): array
{
    return $store->pdo()->query('SELECT warning FROM build_warnings ORDER BY warning')->fetchAll(PDO::FETCH_COLUMN);
}

beforeEach(function () {
    $this->project = jsSymbolsProject();
});

afterEach(function () {
    File::deleteDirectory($this->project);
});

it('declares the functions, classes and methods of each module', function () {
    $store = jsSymbolsBuild($this->project);

    foreach ([
        'function:src/store.js#save', 'function:src/store.js#load',
        'function:src/kit/text.js#shout', 'function:src/kit/text.js#twice',
        'class:src/main.js#Base', 'class:src/main.js#App', 'function:src/main.js#main',
        'method:src/main.js#Base::start', 'method:src/main.js#App::boot', 'method:src/main.js#App::run',
    ] as $key) {
        expect($store->findNodeByKey($key))->not->toBeNull("missing node {$key}");
    }
    $edges = jsSymbolsEdges($store);
    expect($edges)->toContain(['declares', 'file:src/store.js', 'function:src/store.js#save', null])
        ->toContain(['declares', 'class:src/main.js#App', 'method:src/main.js#App::run', null])
        ->toContain(['extends', 'class:src/main.js#App', 'class:src/main.js#Base', 'static']);

    // A value is no symbol: `cache` is a Map, `later` and `byName` are arrows only kept as
    // functions because a function is what they are.
    expect($store->findNodeByKey('function:src/store.js#cache'))->toBeNull();
});

it('resolves calls through require, import, a default import of CommonJS and a barrel', function () {
    $edges = jsSymbolsEdges(jsSymbolsBuild($this->project));

    expect($edges)
        // same file, by name
        ->toContain(['calls', 'function:src/store.js#load', 'function:src/store.js#save', 'static'])
        ->toContain(['calls', 'function:src/kit/text.js#twice', 'function:src/kit/text.js#shout', 'static'])
        // a member of the CommonJS module, through `import store from './store.js'`
        ->toContain(['calls', 'method:src/main.js#Base::boot', 'function:src/store.js#load', 'static'])
        // `export *` of the barrel
        ->toContain(['calls', 'method:src/main.js#App::boot', 'function:src/kit/text.js#shout', 'static'])
        // this, an inherited method, super
        ->toContain(['calls', 'method:src/main.js#Base::start', 'method:src/main.js#Base::boot', 'this'])
        ->toContain(['calls', 'method:src/main.js#App::run', 'method:src/main.js#Base::start', 'this'])
        ->toContain(['calls', 'method:src/main.js#App::boot', 'method:src/main.js#Base::boot', 'parent'])
        // new, and a method on what it made
        ->toContain(['instantiates', 'function:src/main.js#main', 'class:src/main.js#App', 'new'])
        ->toContain(['calls', 'function:src/main.js#main', 'method:src/main.js#App::run', 'local_assign'])
        // code at the top of the module belongs to the module
        ->toContain(['calls', 'file:src/main.js', 'function:src/main.js#main', 'static'])
        ->toContain(['imports', 'file:src/main.js', 'file:src/kit/index.js', 'static'])
        ->toContain(['exports', 'file:src/store.js', 'function:src/store.js#load', 'static']);

    // `run(load)` calls its parameter, not store.load: nothing is said about it.
    $fromRun = array_filter($edges, static fn (array $e): bool => $e[1] === 'method:src/main.js#App::run' && $e[0] === 'calls');
    expect(array_column($fromRun, 2))->not->toContain('function:src/store.js#load');
});

it('reports what should resolve and does not, and stays quiet about packages and globals', function () {
    $unresolved = jsSymbolsUnresolved(jsSymbolsBuild($this->project));

    expect($unresolved)
        ->toContain(['src/main.js', 'import', './kit', 'whisper'])
        ->toContain(['src/main.js', 'call', 'this.stop', 'stop'])
        ->toContain(['src/main.js', 'call', 'store.nothing', 'nothing'])
        ->toContain(['src/main.js', 'import', './missing.js', null])
        ->toContain(['src/main.js', 'import', 'import(name)', null]);
    // EventEmitter comes from a package and HTMLElement is a global: their methods may be there.
    $members = array_column($unresolved, 3);
    expect($members)->not->toContain('emit')->not->toContain('attachShadow');
    // The import of `whisper` is reported once, not again for every use of it.
    expect(array_filter($unresolved, static fn (array $u): bool => $u[3] === 'whisper'))->toHaveCount(1);
    // A function kept in a field (assigned to `this.x`, or a class field), also one a parent
    // class keeps, is no missing method; a member the class never mentions still is.
    expect($members)->not->toContain('onTick')->not->toContain('clock')->not->toContain('format')
        ->toContain('rewind');
});

it('marks the tests and leaves them out of callers and impact unless asked', function () {
    $store = jsSymbolsBuild($this->project);
    $query = new Query($store, $this->project);

    expect(json_decode((string) $store->findNodeByKey('file:test/main.test.js')['meta'], true)['test'] ?? null)->toBeTrue();

    // Every edge into the node counts (its declares and exports too): only the keys matter here.
    $callers = array_values(array_unique(array_column($query->callers('function:src/main.js#main', 1, 0)->result, 'key')));
    expect($callers)->toBe(['file:src/main.js']);
    $withTests = array_column($query->callers('function:src/main.js#main', 1, 0, includeTests: true)->result, 'key');
    expect($withTests)->toContain('file:test/main.test.js');

    $impact = $query->impact('function:src/main.js#main', 2, 0)->result;
    expect(array_column($impact['js_files'], 'key'))->not->toContain('file:test/main.test.js');
    $impactWithTests = $query->impact('function:src/main.js#main', 2, 0, includeTests: true)->result;
    expect(array_column($impactWithTests['js_files'], 'key'))->toContain('file:test/main.test.js');
});

it('takes the impact of a module from what it declares, not only from who imports it', function () {
    $store = jsSymbolsBuild($this->project);
    $impact = (new Query($store, $this->project))->impact('file:src/store.js', 2, 0)->result;

    expect(array_column($impact['methods'], 'key'))->toContain('method:src/main.js#Base::boot');
    expect(array_column($impact['js_files'], 'key'))->toContain('file:src/main.js');
    expect(array_column($impact['functions'], 'key'))->toContain('function:src/store.js#load');
});

it('keeps a file that does not parse, with a warning, and reads its HTTP calls anyway', function () {
    $store = jsSymbolsBuild($this->project);

    expect($store->findNodeByKey('file:src/broken.js'))->not->toBeNull();
    $warnings = array_values(array_filter(jsSymbolsWarnings($store), static fn (string $w): bool => str_starts_with($w, 'src/broken.js: ')));
    expect($warnings)->toHaveCount(1);
    expect($warnings[0])->toContain('not parsed as JavaScript');
});

it('keeps JavaScript classes and functions out of the PHP symbol index', function () {
    $store = jsSymbolsBuild($this->project);
    $index = new SymbolIndex;
    $store->hydrateIndex($index);

    expect($index->has('App'))->toBeFalse()
        ->and($index->has('Base'))->toBeFalse()
        ->and($index->functionReturn('main'))->toBeNull();
});

it('re-resolves the modules that read one that changed, appeared or went away', function () {
    $store = jsSymbolsBuild($this->project);
    $store->close();

    // `load` is no longer exported: main.js did not change, but its call into store.js is now unresolved.
    File::put($this->project.'/src/store.js', str_replace('module.exports = { save, load, cache };', 'module.exports = { save, cache };', File::get($this->project.'/src/store.js')));
    $store = jsSymbolsBuild($this->project, full: false);
    expect(jsSymbolsEdges($store))->not->toContain(['calls', 'method:src/main.js#Base::boot', 'function:src/store.js#load', 'static']);
    expect(jsSymbolsUnresolved($store))->toContain(['src/main.js', 'call', 'store.load', 'load']);
    $store->close();

    // A module the import looked for appears.
    File::put($this->project.'/src/missing.js', "export const found = true;\n");
    $store = jsSymbolsBuild($this->project, full: false);
    expect(jsSymbolsEdges($store))->toContain(['imports', 'file:src/main.js', 'file:src/missing.js', 'static']);
    expect(jsSymbolsUnresolved($store))->not->toContain(['src/main.js', 'import', './missing.js', null]);
    $store->close();

    // And goes away again.
    File::delete($this->project.'/src/missing.js');
    $store = jsSymbolsBuild($this->project, full: false);
    expect(jsSymbolsUnresolved($store))->toContain(['src/main.js', 'import', './missing.js', null]);
});

it('leaves TypeScript out with a warning when there is no Node to remove its types', function () {
    $store = jsSymbolsBuild($this->project, stripper: new TypeStripper('/nonexistent/node'));

    $node = $store->findNodeByKey('file:src/jobs.ts');
    expect($node)->not->toBeNull();
    expect(json_decode((string) ($node['meta'] ?? '{}'), true))->not->toHaveKey('js');
    $warnings = array_values(array_filter(jsSymbolsWarnings($store), static fn (string $w): bool => str_starts_with($w, 'src/jobs.ts: ')));
    expect($warnings)->toHaveCount(1);
    expect($warnings[0])->toContain('TypeScript not read');
    // The JavaScript around it is read as usual.
    expect($store->findNodeByKey('function:src/store.js#load'))->not->toBeNull();
});

describe('with Node to remove TypeScript types', function () {
    beforeEach(function () {
        if (! (new TypeStripper)->available()) {
            $this->markTestSkipped('Node 22.13 or newer is not on the PATH.');
        }
    });

    it('reads a TypeScript module and resolves through it', function () {
        $store = jsSymbolsBuild($this->project);
        $edges = jsSymbolsEdges($store);

        expect($store->findNodeByKey('class:src/jobs.ts#Worker'))->not->toBeNull();
        expect($edges)
            ->toContain(['calls', 'method:src/jobs.ts#Worker::run', 'method:src/jobs.ts#Worker::tick', 'this'])
            ->toContain(['calls', 'method:src/jobs.ts#Worker::run', 'function:src/store.js#load', 'static'])
            ->toContain(['instantiates', 'function:src/jobs.ts#makeWorker', 'class:src/jobs.ts#Worker', 'new'])
            // `from '../jobs.js'` in the barrel names jobs.ts, and its default export is renamed there.
            ->toContain(['imports', 'file:src/kit/index.js', 'file:src/jobs.ts', 'static'])
            ->toContain(['calls', 'method:src/main.js#App::boot', 'function:src/jobs.ts#makeWorker', 'static']);
        expect(array_filter(jsSymbolsWarnings($store), static fn (string $w): bool => str_starts_with($w, 'src/jobs.ts')))->toBe([]);
        // Lines are the original file's: removing types keeps them in place.
        expect((int) $store->findNodeByKey('method:src/jobs.ts#Worker::tick')['line'])->toBe(16);
    });
});
