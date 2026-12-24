<?php

declare(strict_types=1);

namespace Mapin\Extract;

/**
 * Everything the resolver needs to know about one class, interface, trait or enum. Built fresh
 * during extraction of a changed file, or hydrated from a stored node's meta JSON for a file that
 * did not change in this build (see SymbolIndex::fromStoredMeta) - either path produces the same
 * shape, so resolution behaves identically regardless of where a class came from.
 */
final class ClassMeta
{
    /** @var array<string, array{type: ?string, source: string}> */
    public array $props = [];

    /** @var array<string, array{name: string, return: ?string, static: bool, params: array<string, ?string>, return_via?: list<string>, by_ref?: list<string>, pivot?: array<string,mixed>}> */
    public array $methods = [];

    /**
     * Lowercase method name => line where it is declared (where its first attribute is, when it has
     * one, the same rule as the class's own line). Kept out of `methods` and of toMeta(): it only
     * becomes the method node's line, and a stored class does not need it.
     *
     * @var array<string, int>
     */
    public array $methodLines = [];

    /**
     * Constant name (case kept: PHP constant names are case-sensitive) => its value as PHP source,
     * for the constants and backed enum cases a project class builds from strings: a literal, an
     * array of them, another constant, a concatenation or an array_merge() of those. Names in the
     * source are fully qualified, `self::` stays as written and means this class. Read by the access
     * detector so `Role::ADMIN` in another file is the ability it holds (SPEC.md section 4.6).
     *
     * @var array<string, string>
     */
    public array $constants = [];

    /** @var array<string, string> lowercase facade method name => return type */
    public array $facadeMethods = [];

    /** @var string[] */
    public array $interfaces = [];

    /** @var string[] */
    public array $traits = [];

    /** Literal value of a declared `protected $table = '...'`, when there is one. */
    public ?string $tableOverride = null;

    /**
     * Literal value of a declared `protected $connection = '...'`, when there is one: the database
     * connection a model queries. Null is Laravel's default connection, and a class that declares
     * nothing may still get one from a parent or a trait.
     */
    public ?string $connection = null;

    /** Whether the class declares `$connection` with a value that is no literal (a constant, an expression). */
    public bool $connectionUnknown = false;

    /**
     * Literal value of a declared `protected $signature = '...'` (an Artisan command), so find() can
     * resolve a command name like "emails:send" to the class that handles it.
     */
    public ?string $signature = null;

    /**
     * A declared `protected $listen = [Event::class => [Listener::class, ...], ...]`, read once at
     * extraction time and turned straight into `listens` edges (PhpExtractor) - not persisted in
     * toMeta(), since it is only ever needed on the same pass that just parsed it fresh.
     *
     * @var array<string, string[]> event FQCN => listener FQCNs
     */
    public array $listenMap = [];

    /**
     * A model's `protected $dispatchesEvents = ['created' => OrderCreated::class, ...]`, turned into
     * `dispatches` edges from the model with the model event (PhpExtractor). Not persisted in toMeta().
     *
     * @var array<string, string[]> event FQCN => the model events that dispatch it
     */
    public array $modelEvents = [];

    public function __construct(
        public readonly string $fqcn,
        public readonly string $kind,
        public readonly ?string $file,
        public readonly int $line,
        public ?string $parent,
        public readonly bool $project,
    ) {}

    /** @return array<string,mixed> */
    public function toMeta(): array
    {
        return [
            'kind' => $this->kind,
            'parent' => $this->parent,
            'interfaces' => $this->interfaces,
            'traits' => $this->traits,
            'project' => $this->project,
            'props' => $this->props,
            'facade_methods' => $this->facadeMethods,
            'table_override' => $this->tableOverride,
            // Only when declared: nearly every class has no signature, and a null on each of
            // thousands of nodes is just dead weight in the graph.
            ...($this->signature !== null ? ['signature' => $this->signature] : []),
            // Only when declared, like the signature: a few models name a connection.
            ...($this->connection !== null ? ['connection' => $this->connection] : []),
            ...($this->connectionUnknown ? ['connection_unknown' => true] : []),
            // Same reasoning: only the few classes that declare string constants carry them.
            ...($this->constants !== [] ? ['constants' => $this->constants] : []),
            // Vendor/external classes only (never project - PhpExtractor::buildClass() already
            // gives every project method its own `method:` node, which hydrateIndex() rebuilds
            // ->methods from; duplicating that here would just be dead weight). This is the ONLY
            // place a vendor class's own methods survive an incremental build that doesn't
            // re-parse it: without it, hydrateIndex() has no `method:` nodes to rebuild a vendor
            // class's methods from (there never were any), so ->methods silently comes back empty
            // and every call chain through that class degrades to unresolved - not because the
            // type was ever unknown, but because it was known once and then deliberately dropped
            // with no way to get it back short of a --full. Found 2026-09-08: a real chain
            // (redirect()->back()->withInput()) resolved perfectly on a fresh --full and broke on
            // the very next incremental build that didn't touch Illuminate\Routing\Redirector.
            'methods' => $this->project ? [] : $this->methods,
        ];
    }

    /** @param array<string,mixed> $meta */
    public static function fromMeta(string $fqcn, array $meta, ?string $file, int $line): self
    {
        $class = new self($fqcn, $meta['kind'], $file, $line, $meta['parent'], (bool) $meta['project']);
        $class->interfaces = $meta['interfaces'] ?? [];
        $class->traits = $meta['traits'] ?? [];
        $class->props = $meta['props'] ?? [];
        $class->facadeMethods = $meta['facade_methods'] ?? [];
        $class->tableOverride = $meta['table_override'] ?? null;
        $class->signature = $meta['signature'] ?? null;
        $class->connection = $meta['connection'] ?? null;
        $class->connectionUnknown = (bool) ($meta['connection_unknown'] ?? false);
        $class->constants = $meta['constants'] ?? [];
        $class->methods = $meta['methods'] ?? [];

        return $class;
    }

    /**
     * Keyed by lowercase name for case-insensitive lookup (PHP method names are
     * case-insensitive), but the original declared casing is kept in the value so node keys and
     * display names stay correct.
     *
     * `return_via` is the chain of calls on the object an untyped method returns, `by_ref` the
     * parameters it takes by reference, `pivot` the table that joins the two models of the
     * many-to-many it returns; each is there only when the method has one.
     *
     * @param  array{name?: string, return: ?string, static: bool, params?: array<string,?string>, return_via?: list<string>, by_ref?: list<string>, pivot?: array<string,mixed>}  $meta
     */
    public function addMethod(string $name, array $meta, ?int $line = null): void
    {
        if ($line !== null) {
            $this->methodLines[strtolower($name)] = $line;
        }
        $this->methods[strtolower($name)] = [
            'name' => $meta['name'] ?? $name,
            'return' => $meta['return'],
            'static' => (bool) $meta['static'],
            'params' => $meta['params'] ?? [],
            ...(isset($meta['return_via']) ? ['return_via' => $meta['return_via']] : []),
            ...(isset($meta['by_ref']) ? ['by_ref' => $meta['by_ref']] : []),
            ...(isset($meta['pivot']) ? ['pivot' => $meta['pivot']] : []),
        ];
    }
}
