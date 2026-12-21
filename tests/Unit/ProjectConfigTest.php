<?php

declare(strict_types=1);

use Mapin\Host\InvalidProjectConfig;
use Mapin\Host\ProjectConfig;

function projectConfigTestRoot(?string $json): string
{
    $root = sys_get_temp_dir().'/mapin-project-config-'.bin2hex(random_bytes(6));
    mkdir($root);
    if ($json !== null) {
        file_put_contents($root.'/mapin.json', $json);
    }

    return $root;
}

it('indexes the whole project, minus dot-folders and build output, when there is no mapin.json', function () {
    $config = ProjectConfig::load(projectConfigTestRoot(null));

    expect($config->file)->toBeNull()
        ->and($config->warnings)->toBe([])
        ->and($config->config['paths'])->toBe([''])
        ->and($config->config['auto_paths'])->toBeFalse()
        ->and($config->config['vendor_paths'])->toBe([]);

    $excluded = static fn (string $path): bool => array_filter(
        $config->config['exclude'],
        static fn (string $glob): bool => fnmatch($glob, $path),
    ) !== [];

    expect($excluded('.claude/worktrees/copy/src/index.js'))->toBeTrue()
        ->and($excluded('panel/.vite/deps/react.js'))->toBeTrue()
        ->and($excluded('panel/dist/assets/index-3f2a.js'))->toBeTrue()
        ->and($excluded('vendor/jquery.min.js'))->toBeTrue()
        ->and($excluded('src/routes.js'))->toBeFalse()
        ->and($excluded('panel/src/api/client.js'))->toBeFalse()
        ->and($excluded('docs/build-notes.md'))->toBeFalse();
});

it('replaces a default with the value mapin.json sets and keeps the rest', function () {
    $config = ProjectConfig::load(projectConfigTestRoot(json_encode([
        '$comment' => 'read by Mapin',
        'paths' => ['./src', 'panel/src/', '.'],
        'exclude' => ['src/legacy/*'],
    ])));

    expect($config->file)->toEndWith('/mapin.json')
        ->and($config->warnings)->toBe([])
        ->and($config->config['paths'])->toBe(['src', 'panel/src', ''])
        ->and($config->config['exclude'])->toBe(['src/legacy/*'])
        ->and($config->config['auto_paths'])->toBeFalse();
});

it('reports a key it does not read instead of failing, so a file written for a newer Mapin still works', function () {
    $config = ProjectConfig::load(projectConfigTestRoot(json_encode(['paths' => ['src'], 'http_helpers' => ['vendorFetch']])));

    expect($config->config['paths'])->toBe(['src'])
        ->and($config->warnings)->toHaveCount(1)
        ->and($config->warnings[0])->toContain('"http_helpers"')
        ->and($config->warnings[0])->toContain('paths, exclude');
});

it('stops with what to fix when mapin.json cannot be used', function (string $json, string $expected) {
    expect(fn () => ProjectConfig::load(projectConfigTestRoot($json)))
        ->toThrow(InvalidProjectConfig::class, $expected);
})->with([
    'not JSON' => ['{"paths": ["src"],}', 'is not valid JSON'],
    'a list, not an object' => ['["src"]', 'must be a JSON object'],
    'paths as a string' => ['{"paths": "src"}', '"paths"'],
    'a path that is not a string' => ['{"paths": ["src", 3]}', 'must be a list of strings'],
    'auto_paths as a string' => ['{"auto_paths": "yes"}', 'must be true or false'],
    'memory_limit as a number' => ['{"memory_limit": 512}', 'PHP memory size'],
]);

it('takes an empty object as the defaults', function () {
    expect(ProjectConfig::load(projectConfigTestRoot('{}'))->config)->toBe(ProjectConfig::DEFAULTS);
});
