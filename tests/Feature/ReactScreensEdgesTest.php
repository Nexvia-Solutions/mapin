<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use ReactFixture\PlantController;

/**
 * SPEC.md section 4.4.1, the cases a review of the first version found: each one a control or a
 * route that went missing, or showed as certain, without a limit saying so. Every test writes a
 * small screen of its own over the garden fixture.
 */
beforeEach(function () {
    mapinCopyReactFixtures($this->app);
    config(['mapin.paths' => ['app/ReactFixture', 'resources/views/rx', 'resources/js/rx']]);
    Route::get('/garden/plants', [PlantController::class, 'index'])->name('plants.index');
    Route::get('/garden/plants/data', [PlantController::class, 'data'])->name('plants.data');
    Route::post('/garden/plants', [PlantController::class, 'store'])->name('plants.store');
    Route::delete('/garden/plants/{id}', [PlantController::class, 'destroy'])->name('plants.destroy');
});

afterEach(function () {
    mapinCleanupReactFixtures($this->app);
});

const EDGE_HEAD = "import React, { useEffect, useState, useMemo, useCallback } from 'react';\nimport axios from 'axios';\n";

const EDGE_MAIN = "import React from 'react';\nimport { createRoot } from 'react-dom/client';\nimport PlantList from './PlantList';\ncreateRoot(document.getElementById('plants-app')).render(<PlantList />);\n";

/**
 * Writes the screen's component (and, when given, its entry and view), builds, and returns the
 * skeleton of plants.index.
 *
 * @return array<string,mixed>
 */
function edgeScreen(string $component, ?string $main = null, ?string $view = null): array
{
    $base = app()->basePath();
    file_put_contents($base.'/resources/js/rx/PlantList.jsx', EDGE_HEAD.$component);
    file_put_contents($base.'/resources/js/rx/main.jsx', $main ?? EDGE_MAIN);
    file_put_contents($base.'/resources/views/rx/plants/index.blade.php', "@extends('rx.layouts.app')\n@section('content')\n".($view ?? '<div id="plants-app"></div>')."\n@endsection\n");
    Artisan::call('mapin:build', ['--full' => true]);
    Artisan::call('mapin:skeleton', ['screen' => 'plants.index', '--json' => true]);

    return json_decode(Artisan::output(), true)['result'];
}

/**
 * @param  array<string,mixed>  $skeleton
 * @return array<string,mixed>
 */
function edgeAction(array $skeleton, string $label): array
{
    foreach ($skeleton['actions'] as $action) {
        if (($action['label'] ?? null) === $label) {
            return $action;
        }
    }

    return [];
}

it('keeps a route certain when the handler also reaches it through an effect, and follows a function it already met at the depth cap', function () {
    $skeleton = edgeScreen(<<<'JSX'
export default function PlantList() {
    const [page, setPage] = useState(1);
    useEffect(() => { load(); }, [page]);
    function load() { axios.get('/garden/plants/data'); }
    function a() { b(); }
    function b() { c(); }
    function c() { d(); }
    function d() { e(); }
    function e() { axios.post('/garden/plants'); }
    function reload() {
        setPage(2);
        load();
    }
    function deepFirst() {
        a();
        d();
    }
    function tooDeep() { a(); }
    return (<div>
        <button type="button" onClick={reload}>Reload</button>
        <button type="button" onClick={deepFirst}>Deep first</button>
        <button type="button" onClick={tooDeep}>Too deep</button>
    </div>);
}
JSX);

    // setPage() reaches load() through the effect (possible), then the handler calls it itself.
    $reload = edgeAction($skeleton, 'Reload');
    expect($reload['route'] ?? null)->toBe('route:GET /garden/plants/data')
        ->and($reload['possible_routes'] ?? [])->not->toContain('route:GET /garden/plants/data');

    // d() is first met four calls deep, where the walk stops; the direct call to it goes on.
    expect(edgeAction($skeleton, 'Deep first')['route'] ?? null)->toBe('route:POST /garden/plants')
        ->and(edgeAction($skeleton, 'Deep first')['limits'] ?? [])->toBe([]);

    // Where nothing else reaches past the cap, the action says what was not followed.
    $tooDeep = edgeAction($skeleton, 'Too deep');
    expect($tooDeep['route'] ?? null)->toBeNull()
        ->and(implode(' ', $tooDeep['limits'] ?? []))->toContain('d()');
});

