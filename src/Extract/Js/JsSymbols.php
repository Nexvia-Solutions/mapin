<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;
use Mapin\Graph\Resolution;
use Mapin\Store\SqliteStore;

/**
 * The symbols of the JavaScript and TypeScript modules of a build, and how they reach each other
 * (SPEC.md section 4.9). Pass 1 turns what `JsSymbolReader` read from one file into its nodes,
 * and keeps on the file node what another module needs to resolve against it: its exports, its
 * re-exports and its classes. Pass 2 resolves one file's imports and calls against those tables,
 * read back from the graph, so a module that did not change in this build answers the same way
 * one that did.
 *
 * Only what the code says is followed: a relative specifier to a file of the graph, an export the
 * module declares, a method its class (or a class it extends) declares. A package, a value with
 * no symbol behind it or a module that builds its exports at runtime is unknown and says
 * nothing. What should be there and is not (a file that is not in the graph, an export or method
 * the module does not declare, a specifier only known at runtime) becomes an unresolved row.
 *
 * Every edge or row that consulted another module depends on it (`jsmodule:<path>` in
 * symbol_deps), so an incremental build re-resolves a file whenever a module it reads changes,
 * appears or goes away.
 */
final class JsSymbols
{
    private const MAX_DEPTH = 8;

    /** Extensions a specifier is tried with, in Node's and the bundlers' order. */
    private const EXTENSIONS = ['', '.js', '.jsx', '.ts', '.tsx', '.mjs', '.cjs', '.mts', '.cts', '/index.js', '/index.jsx', '/index.ts', '/index.tsx', '/index.mjs', '/index.cjs'];

    /** TypeScript's ESM convention: `./db.js` written for the file that compiles to it, `db.ts`. */
    private const TS_FOR_JS = ['.js' => ['.ts', '.tsx'], '.jsx' => ['.tsx'], '.mjs' => ['.mts'], '.cjs' => ['.cts']];

    /** What an import of one of these names is: an asset for the bundler, never a module of the graph. */
    private const ASSET_EXTENSIONS = [
        'json', 'css', 'scss', 'sass', 'less', 'styl', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp',
        'woff', 'woff2', 'ttf', 'otf', 'eot', 'html', 'htm', 'md', 'txt', 'csv', 'wasm', 'node', 'vue', 'svelte',
        'mp3', 'mp4', 'webm', 'wav', 'ogg', 'pdf', 'yaml', 'yml', 'graphql', 'gql',
    ];

    /** @var array<string, true>|null every JavaScript file of the graph, by relative path */
    private ?array $paths = null;

    /** @var array<string, ?array<string,mixed>> relative path => what its file node keeps for other modules */
    private array $tables = [];

    public function __construct(private readonly SqliteStore $store) {}

