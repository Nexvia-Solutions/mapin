<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

/**
 * Whether a JavaScript or TypeScript file is a test, by the conventions the test runners use:
 * `*.test.*` and `*.spec.*`, or a file under a `test`, `tests`, `spec`, `__tests__`, `__mocks__`
 * or `e2e` folder. A test's symbols are in the graph like any other, marked `test`, and callers
 * and impact leave them out unless asked for them (SPEC.md section 4.9).
 */
final class TestFiles
{
    private const FOLDERS = ['test', 'tests', 'spec', '__tests__', '__mocks__', 'e2e'];

    public static function matches(string $relativePath): bool
    {
        if (preg_match('/\.(test|spec)\.[cm]?[jt]sx?$/i', $relativePath) === 1) {
            return true;
        }
        $folders = explode('/', $relativePath);
        array_pop($folders);

        return array_intersect($folders, self::FOLDERS) !== [];
    }
}