it('says once for a handler what the depth cap left out, naming each function', function () {
    $skeleton = edgeScreen(<<<'JSX'
export default function PlantList() {
    function e() { axios.post('/garden/plants'); }
    function d1() { e(); }
    function d2() { e(); }
    function d3() { e(); }
    function d4() { e(); }
    function d5() { e(); }
    function hub() { d1(); d2(); d3(); d4(); d5(); }
    function c() { hub(); }
    function b() { c(); }
    function a() { b(); }
    const [page, setPage] = useState(1);
    useEffect(() => { e(); }, [page]);
    function v() { setPage(2); }
    function y() { v(); }
    function x() { y(); }
    function w() { x(); }
    return (<div>
        <button type="button" onClick={a}>Wide</button>
        <button type="button" onClick={w}>Through an effect</button>
    </div>);
}
JSX);

    $wide = edgeAction($skeleton, 'Wide');
    expect(implode(' ', edgeAction($skeleton, 'Through an effect')['limits'] ?? []))->toContain('the effect that setPage() runs');
    expect($wide['limits'] ?? [])->toHaveCount(1)
        ->and($wide['limits'][0])->toContain('d1()')->toContain('d2()')->toContain('d3()')->toContain('2 more');
});

it('follows a function the handler passes by name to something that runs it', function () {
    $skeleton = edgeScreen(<<<'JSX'
function debounce(f) { return f; }
export default function PlantList() {
    function load() { axios.get('/garden/plants/data'); }
    function save() { axios.post('/garden/plants'); }
    function afterConfirm() { window.confirmar().then(load).catch(save); }
    function later() { setTimeout(load, 300); }
    function nextFrame() { requestAnimationFrame(save); }
    function always() { fetchAll().finally(save); }
    function calm() { window.lib.calm(save); }
    return (<div>
        <button type="button" onClick={afterConfirm}>Confirm</button>
        <button type="button" onClick={later}>Later</button>
        <button type="button" onClick={nextFrame}>Next frame</button>
        <button type="button" onClick={always}>Always</button>
        <button type="button" onClick={calm}>Calm</button>
    </div>);
}
JSX);

    expect(edgeAction($skeleton, 'Confirm')['routes'] ?? [])->toEqualCanonicalizing(['route:POST /garden/plants', 'route:GET /garden/plants/data'])
        ->and(edgeAction($skeleton, 'Later')['route'] ?? null)->toBe('route:GET /garden/plants/data')
        ->and(edgeAction($skeleton, 'Next frame')['route'] ?? null)->toBe('route:POST /garden/plants')
        ->and(edgeAction($skeleton, 'Always')['route'] ?? null)->toBe('route:POST /garden/plants');

    // A function given to something this reader does not know may run or not: possible.
    $calm = edgeAction($skeleton, 'Calm');
    expect($calm['route'] ?? null)->toBeNull()
        ->and($calm['possible_routes'] ?? [])->toBe(['route:POST /garden/plants']);
});

it('reads the same screens when the memory budget drops every module between reads', function () {
    $read = function (): array {
        Artisan::call('mapin:build', ['--full' => true]);
        Artisan::call('mapin:skeleton', ['screen' => 'plants.index', '--json' => true]);
        $skeleton = json_decode(Artisan::output(), true)['result'];
        unset($skeleton['graph']);

        return $skeleton;
    };
    $whole = $read();
    config(['mapin.functional.scripts.memory_budget' => 1]);

    expect($read())->toBe($whole)
        ->and(count($whole['actions']))->toBeGreaterThan(3);
});

it('draws the JSX a component keeps in useMemo, in a useCallback helper and in a let it assigns later', function () {
    $skeleton = edgeScreen(<<<'JSX'
export default function PlantList() {
    const [open, setOpen] = useState(false);
    const [mode, setMode] = useState('list');
    const rows = useMemo(() => <button type="button">Memo</button>, [open]);
    const renderRow = useCallback(() => <button type="button">Callback</button>, []);
    let content;
    if (open) {
        content = <button type="button">Let A</button>;
    } else if (mode === 'grid') {
        content = <button type="button">Let B</button>;
    } else {
        content = <button type="button">Let C</button>;
    }
    let footer = <button type="button">Footer</button>;
    if (mode === 'none') {
        footer = null;
    }
    return (<div>{rows}{renderRow()}{content}{footer}<button type="button">Normal</button></div>);
}
JSX);

    $shown = [];
    foreach ($skeleton['actions'] as $action) {
        $shown[$action['label']] = $action['shown_when'] ?? [];
    }

    expect(array_keys($shown))->toEqualCanonicalizing(['Memo', 'Callback', 'Let A', 'Let B', 'Let C', 'Footer', 'Normal'])
        ->and($shown['Let A'])->toBe(['open'])
        ->and($shown['Let B'])->toBe(['!(open)', "mode === 'grid'"])
        ->and($shown['Let C'])->toBe(['!(open)', "!(mode === 'grid')"])
        ->and($shown['Footer'])->toBe(["!(mode === 'none')"])
        ->and($shown['Memo'])->toBe([]);
});

