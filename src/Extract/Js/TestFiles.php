<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

/**
 * Whether a JavaScript or TypeScript file is a test, by the one list `mapin.js.test_files`
 * (SPEC.md section 4.7). A test's symbols are in the graph like any other, marked `test`, so callers
 * and impact leave them out unless asked for them (section 4.9), and its HTTP calls are a test's,
 * not requests of the application, so they get no `requests` edge.
 *
 * An entry that ends in `/` and has no wildcard is a folder: a file under a folder of exactly that
 * name, at any depth (`test/` takes `test/a.js` and `app/test/a.js`, not `latest/a.js` or
 * `contest/a.js`); with more than one segment (`resources/js/checks/`) the folders follow each other
 * in that order. Any other entry is an `fnmatch` pattern on the path from the project root, where
 * `*` also crosses folders (`*.test.*`).
 */
final class TestFiles
{
    /** The conventions the test runners use: the default of `mapin.js.test_files`. */
    public const DEFAULT = ['*.test.*', '*.spec.*', '__tests__/', '__mocks__/', 'test/', 'tests/', 'spec/', 'e2e/'];

    /**
     * @param  string[]  $patterns  the list; empty, no file is a test
     */
    public static function matches(string $relativePath, array $patterns = self::DEFAULT): bool
    {
        $folders = explode('/', $relativePath);
        array_pop($folders);
        $under = '/'.implode('/', $folders).'/';
        foreach ($patterns as $pattern) {
            if (self::isFolder($pattern)) {
                if (str_contains($under, '/'.ltrim($pattern, '/'))) {
                    return true;
                }
            } elseif (fnmatch($pattern, $relativePath)) {
                return true;
            }
        }

        return false;
    }

    private static function isFolder(string $pattern): bool
    {
        return str_ends_with($pattern, '/') && trim($pattern, '/') !== '' && strpbrk($pattern, '*?[') === false;
    }
}
