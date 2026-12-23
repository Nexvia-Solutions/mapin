<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Peast;
use Peast\Syntax\Node as N;

/**
 * Reads the script modules a screen needs, each once per build, and follows an import to the
 * project file it names. Only relative specifiers inside the project are followed (`./x`,
 * `../x`, with the usual extensions and `index` files): a package from `node_modules` or a bundler
 * alias is not read, and the component it names stays a tag.
 *
 * A module that does not parse is a limit of the screen that needed it, never a failure of the
 * build. The trees are kept while the budget allows (`$budgetBytes` of source, the largest
 * component of a real point of sale needs about 55 MB of tree for 0.8 MB of text): past it the
 * oldest is dropped and read again if it is needed again.
 */
final class ScriptModules
{
    private const EXTENSIONS = ['', '.jsx', '.js', '.tsx', '.ts', '.mjs', '/index.jsx', '/index.js', '/index.tsx', '/index.ts'];

    private readonly string $root;

    /** @var array<string, ScriptModule> relative path => module, oldest first */
    private array $modules = [];

    /** @var array<string, int> relative path => source bytes */
    private array $sizes = [];

    /** @var array<string, string> relative path => why it could not be read */
    private array $errors = [];

    public function __construct(string $root, private readonly int $budgetBytes = 3_000_000)
    {
        $real = realpath($root);
        $this->root = rtrim($real !== false ? $real : $root, '/').'/';
    }

    public function root(): string
    {
        return $this->root;
    }

    /** The module at a path relative to the project, or null (with the reason in error()). */
    public function get(string $path): ?ScriptModule
    {
        if (isset($this->modules[$path])) {
            $module = $this->modules[$path];
            unset($this->modules[$path]);

            return $this->modules[$path] = $module;
        }
        if (isset($this->errors[$path])) {
            return null;
        }
        $source = @file_get_contents($this->root.$path);
        if ($source === false) {
            $this->errors[$path] = 'the file could not be read';

            return null;
        }
        if (strlen($source) > 3_000_000) {
            $this->errors[$path] = 'the file is too large to read';

            return null;
        }
        try {
            $program = Peast::latest($source, ['sourceType' => 'module', 'jsx' => true])->parse();
        } catch (\Throwable $e) {
            $position = method_exists($e, 'getPosition') ? $e->getPosition() : null;
            $line = is_object($position) && method_exists($position, 'getLine') ? ' (line '.$position->getLine().')' : '';
            $this->errors[$path] = 'it does not parse: '.$e->getMessage().$line;

            return null;
        }
        $this->modules[$path] = new ScriptModule($path, $program, $source);
        $this->sizes[$path] = strlen($source);
        while (array_sum($this->sizes) > $this->budgetBytes && count($this->modules) > 1) {
            $oldest = (string) array_key_first($this->modules);
            unset($this->modules[$oldest], $this->sizes[$oldest]);
        }

        return $this->modules[$path];
    }

    /** Whether a project path is a file (an entry a view names). */
    public function exists(string $path): bool
    {
        return $path !== '' && ! str_contains($path, '..') && is_file($this->root.$path);
    }

    public function error(string $path): ?string
    {
        return $this->errors[$path] ?? null;
    }

    /** The project path a relative import names from `$fromPath`, or null. */
    public function resolve(string $fromPath, string $specifier): ?string
    {
        if (! str_starts_with($specifier, './') && ! str_starts_with($specifier, '../')) {
            return null;
        }
        $base = dirname($this->root.$fromPath).'/'.$specifier;
        foreach (self::EXTENSIONS as $extension) {
            $candidate = realpath($base.$extension);
            if ($candidate !== false && is_file($candidate) && str_starts_with($candidate, $this->root)) {
                return substr($candidate, strlen($this->root));
            }
        }

        return null;
    }

    /**
     * What a module exports as `$name`, following `export { x } from`-free modules only: the module
     * that declares it and the node. A re-export through another file is not followed.
     *
     * @return ?array{module: ScriptModule, node: N\Node}
     */
    public function export(string $path, string $name): ?array
    {
        $module = $this->get($path);
        $node = $module?->exported($name);

        return $module !== null && $node !== null ? ['module' => $module, 'node' => $node] : null;
    }
}