it('keeps the conditions a nested if adds to a value one branch leaves as it was', function () {
    $skeleton = edgeScreen(<<<'JSX'
export default function PlantList() {
    const [x, setX] = useState(false);
    const [y, setY] = useState(false);
    let c = <button type="button">Kept</button>;
    if (x) {
        if (y) c = <button type="button">Nested</button>;
    } else {
        c = <button type="button">Other</button>;
    }
    return (<div>{c}</div>);
}
JSX);

    $shown = [];
    foreach ($skeleton['actions'] as $action) {
        $shown[$action['label']] = $action['shown_when'] ?? [];
    }

    expect($shown['Kept'] ?? null)->toBe(['x', '!(y)'])
        ->and($shown['Nested'] ?? null)->toBe(['x', 'y'])
        ->and($shown['Other'] ?? null)->toBe(['!(x)']);
});

it('takes every value a reassigned let holds in front of a URL, as possible', function () {
    $skeleton = edgeScreen(<<<'JSX'
let base = '/nowhere';
if (window.inGarden) { base = '/garden'; }
let other = '/garden';
if (window.mobile) { other = '/m'; }
const fixed = '/garden';
export default function PlantList() {
    let local = '/garden';
    function pick() { local = '/elsewhere'; }
    return (<div>
        <button type="button" onClick={() => axios.post(`${base}/plants`)}>Base</button>
        <button type="button" onClick={() => axios.post(`${other}/plants`)}>Other</button>
        <button type="button" onClick={() => axios.post(`${fixed}/plants`)}>Fixed</button>
        <button type="button" onClick={() => axios.post(`${local}/plants`)}>Local</button>
        <button type="button" onClick={pick}>Pick</button>
    </div>);
}
JSX);

    foreach (['Base', 'Other', 'Local'] as $label) {
        $action = edgeAction($skeleton, $label);
        expect($action['route'] ?? null)->toBeNull("{$label} has no certain route")
            ->and($action['possible_routes'] ?? [])->toBe(['route:POST /garden/plants'], "{$label} may post to the garden");
    }
    expect(edgeAction($skeleton, 'Fixed')['route'] ?? null)->toBe('route:POST /garden/plants');
});

it('reads the props a component gets through a spread', function () {
    $skeleton = edgeScreen(<<<'JSX'
function Box({ onSave, label, ...rest }) {
    return (<div>
        {onSave && <button type="button" onClick={onSave}>Spread {label}</button>}
        {label ? <input type="text" aria-label="Spread field" /> : null}
        <Inner {...rest} />
    </div>);
}
function Inner({ onRemove }) {
    return onRemove ? <button type="button" onClick={onRemove}>Rest</button> : null;
}
function Unknown({ onOpen }) {
    return (<div>{onOpen && <button type="button" onClick={onOpen}>Unread spread</button>}</div>);
}
export default function PlantList() {
    const props = { onSave: () => axios.post('/garden/plants'), label: 'Plant' };
    return (<div>
        <Box {...props} onRemove={(id) => axios.delete(`/garden/plants/${id}`)} />
        <Unknown {...window.gardenConfig} />
    </div>);
}
JSX);

    expect(edgeAction($skeleton, 'Spread Plant')['route'] ?? null)->toBe('route:POST /garden/plants')
        ->and(edgeAction($skeleton, 'Rest')['route'] ?? null)->toBe('route:DELETE /garden/plants/{id}')
        ->and(array_column($skeleton['fields'], 'label'))->toContain('Spread field');

    // A spread this reader cannot read may give any prop: the button is there, under its condition.
    expect(edgeAction($skeleton, 'Unread spread')['shown_when'] ?? null)->toBe(['onOpen']);
});

