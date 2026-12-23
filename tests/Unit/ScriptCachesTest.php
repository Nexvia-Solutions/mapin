<?php

declare(strict_types=1);

use Mapin\Functional\Script\Scope;
use Mapin\Functional\Script\ScriptModules;
use Mapin\Functional\Script\ScriptMounts;

/**
 * What the script readers remember of a function (the names it declares, its state setters) is
 * kept while that function's module is: with a small memory budget the modules are dropped and
 * parsed again, and PHP reuses the ids of the nodes it freed, so a cache keyed by object id gave
 * one function what another one declared.
 */
it('reads each function on its own when the memory budget drops modules between reads', function () {
    $dir = sys_get_temp_dir().'/mapin-script-caches-'.getmypid();
    @mkdir($dir);
    $stale = [];
    try {
        for ($i = 0; $i < 40; $i++) {
            $label = $i % 2 === 0 ? 'Uno' : 'Dos';
            file_put_contents($dir.'/a.jsx', "export default function A() { const label = '{$label}'; return <b>{label}</b>; }\n");
            // A budget of one byte keeps no module once another is read.
            $modules = new ScriptModules($dir.'/', 1);
            $module = $modules->get('a.jsx');
            $fn = $module?->exported('default');
            $scope = new Scope($module ?? throw new LogicException('a.jsx does not parse'), $fn);
            $found = $scope->lookup('label', $modules);
            $read = ScriptMounts::stringValue($found['node'] ?? null);
            if ($read !== $label) {
                $stale[] = "{$i}: {$label} read as ".var_export($read, true);
            }
            unset($modules, $module, $fn, $scope, $found);
            gc_collect_cycles();
        }
    } finally {
        @unlink($dir.'/a.jsx');
        @rmdir($dir);
    }

    expect($stale)->toBe([]);
});
