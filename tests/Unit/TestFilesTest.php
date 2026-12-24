<?php

declare(strict_types=1);

use Mapin\Extract\Js\TestFiles;

it('takes a folder entry only as a whole folder name, at any depth, never inside a longer name', function () {
    expect(TestFiles::matches('test/a.js'))->toBeTrue()
        ->and(TestFiles::matches('app/test/a.js'))->toBeTrue()
        ->and(TestFiles::matches('tests/unit/cart.ts'))->toBeTrue()
        ->and(TestFiles::matches('resources/js/__mocks__/api.js'))->toBeTrue()
        ->and(TestFiles::matches('e2e/checkout.js'))->toBeTrue()
        // A folder whose name only contains the word is the application's.
        ->and(TestFiles::matches('latest/a.js'))->toBeFalse()
        ->and(TestFiles::matches('contest/a.js'))->toBeFalse()
        ->and(TestFiles::matches('src/latest/feed.js'))->toBeFalse()
        ->and(TestFiles::matches('tested/a.js'))->toBeFalse()
        ->and(TestFiles::matches('src/specs/a.js'))->toBeFalse()
        // The file's own name is not a folder.
        ->and(TestFiles::matches('src/test'))->toBeFalse();
});

it('reads the runners\' file names and any fnmatch pattern on the whole path', function () {
    expect(TestFiles::matches('src/cart.test.js'))->toBeTrue()
        ->and(TestFiles::matches('src/cart.spec.ts'))->toBeTrue()
        ->and(TestFiles::matches('src/contest.js'))->toBeFalse()
        ->and(TestFiles::matches('src/latest.js'))->toBeFalse()
        ->and(TestFiles::matches('src/x__tests__/a.js', ['*__tests__/*']))->toBeTrue()
        ->and(TestFiles::matches('resources/js/fixtures/a.js', ['resources/js/fixtures/*']))->toBeTrue();
});

it('follows a folder entry of several segments in order, and an empty list makes no file a test', function () {
    expect(TestFiles::matches('resources/js/checks/a.js', ['js/checks/']))->toBeTrue()
        ->and(TestFiles::matches('js/other/checks/a.js', ['js/checks/']))->toBeFalse()
        ->and(TestFiles::matches('test/a.test.js', []))->toBeFalse()
        // A slash-ended entry with a wildcard is a pattern, not a folder name.
        ->and(TestFiles::matches('checks/a.js', ['check*/']))->toBeFalse();
});
