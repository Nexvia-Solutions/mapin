<?php

declare(strict_types=1);

namespace Mapin\Extract\Php;

use Mapin\Extract\ClassMeta;
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Contracts\Extractor;
use Mapin\Extract\Contracts\Fragment;
use Mapin\Extract\Contracts\SourceFile;
use Mapin\Extract\Php\Visitors\DeclarationVisitor;
use Mapin\Extract\Php\Visitors\MethodFactsVisitor;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node as GraphNode;
use Mapin\Graph\NodeType;
use PhpParser\Error;
use PhpParser\Node as AstNode;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * First pass of PHP extraction: what a file declares. Structural edges (declares, extends,
 * implements, uses_trait) are known from the AST alone and are emitted here; edges that need the
 * complete SymbolIndex (calls, instantiates, resolves) are produced by a later pass over the same
 * AST, parsed again on demand by statementsFor() - an AST is about 48 times the size of its source,
 * so keeping every file's until the end of a build is what ran a full build out of memory (SPEC.md 1.29).
 */
final class PhpExtractor implements Extractor
{
    private readonly Parser $parser;

    /** @var array<string, ClassMeta[]> relativePath => classes it declares, held only for this build run */
    private array $classMetas = [];

    /** @var array<string, array<string, ?string>> relativePath => function name => return type */
    private array $functionMetas = [];

    /** @var array<string, true> files whose declarations could not be read: left out like an unparseable one */
    private array $unreadable = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    public function supports(SourceFile $file): bool
    {
        return $file->lang === 'php';
    }

    public function requiresBoot(): bool
    {
        return false;
    }

    public function extract(SourceFile $file, ExtractionContext $ctx): Fragment
    {
        try {
            $stmts = $this->parser->parse($file->contents());
        } catch (Error $e) {
            return new Fragment(warnings: ["{$file->relativePath}: {$e->getMessage()}"]);
        }
        if ($stmts === null) {
            return new Fragment;
        }

        // A visitor that fails on this file is stopped there instead of stopping the build
        // (GuardedVisitor): declarations read halfway are dropped with the file, as for a parse
        // error; facts read halfway are dropped and the declarations kept.
        unset($this->unreadable[$file->relativePath]);
        $declarations = new DeclarationVisitor($file->relativePath, $file->isProject);
        $facts = new MethodFactsVisitor;
        $guardedDeclarations = new GuardedVisitor($declarations);
        $guardedFacts = new GuardedVisitor($facts);
        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $traverser->addVisitor($guardedDeclarations);
        if ($file->isProject) {
            $traverser->addVisitor($guardedFacts);
        }
        $traverser->traverse($stmts);

        $failed = $guardedDeclarations->warning($file->relativePath);
        if ($failed !== null) {
            $this->unreadable[$file->relativePath] = true;
            unset($this->classMetas[$file->relativePath], $this->functionMetas[$file->relativePath]);

            return new Fragment(warnings: [$failed]);
        }
        $this->classMetas[$file->relativePath] = $declarations->classes;
        $this->functionMetas[$file->relativePath] = $declarations->functions;

        $fragment = $this->buildFragment($file, $declarations, $guardedFacts->failure === null ? $facts->facts : []);
        $factsFailed = $guardedFacts->warning($file->relativePath);

        return $factsFailed === null ? $fragment : new Fragment($fragment->nodes, $fragment->edges, [...$fragment->warnings, $factsFailed]);
    }

    /**
     * The name-resolved statements of a PHP file, parsed from disk now. Null for anything that is
     * not PHP and for a file extract() already reported as unparseable.
     *
     * @return AstNode[]|null
     */
    public function statementsFor(SourceFile $file): ?array
    {
        if ($file->lang !== 'php' || isset($this->unreadable[$file->relativePath])) {
            return null;
        }

        try {
            $stmts = $this->parser->parse($file->contents());
        } catch (Error) {
            return null;
        }
        if ($stmts === null) {
            return null;
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);

        return $traverser->traverse($stmts);
    }

    /** @return ClassMeta[] */
    public function classMetasFor(string $relativePath): array
    {
        return $this->classMetas[$relativePath] ?? [];
    }