    /**
     * Pass 1: the symbol nodes of one module and what its file node keeps about it.
     *
     * @param  array<string,mixed>  $read  JsSymbolReader::read()
     * @return array{nodes: Node[], meta: array<string,mixed>}
     */
    public static function nodes(string $path, array $read, bool $isTest): array
    {
        $nodes = [];
        $classes = [];
        foreach ($read['symbols'] as $symbol) {
            $meta = ['lang' => 'js', ...$symbol['meta']];
            if ($isTest) {
                $meta['test'] = true;
            }
            [$type, $key] = match ($symbol['kind']) {
                'class' => [NodeType::ClassLike, JsSymbolReader::classKey($path, $symbol['name'])],
                'method' => [NodeType::Method, JsSymbolReader::methodKey($path, (string) $symbol['class'], $symbol['name'])],
                default => [NodeType::Function_, JsSymbolReader::functionKey($path, $symbol['name'])],
            };
            $nodes[] = new Node($type, $symbol['name'], $key, $path, $symbol['line'], $meta);
            if ($symbol['kind'] === 'class') {
                $classes[$symbol['name']] ??= ['methods' => [], 'parent' => null];
            }
            if ($symbol['kind'] === 'method') {
                $classes[(string) $symbol['class']]['methods'][$symbol['name']] = true;
                $classes[(string) $symbol['class']]['parent'] ??= null;
            }
        }
        foreach ($read['extends'] as $extends) {
            $name = substr($extends['class'], strrpos($extends['class'], '#') + 1);
            if (isset($classes[$name])) {
                $classes[$name]['parent'] = $extends['parent'];
            }
        }
        foreach ($read['fields'] ?? [] as $class => $names) {
            if (isset($classes[$class])) {
                $classes[$class]['fields'] = array_fill_keys($names, true);
            }
        }

        $packages = [];
        foreach ($read['imports'] as $import) {
            if (! self::isRelative($import['spec'])) {
                $packages[self::packageName($import['spec'])] = true;
            }
        }

        return ['nodes' => $nodes, 'meta' => array_filter([
            'format' => $read['format'],
            'exports' => $read['exports'],
            'reexports' => $read['reexports'],
            'module_value' => $read['module_value'],
            'classes' => $classes,
            'packages' => array_keys($packages),
            'express' => $read['express'] ?? null,
        ], static fn ($v): bool => $v !== [] && $v !== null)];
    }

    /**
     * Pass 2: one module's declares, imports, exports, extends and calls edges, and what of them
     * should resolve and does not.
     *
     * @param  array<string,mixed>  $read  JsSymbolReader::read()
     * @return array{edges: Edge[], unresolved: UnresolvedRow[]}
     */
    public function edges(string $path, array $read): array
    {
        $fileKey = Key::file($path);
        $edges = [];
        $unresolved = [];

        foreach ($read['symbols'] as $symbol) {
            if ($symbol['kind'] === 'method') {
                $edges[] = new Edge(EdgeType::Declares, JsSymbolReader::classKey($path, (string) $symbol['class']), JsSymbolReader::methodKey($path, (string) $symbol['class'], $symbol['name']), $path, $symbol['line']);
            } else {
                $key = $symbol['kind'] === 'class' ? JsSymbolReader::classKey($path, $symbol['name']) : JsSymbolReader::functionKey($path, $symbol['name']);
                $edges[] = new Edge(EdgeType::Declares, $fileKey, $key, $path, $symbol['line']);
            }
        }

        $imported = [];
        foreach ($read['imports'] as $import) {
            $spec = $import['spec'];
            if (! self::isRelative($spec) || self::isAsset($spec)) {
                continue;
            }
            $target = $this->resolveSpecifier($path, $spec);
            if ($target === null) {
                $unresolved[] = new UnresolvedRow($path, $import['line'], 'import', $spec, null, null, [], $this->candidateDeps($path, $spec));

                continue;
            }
            if (isset($imported[$target])) {
                continue;
            }
            $imported[$target] = true;
            $edges[] = new Edge(EdgeType::Imports, $fileKey, Key::file($target), $path, $import['line'], Resolution::StaticCall, 1.0, ['spec' => $spec, 'kind' => $import['kind']], ['jsmodule:'.$target]);
        }
        foreach ($read['dynamic_imports'] as $dynamic) {
            $unresolved[] = new UnresolvedRow($path, $dynamic['line'], 'import', $dynamic['source'], null, null);
        }

        // A name imported from a module of the graph that does not export it, called or not.
        $reported = [];
        foreach ($read['bindings'] ?? [] as $binding) {
            $found = $this->resolveValue($path, ['binding' => $binding], 0, []);
            if ($found['kind'] === 'missing' && $found['member'] !== null) {
                $reported[$found['receiver'].'|'.$found['member']] = true;
                $unresolved[] = new UnresolvedRow($path, $binding['line'], 'import', $binding['spec'], $found['receiver'], $found['member'], [], $found['deps']);
            }
        }

        foreach ($read['exports'] as $name => $export) {
            $found = $this->resolveValue($path, $export, 0, []);
            if ($found['kind'] === 'symbol' && $found['key'] !== null) {
                $edges[] = new Edge(EdgeType::Exports, $fileKey, $found['key'], $path, null, Resolution::StaticCall, 1.0, ['as' => (string) $name], $found['deps']);
            }
        }

        foreach ($read['extends'] as $extends) {
            $found = $this->resolveValue($path, $extends['parent'], 0, []);
            if ($found['kind'] === 'symbol' && str_starts_with((string) $found['key'], 'class:')) {
                $edges[] = new Edge(EdgeType::Extends, $extends['class'], (string) $found['key'], $path, $extends['line'], Resolution::StaticCall, 1.0, [], $found['deps']);
            } elseif ($found['kind'] === 'missing') {
                $unresolved[] = new UnresolvedRow($path, $extends['line'], 'extends', $found['expression'], $found['receiver'], null, [], $found['deps']);
            }
        }

        foreach ($read['calls'] as $call) {
            $found = $this->resolveCall($path, $call['target']);
            $from = $call['from'] ?? $fileKey;
            if ($found['kind'] === 'symbol' && $found['key'] !== null) {
                $type = $call['new'] && str_starts_with($found['key'], 'class:') ? EdgeType::Instantiates : EdgeType::Calls;
                $resolution = $type === EdgeType::Instantiates && $found['resolution'] === Resolution::StaticCall ? Resolution::NewInstance : $found['resolution'];
                $edges[] = new Edge($type, $from, $found['key'], $path, $call['line'], $resolution, $resolution->baseConfidence(), [], $found['deps']);
            } elseif ($found['kind'] === 'missing' && ! isset($reported[$found['receiver'].'|'.$found['member']])) {
                $unresolved[] = new UnresolvedRow($path, $call['line'], $call['new'] ? 'new' : 'call', (string) ($call['expr'] ?? $found['expression']), $found['receiver'], $found['member'], [], $found['deps']);
            }
        }

        return ['edges' => $edges, 'unresolved' => $unresolved];
    }

