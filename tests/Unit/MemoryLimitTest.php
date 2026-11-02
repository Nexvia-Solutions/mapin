<?php

declare(strict_types=1);

use Mapin\Support\MemoryLimit;

const MEMORY_LIMIT_MB = 1024 ** 2;

it('parses PHP shorthand into bytes and rejects anything else', function (string $value, ?int $bytes) {
    expect(MemoryLimit::bytes($value))->toBe($bytes);
})->with([
    ['128M', 128 * MEMORY_LIMIT_MB],
    ['1G', 1024 * MEMORY_LIMIT_MB],
    ['1024k', MEMORY_LIMIT_MB],
    ['512', 512],
    ['-1', -1],
    [' 2g ', 2048 * MEMORY_LIMIT_MB],
    ['', null],
    ['lots', null],
    ['1.5G', null],
]);

it('raises a stock 128M limit to the target', function () {
    expect(MemoryLimit::decide(128 * MEMORY_LIMIT_MB, 1024 * MEMORY_LIMIT_MB, null))->toBe(1024 * MEMORY_LIMIT_MB);
});

it('never lowers a limit that is already at or above the target', function () {
    expect(MemoryLimit::decide(1024 * MEMORY_LIMIT_MB, 1024 * MEMORY_LIMIT_MB, null))->toBeNull()
        ->and(MemoryLimit::decide(2048 * MEMORY_LIMIT_MB, 1024 * MEMORY_LIMIT_MB, null))->toBeNull();
});

it('leaves an unlimited limit alone', function () {
    expect(MemoryLimit::decide(-1, 1024 * MEMORY_LIMIT_MB, null))->toBeNull();
});

it('honors a target of -1 by making the limit unlimited', function () {
    expect(MemoryLimit::decide(128 * MEMORY_LIMIT_MB, -1, null))->toBe(-1);
});

it('stays under half of a container limit instead of letting the kernel kill the container', function () {
    // The real incident this guards: an 800 MB container asked to run PHP at 2 GB. PHP never
    // stops itself before the container does, so the kernel kills the whole container.
    $container = 800 * MEMORY_LIMIT_MB;

    expect(MemoryLimit::decide(512 * MEMORY_LIMIT_MB, 1024 * MEMORY_LIMIT_MB, $container))->toBeNull('cap is 400M, already below the current 512M, so leave it')
        ->and(MemoryLimit::decide(128 * MEMORY_LIMIT_MB, 1024 * MEMORY_LIMIT_MB, $container))->toBe(400 * MEMORY_LIMIT_MB)
        ->and(MemoryLimit::decide(128 * MEMORY_LIMIT_MB, 1024 * MEMORY_LIMIT_MB, 4096 * MEMORY_LIMIT_MB))->toBe(1024 * MEMORY_LIMIT_MB)
        ->and(MemoryLimit::decide(128 * MEMORY_LIMIT_MB, -1, $container))->toBe(400 * MEMORY_LIMIT_MB);
});

it('reads a container limit from cgroup v2 and v1, and ignores "no limit"', function () {
    $dir = sys_get_temp_dir().'/mapin-cgroup-'.bin2hex(random_bytes(4));
    mkdir($dir);

    try {
        file_put_contents("$dir/v2", "1468006400\n");
        file_put_contents("$dir/v1", '9223372036854771712');
        file_put_contents("$dir/max", "max\n");

        expect((new MemoryLimit("$dir/v2", "$dir/none"))->containerLimit())->toBe(1468006400)
            ->and((new MemoryLimit("$dir/none", "$dir/v1"))->containerLimit())->toBeNull('cgroup v1 reports "no limit" as a number near PHP_INT_MAX')
            ->and((new MemoryLimit("$dir/max", "$dir/none"))->containerLimit())->toBeNull()
            ->and((new MemoryLimit("$dir/none", "$dir/none"))->containerLimit())->toBeNull();
    } finally {
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
});

it('raiseTo changes the real ini value and reports it, and restores cleanly', function () {
    $original = ini_get('memory_limit');

    try {
        // Not 128M: by the time this runs the Feature tests have already used more than that in the
        // same process, and PHP refuses to set a limit below current usage.
        ini_set('memory_limit', '512M');
        $result = (new MemoryLimit('/nonexistent/v2', '/nonexistent/v1'))->raiseTo('768M');

        expect($result)->toBe(['from' => '512M', 'to' => '768M'])
            ->and(MemoryLimit::bytes((string) ini_get('memory_limit')))->toBe(768 * MEMORY_LIMIT_MB)
            ->and((new MemoryLimit('/nonexistent/v2', '/nonexistent/v1'))->raiseTo('768M'))->toBeNull('already there, nothing to do');
    } finally {
        ini_set('memory_limit', (string) $original);
    }
});

it('raiseTo does nothing when disabled or given something that is not a size', function () {
    $before = ini_get('memory_limit');
    $limit = new MemoryLimit('/nonexistent/v2', '/nonexistent/v1');

    expect($limit->raiseTo(null))->toBeNull()
        ->and($limit->raiseTo(''))->toBeNull()
        ->and($limit->raiseTo('plenty'))->toBeNull()
        ->and(ini_get('memory_limit'))->toBe($before);
});