it('mounts each root on the element its own block names', function () {
    $main = <<<'JSX'
import React from 'react';
import { createRoot } from 'react-dom/client';
import PlantList, { Other } from './PlantList';
document.addEventListener('DOMContentLoaded', () => {
    {
        const el = document.getElementById('not-here');
        if (el) createRoot(el).render(<PlantList />);
    }
    {
        const el = document.getElementById('other-app');
        if (el) createRoot(el).render(<Other />);
    }
});
JSX;
    $skeleton = edgeScreen(
        "export function Other() { return <button type=\"button\">Other button</button>; }\nexport default function PlantList() { return <button type=\"button\">List button</button>; }\n",
        $main,
        '<div id="plants-app"></div><div id="other-app"></div>',
    );

    expect(array_column($skeleton['actions'], 'label'))->toBe(['Other button']);
});

it('does not draw a script the view only names in a comment', function () {
    file_put_contents(app()->basePath().'/resources/js/rx/old.jsx', "import React from 'react';\nimport { createRoot } from 'react-dom/client';\nfunction Old() { return <button type=\"button\">Old</button>; }\ncreateRoot(document.getElementById('plants-app')).render(<Old />);\n");
    $skeleton = edgeScreen(
        "export default function PlantList() { return <button type=\"button\">New</button>; }\n",
        null,
        "{{-- before: @vite('resources/js/rx/old.jsx') --}}\n<!-- <script src=\"resources/js/rx/old.jsx\"></script> -->\n<div id=\"plants-app\"></div>",
    );

    expect(array_column($skeleton['actions'], 'label'))->toBe(['New'])
        ->and(implode(' ', array_column($skeleton['limits'] ?? [], 'detail')))->not->toContain('old.jsx');
});

it('says when a component the project imports is not found, and not for one from a package', function () {
    $skeleton = edgeScreen(<<<'JSX'
import Missing from './NotThere';
import { NoSuchPart } from './ui';
import Picker from 'some-picker';
export default function PlantList() {
    return (<div><Missing /><NoSuchPart /><Picker /><button type="button">Kept</button></div>);
}
JSX);

    $details = implode("\n", array_column($skeleton['limits'] ?? [], 'detail'));
    expect($details)->toContain('Missing')->toContain('./NotThere')
        ->toContain('NoSuchPart')
        ->not->toContain('some-picker');
});

it('keeps two places of one control apart unless every pair of them can never show at once', function () {
    $skeleton = edgeScreen(<<<'JSX'
function One() { return <button type="button">One</button>; }
function Two() { return <button type="button">Two</button>; }
export default function PlantList() {
    const [a, setA] = useState(0);
    const [b, setB] = useState(0);
    const [c, setC] = useState(0);
    return (<div>
        {a ? <One /> : b ? <One /> : <One />}
        {(a && b || c) && <Two />}
        {!a && <Two />}
    </div>);
}
JSX);

    $labels = array_count_values(array_column($skeleton['actions'], 'label'));
    // One of three branches always shows: one control. `a && b || c` and `!a` can show together: two.
    expect($labels['One'] ?? 0)->toBe(1)
        ->and($labels['Two'] ?? 0)->toBe(2);
});

it('reads a prop written as text the way the browser does: any text but an empty one is true', function () {
    $skeleton = edgeScreen(<<<'JSX'
function Panel({ open, label }) {
    return (<div>{open && <button type="button">{label}</button>}</div>);
}
export default function PlantList() {
    return (<div>
        <Panel open="false" label="Written false" />
        <Panel open="0" label="Written zero" />
        <Panel open="" label="Empty" />
        <Panel open={false} label="Boolean false" />
    </div>);
}
JSX);

    expect(array_column($skeleton['actions'], 'label'))->toEqualCanonicalizing(['Written false', 'Written zero']);
});

it('drops an overlay that closes its modal and keeps one that is content', function () {
    $skeleton = edgeScreen(<<<'JSX'
export default function PlantList({ onClose }) {
    const [open, setOpen] = useState(true);
    return (<div>
        <div className="card"><div className="card-img-overlay" onClick={() => axios.get('/garden/plants/data')}>Plant photo</div></div>
        <div className="garden-overlay" onMouseDown={(e) => e.target === e.currentTarget && setOpen(false)}>
            <button type="button">Inside the modal</button>
        </div>
    </div>);
}
JSX);

    expect(array_column($skeleton['actions'], 'label'))->toEqualCanonicalizing(['Plant photo', 'Inside the modal']);
});