    /**
     * @param  array<string,mixed>  $target  a call target from JsSymbolReader
     * @return array{kind: string, key: ?string, resolution: Resolution, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    private function resolveCall(string $path, array $target): array
    {
        $member = isset($target['member']) ? (string) $target['member'] : null;
        if (isset($target['this'])) {
            return $this->method(JsSymbolReader::classKey($path, (string) $target['this']), (string) $member, Resolution::ThisRef, 0, []);
        }
        if (isset($target['super']) || isset($target['instance'])) {
            $resolution = isset($target['super']) ? Resolution::ParentRef : Resolution::LocalAssign;
            $class = isset($target['super'])
                ? ($this->table($path)['classes'][(string) $target['class']]['parent'] ?? null)
                : $target['instance'];
            $found = is_array($class) ? $this->resolveValue($path, $class, 0, []) : self::unknown();
            if ($found['kind'] === 'symbol' && str_starts_with((string) $found['key'], 'class:')) {
                return $this->method((string) $found['key'], (string) $member, $resolution, 0, $found['deps']);
            }

            return ['resolution' => $resolution, ...($found['kind'] === 'missing' ? $found : self::unknown($found['deps']))];
        }

        $constant = ! isset($target['binding']) || ($target['binding']['const'] ?? true);
        $resolution = $constant ? Resolution::StaticCall : Resolution::LocalAssign;
        $found = $this->resolveValue($path, $target, 0, []);
        if ($member !== null) {
            $found = $this->member($found, $member, $resolution);
        } elseif ($found['kind'] === 'module') {
            // Calling what a module is: its `module.exports` when that is a function or class.
            $value = $this->table((string) $found['key'])['module_value'] ?? null;
            $found = is_array($value) ? $this->resolveValue((string) $found['key'], $value, 1, $found['deps']) : self::unknown($found['deps']);
        }

        return [...$found, 'resolution' => $found['resolution'] ?? $resolution];
    }

    /**
     * What a name, an import or `x.member` read by JsSymbolReader stands for, seen from the module
     * that holds it. The Express routes (SPEC.md section 4.10) put handlers and middleware together
     * across modules with it, after pass 1, when every module's table is in the graph.
     *
     * @param  array<string,mixed>  $target  a reference or call target from JsSymbolReader
     * @return array{kind: string, key: ?string, resolution: Resolution, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    public function resolveReference(string $path, array $target): array
    {
        return $this->resolveCall($path, $target);
    }

    /**
     * An export of a module of the graph, through its re-exports: for a route a project declares
     * with its handler written `path#export`.
     *
     * @return array{kind: string, key: ?string, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    public function exported(string $path, string $name): array
    {
        return $this->export($path, $name, 0, []);
    }

    /**
     * `x.member` once x is known: an export of a module, a static method of a class, or the
     * function itself for `.call()` and `.apply()`.
     *
     * @param  array{kind: string, key: ?string, deps: string[], expression: string, receiver: ?string, member: ?string}  $found
     * @return array{kind: string, key: ?string, resolution?: Resolution, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    private function member(array $found, string $member, Resolution $resolution): array
    {
        if ($found['kind'] === 'module') {
            return $this->export((string) $found['key'], $member, 1, $found['deps']);
        }
        if ($found['kind'] !== 'symbol' || $found['key'] === null) {
            return $found;
        }
        if (str_starts_with($found['key'], 'class:')) {
            return $this->method($found['key'], $member, $resolution, 0, $found['deps']);
        }
        if (in_array($member, ['call', 'apply'], true)) {
            return $found;
        }

        return self::unknown($found['deps']);
    }

    /**
     * A method a class declares, or one it inherits from a class of the graph.
     *
     * @param  string[]  $deps
     * @return array{kind: string, key: ?string, resolution: Resolution, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    private function method(string $classKey, string $member, Resolution $resolution, int $depth, array $deps): array
    {
        [$path, $class] = self::splitClassKey($classKey);
        $deps[] = 'jsmodule:'.$path;
        $info = $this->table($path)['classes'][$class] ?? null;
        if (! is_array($info) || $depth > self::MAX_DEPTH) {
            return ['resolution' => $resolution, ...self::unknown($deps)];
        }
        if (isset($info['methods'][$member])) {
            return ['resolution' => $resolution, 'kind' => 'symbol', 'key' => JsSymbolReader::methodKey($path, $class, $member), 'deps' => $deps, 'expression' => '', 'receiver' => null, 'member' => null];
        }
        if (isset($info['fields'][$member])) {
            // A field: what it holds is only known at runtime (a function handed to the constructor).
            return ['resolution' => $resolution, ...self::unknown($deps)];
        }
        $parent = $info['parent'] ?? null;
        if (! is_array($parent)) {
            return ['resolution' => $resolution, 'kind' => 'missing', 'key' => null, 'deps' => $deps, 'expression' => $class.'.'.$member, 'receiver' => $classKey, 'member' => $member];
        }
        $found = $this->resolveValue($path, $parent, $depth + 1, $deps);
        if ($found['kind'] !== 'symbol' || ! str_starts_with((string) $found['key'], 'class:')) {
            // It extends a class from a package, or one only known at runtime: the method may be there.
            return ['resolution' => $resolution, ...self::unknown($found['deps'])];
        }

        return $this->method((string) $found['key'], $member, $resolution, $depth + 1, $found['deps']);
    }

    /**
     * What a reference from JsSymbolReader stands for: a symbol, a whole module, a value with no
     * symbol behind it, something outside the graph, or something that should be there and is not.
     *
     * @param  array<string,mixed>  $value
     * @param  string[]  $deps
     * @return array{kind: string, key: ?string, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    private function resolveValue(string $path, array $value, int $depth, array $deps): array
    {
        if (isset($value['symbol'])) {
            return ['kind' => 'symbol', 'key' => (string) $value['symbol'], 'deps' => $deps, 'expression' => '', 'receiver' => null, 'member' => null];
        }
        if (! isset($value['binding']) || ! is_array($value['binding'])) {
            return self::unknown($deps);
        }
        $binding = $value['binding'];
        $spec = (string) $binding['spec'];
        if (! self::isRelative($spec) || self::isAsset($spec)) {
            return self::unknown($deps);
        }
        $target = $this->resolveSpecifier($path, $spec);
        if ($target === null) {
            return ['kind' => 'missing', 'key' => null, 'deps' => [...$deps, ...$this->candidateDeps($path, $spec)], 'expression' => $spec, 'receiver' => null, 'member' => null];
        }
        $imported = (string) ($binding['imported'] ?? '*');
        if ($imported === '*') {
            return ['kind' => 'module', 'key' => $target, 'deps' => [...$deps, 'jsmodule:'.$target], 'expression' => $spec, 'receiver' => null, 'member' => null];
        }

        return $this->export($target, $imported, $depth + 1, $deps);
    }

    /**
     * An export of a module, through its re-exports.
     *
     * @param  string[]  $deps
     * @param  array<string, true>  $seen
     * @return array{kind: string, key: ?string, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    private function export(string $path, string $name, int $depth, array $deps, array $seen = []): array
    {
        $deps[] = 'jsmodule:'.$path;
        $table = $this->table($path);
        if ($table === null || $depth > self::MAX_DEPTH || isset($seen[$path])) {
            return self::unknown($deps);
        }
        $seen[$path] = true;
        $export = $table['exports'][$name] ?? null;
        if (is_array($export)) {
            return isset($export['symbol']) || isset($export['binding'])
                ? $this->resolveValue($path, $export, $depth, $deps)
                : self::unknown($deps);
        }
        $format = (string) ($table['format'] ?? 'script');
        if ($name === 'default' && $format !== 'esm') {
            return ['kind' => 'module', 'key' => $path, 'deps' => $deps, 'expression' => '', 'receiver' => null, 'member' => null];
        }
        foreach ($table['reexports'] ?? [] as $reexport) {
            $target = $this->resolveSpecifier($path, (string) $reexport['spec']);
            if ($target === null) {
                continue;
            }
            $names = $reexport['names'];
            if ($names === '*') {
                if ($name === 'default') {
                    continue;
                }
                $found = $this->export($target, $name, $depth + 1, $deps, $seen);
                if ($found['kind'] !== 'missing') {
                    return $found;
                }
                $deps = $found['deps'];

                continue;
            }
            if (is_array($names) && isset($names[$name])) {
                $source = (string) $names[$name];

                return $source === '*'
                    ? ['kind' => 'module', 'key' => $target, 'deps' => [...$deps, 'jsmodule:'.$target], 'expression' => '', 'receiver' => null, 'member' => null]
                    : $this->export($target, $source, $depth + 1, $deps, $seen);
            }
        }
        if (self::isOpen($table)) {
            return self::unknown($deps);
        }

        return ['kind' => 'missing', 'key' => null, 'deps' => $deps, 'expression' => $name, 'receiver' => Key::file($path), 'member' => $name];
    }

    /**
     * A module whose exports this reader cannot list in full: a plain script (it may set globals),
     * one that assigns `module.exports` a value built at runtime, or an object with spreads.
     *
     * @param  array<string,mixed>  $table
     */
    private static function isOpen(array $table): bool
    {
        $format = (string) ($table['format'] ?? 'script');
        if ($format === 'script') {
            return true;
        }
        $value = $table['module_value'] ?? null;
        if ($format === 'cjs' && is_array($value)) {
            return ! isset($value['object']) || ! empty($value['open']);
        }

        return false;
    }