    /** @return array<string, ?string> */
    public function functionMetasFor(string $relativePath): array
    {
        return $this->functionMetas[$relativePath] ?? [];
    }

    /** @param array<string, array<string, array<string, mixed>>> $facts MethodFactsVisitor::$facts */
    private function buildFragment(SourceFile $file, DeclarationVisitor $declarations, array $facts = []): Fragment
    {
        $fileKey = Key::file($file->relativePath);
        $nodes = [new GraphNode(NodeType::File, $file->relativePath, $fileKey, $file->relativePath)];
        $edges = [];

        foreach ($declarations->classes as $class) {
            [$classNode, $classEdges, $methodNodes] = $this->buildClass($file, $fileKey, $class, $facts[$class->fqcn] ?? []);
            $nodes[] = $classNode;
            $edges = [...$edges, ...$classEdges];
            $nodes = [...$nodes, ...$methodNodes];
        }

        foreach ($declarations->functions as $name => $return) {
            $key = Key::function_($name);
            $nodes[] = new GraphNode(NodeType::Function_, $name, $key, $file->relativePath, $declarations->functionLines[$name] ?? null, ['return' => $return]);
            $edges[] = new Edge(EdgeType::Declares, $fileKey, $key);
        }

        return new Fragment($nodes, $edges);
    }

    /**
     * @param  array<string, array<string, mixed>>  $facts  lowercase method name => what it answers the user with (MethodFactsVisitor)
     * @return array{0: GraphNode, 1: Edge[], 2: GraphNode[]}
     */
    private function buildClass(SourceFile $file, string $fileKey, ClassMeta $class, array $facts = []): array
    {
        $classKey = Key::classLike($class->fqcn);
        $classNode = new GraphNode(NodeType::ClassLike, $class->fqcn, $classKey, $file->relativePath, $class->line, $class->toMeta());
        $edges = [new Edge(EdgeType::Declares, $fileKey, $classKey)];

        if ($class->parent !== null) {
            $edges[] = new Edge(EdgeType::Extends, $classKey, Key::classLike($class->parent));
        }
        foreach ($class->interfaces as $interface) {
            $edges[] = new Edge($class->kind === 'interface' ? EdgeType::Extends : EdgeType::Implements, $classKey, Key::classLike($interface));
        }
        foreach ($class->traits as $trait) {
            $edges[] = new Edge(EdgeType::UsesTrait, $classKey, Key::classLike($trait));
        }

        $methodNodes = [];
        if ($class->project) {
            foreach ($class->methods as $info) {
                $name = $info['name'];
                $methodKey = Key::method($class->fqcn, $name);
                $methodNodes[] = new GraphNode(NodeType::Method, $name, $methodKey, $file->relativePath, $class->methodLines[strtolower($name)] ?? null, [...$info, ...($facts[strtolower($name)] ?? [])]);
                $edges[] = new Edge(EdgeType::Declares, $classKey, $methodKey);

                // The method body already told DeclarationVisitor which model an Eloquent relation
                // targets (SPEC.md 4.1 rule 11) - emitting the edge here needs no resolution pass.
                if ($info['return'] !== null && str_starts_with($info['return'], 'relation<')) {
                    [, $relationName, $target] = explode(',', substr($info['return'], 9, -1), 3);
                    $edges[] = new Edge(
                        EdgeType::Relates,
                        $classKey,
                        Key::classLike($target),
                        $file->relativePath,
                        meta: ['relation' => $relationName, 'method' => $name],
                    );
                }
            }
        }

        // One edge per event class: the store keeps one edge per type, ends, file and line.
        foreach ($class->modelEvents as $event => $modelEvents) {
            $edges[] = new Edge(EdgeType::Dispatches, $classKey, Key::classLike($event), $file->relativePath, $class->line, meta: ['events' => $modelEvents]);
        }
        foreach ($class->listenMap as $event => $listeners) {
            foreach ($listeners as $listener) {
                $edges[] = new Edge(EdgeType::Listens, Key::classLike($listener), Key::classLike($event), $file->relativePath);
            }
        }

        return [$classNode, $edges, $methodNodes];
    }
}
