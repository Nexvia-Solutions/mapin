<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

/**
 * Follows a relative `import` to the project file it names, only to answer one question: is the
 * imported name an HTTP client made with `axios.create()`, and with what `baseURL`? Several files
 * of one build import the same module, so each answer is kept for the rest of the build.
 *
 * Only relative specifiers (`./x`, `../x`) inside the project are followed: a package from
 * `node_modules` or an alias set up in the bundler config is not read.
 */
final class JsModules
{
    private const MAX_DEPTH = 3;

    private const MAX_BYTES = 2_000_000;

    private const EXTENSIONS = ['', '.js', '.jsx', '.ts', '.tsx', '/index.js', '/index.jsx', '/index.ts', '/index.tsx'];

    /** @var array<string, false|array{base: ?string}> "<absolute path>#<export name>" => the axios client it is, or false */
    private array $clientExports = [];

    private readonly string $root;

    /** @param  string  $root  the project's base path: nothing outside it is read */
    public function __construct(string $root)
    {
        $real = realpath($root);
        $this->root = rtrim($real !== false ? $real : $root, '/').'/';
    }

    /** The absolute path of the project file `$specifier` names from `$fromFile`, or null. */
    public function resolve(string $fromFile, string $specifier): ?string
    {
        if (! str_starts_with($specifier, './') && ! str_starts_with($specifier, '../')) {
            return null;
        }
        $base = dirname($fromFile).'/'.$specifier;
        foreach (self::EXTENSIONS as $extension) {
            $candidate = realpath($base.$extension);
            if ($candidate !== false && is_file($candidate) && str_starts_with($candidate, $this->root)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Whether the module at `$path` exports `$name` (`default` for its default export) as a client made with `axios.create()`. */
    public function exportsClient(string $path, string $name): bool
    {
        return $this->exportedClient($path, $name) !== null;
    }

    /**
     * The client made with `axios.create()` the module at `$path` exports as `$name`, with the
     * `baseURL` it was given (null when it has none this reader can spell out), or null when the
     * export is not one.
     *
     * @return ?array{base: ?string}
     */
    public function exportedClient(string $path, string $name, int $depth = 0): ?array
    {
        $cacheKey = $path.'#'.$name;
        if (isset($this->clientExports[$cacheKey])) {
            return $this->clientExports[$cacheKey] === false ? null : $this->clientExports[$cacheKey];
        }
        // Set before looking, so a cycle of re-exports reads as "not a client" instead of looping.
        $this->clientExports[$cacheKey] = false;
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $size = @filesize($path);
        $content = $size !== false && $size <= self::MAX_BYTES ? @file_get_contents($path) : false;
        if ($content === false) {
            return null;
        }
        $found = $this->findClientExport($path, $content, $name, $depth);
        $this->clientExports[$cacheKey] = $found ?? false;

        return $found;
    }

    /** @return ?array{base: ?string} */
    private function findClientExport(string $path, string $content, string $name, int $depth): ?array
    {
        $created = self::createdClients($content);
        $local = static fn (string $client): ?array => isset($created[$client]) ? ['base' => (new JsScope($content))->clientBase($client)] : null;
        if ($name === 'default') {
            if (preg_match('/\bexport\s+default\s+axios\s*\.\s*create\s*\(/', $content, $m, PREG_OFFSET_CAPTURE) === 1) {
                $open = $m[0][1] + strlen($m[0][0]) - 1;

                return ['base' => (new JsScope($content))->baseOf(self::createOptions($content, $open))];
            }

            return preg_match('/\bexport\s+default\s+([A-Za-z_$][\w$]*)\s*;?\s*$/m', $content, $m) === 1 ? $local($m[1]) : null;
        }
        $quoted = preg_quote($name, '/');
        if (preg_match('/\bexport\s+(?:const|let|var)\s+'.$quoted.'\s*=\s*axios\s*\.\s*create\s*\(/', $content) === 1) {
            return $local($name);
        }
        if (preg_match_all('/\bexport\s*\{([^}]*)\}(?:\s*from\s*([\'"])([^\'"]+)\2)?/', $content, $lists, PREG_SET_ORDER) > 0) {
            foreach ($lists as $list) {
                foreach (explode(',', $list[1]) as $spec) {
                    if (preg_match('/^\s*([A-Za-z_$][\w$]*)(?:\s+as\s+([A-Za-z_$][\w$]*))?\s*$/', $spec, $m) !== 1 || ($m[2] ?? $m[1]) !== $name) {
                        continue;
                    }
                    if (! isset($list[3])) {
                        return $local($m[1]);
                    }
                    $target = $this->resolve($path, $list[3]);

                    return $target !== null ? $this->exportedClient($target, $m[1], $depth + 1) : null;
                }
            }
        }

        return null;
    }

    /**
     * Names this source declares with `axios.create(...)`, each with the offset of the call's `(`.
     *
     * @return array<string, int>
     */
    public static function createdClients(string $content): array
    {
        $names = [];
        if (preg_match_all('/(?<![\w$.])(?:const|let|var)\s+([A-Za-z_$][\w$]*)\s*=\s*axios\s*\.\s*create\s*\(/', $content, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[1] as $i => [$name]) {
                $names[$name] ??= $m[0][$i][1] + strlen($m[0][$i][0]) - 1;
            }
        }

        return $names;
    }

    /** The source of the options `axios.create(` is given at `$open` (the offset of its `(`), or null. */
    public static function createOptions(string $content, int $open): ?string
    {
        $args = JsReader::arguments($content, $open);

        return $args !== null && $args !== [] && $args[0][0] !== '' ? $args[0][0] : null;
    }
}