    /** @return ?array<string,mixed> */
    private function table(string $path): ?array
    {
        if (array_key_exists($path, $this->tables)) {
            return $this->tables[$path];
        }
        $node = $this->store->findNodeByKey(Key::file($path));
        $meta = $node !== null ? json_decode((string) ($node['meta'] ?? '{}'), true) : null;

        return $this->tables[$path] = is_array($meta) && is_array($meta['js'] ?? null) ? $meta['js'] : null;
    }

    /** The JavaScript file of the graph a relative specifier names from `$from`, or null. */
    public function resolveSpecifier(string $from, string $spec): ?string
    {
        foreach ($this->candidates($from, $spec) as $candidate) {
            if (isset($this->paths()[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /** @return string[] */
    private function candidateDeps(string $from, string $spec): array
    {
        return array_map(static fn (string $c): string => 'jsmodule:'.$c, $this->candidates($from, $spec));
    }

    /** @return string[] the relative paths a specifier may name, most likely first */
    private function candidates(string $from, string $spec): array
    {
        $spec = (string) preg_replace('/[?#].*$/', '', $spec);
        $dir = dirname($from);
        $base = self::normalize(($dir === '.' ? '' : $dir.'/').$spec);
        if ($base === null) {
            return [];
        }
        $candidates = [];
        foreach (self::EXTENSIONS as $extension) {
            $candidates[] = ltrim($base.$extension, '/');
        }
        foreach (self::TS_FOR_JS as $js => $tsList) {
            if (str_ends_with($base, $js)) {
                foreach ($tsList as $ts) {
                    $candidates[] = ltrim(substr($base, 0, -strlen($js)).$ts, '/');
                }
            }
        }

        return array_values(array_unique(array_filter($candidates, static fn (string $c): bool => $c !== '')));
    }

    /** @return array<string, true> */
    private function paths(): array
    {
        if ($this->paths !== null) {
            return $this->paths;
        }
        $rows = $this->store->pdo()->query("SELECT path FROM files WHERE lang = 'js'");

        return $this->paths = array_fill_keys($rows !== false ? array_map('strval', $rows->fetchAll(\PDO::FETCH_COLUMN)) : [], true);
    }

    /** `a/b/../c` as `a/c`; null when it climbs out of the project. */
    private static function normalize(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    public static function isRelative(string $spec): bool
    {
        return str_starts_with($spec, './') || str_starts_with($spec, '../') || $spec === '.' || $spec === '..';
    }

    private static function isAsset(string $spec): bool
    {
        $spec = (string) preg_replace('/[?#].*$/', '', $spec);
        $extension = strtolower(pathinfo($spec, PATHINFO_EXTENSION));

        return in_array($extension, self::ASSET_EXTENSIONS, true);
    }

    /** `@scope/pkg/sub` as `@scope/pkg`, `pkg/sub` as `pkg`, `node:fs` as it is. */
    private static function packageName(string $spec): string
    {
        $parts = explode('/', $spec);

        return str_starts_with($spec, '@') && count($parts) > 1 ? $parts[0].'/'.$parts[1] : $parts[0];
    }

    /** @return array{0: string, 1: string} */
    private static function splitClassKey(string $classKey): array
    {
        $rest = substr($classKey, strlen('class:'));
        $hash = strrpos($rest, '#');

        return [substr($rest, 0, (int) $hash), substr($rest, (int) $hash + 1)];
    }

    /**
     * @param  string[]  $deps
     * @return array{kind: string, key: ?string, deps: string[], expression: string, receiver: ?string, member: ?string}
     */
    private static function unknown(array $deps = []): array
    {
        return ['kind' => 'unknown', 'key' => null, 'deps' => $deps, 'expression' => '', 'receiver' => null, 'member' => null];
    }
}
