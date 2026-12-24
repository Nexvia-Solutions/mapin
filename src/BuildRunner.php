<?php

declare(strict_types=1);

namespace Mapin;

use Illuminate\Contracts\Config\Repository;
use Mapin\Access\AccessCheckDetector;
use Mapin\Extract\Blade\BladeExtractor;
use Mapin\Extract\Blade\DirectiveScanner;
use Mapin\Extract\Container\BindingExtractor;
use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Contracts\Extractor;
use Mapin\Extract\Contracts\Fragment;
use Mapin\Extract\Contracts\SourceFile;
use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Extract\Discovery\FileDiscovery;
use Mapin\Extract\Discovery\Hasher;
use Mapin\Extract\Js\ExpressRoutes;
use Mapin\Extract\Js\JsExtractor;
use Mapin\Extract\Js\TypeStripper;
use Mapin\Extract\Markdown\MarkdownExtractor;
use Mapin\Extract\Php\PhpExtractor;
use Mapin\Extract\Routes\RouteExtractor;
use Mapin\Extract\SymbolIndex;
use Mapin\Functional\Contracts\AccessProvider;
use Mapin\Functional\Contracts\MenuProvider;
use Mapin\Functional\DefaultAccessProvider;
use Mapin\Functional\FunctionalLayer;
use Mapin\Graph\Edge;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;
use Mapin\Query\GitStatus;
use Mapin\Resolve\AuthUsers;
use Mapin\Resolve\Resolver;
use Mapin\Store\BuildFeatures;
use Mapin\Store\BuildReport;
use Mapin\Store\SqliteStore;

/**
 * The full discover -> extract -> index -> resolve -> store -> report pipeline (SPEC.md section
 * 2), independent of Artisan or a booted Laravel application. BuildCommand is a thin wrapper
 * around this so the same logic runs from `bin/benchmark` and from tests without needing the
 * console kernel.
 */
final class BuildRunner
{
    /** Appended to the graph's path while a full build is in progress. */
    private const BUILDING_SUFFIX = '.building';

    /** @param  ?TypeStripper  $typeStripper  what removes TypeScript types before parsing (Node by default) */
    public function __construct(private readonly ?TypeStripper $typeStripper = null) {}

    /**
     * @param  string[]  $projectPaths
     * @param  string[]  $vendorPaths
     * @param  string[]  $exclude
     * @param  Extractor[]  $extraExtractors  host app or third-party plugin extractors (SPEC.md
     *                                        section 4: "registered through the service provider"
     *                                        - BuildCommand resolves config('mapin.extractors')
     *                                        into instances and passes them here, since this class
     *                                        itself stays container-agnostic (it also runs from
     *                                        bin/benchmark, with no Laravel application booted)
     * @param  MenuProvider[]  $menuProviders  the host's menu, if it registered any (SPEC.md section 4.3)
     * @param  AccessProvider[]|null  $accessProviders  null means the generic one (middleware `can:` and `permission:`)
     * @param  array<string,mixed>  $functionalOptions  `authorization` (SPEC.md section 4.4: the calls a host declares as access checks, its middleware classification and the handler depth), plus `locale`, `components` and `help_attributes` of the field reader (SPEC.md 4.4), and `js_test_files` (SPEC.md 4.7)
     */
    public function run(
        string $root,
        string $storagePath,
        array $projectPaths,
        array $vendorPaths,
        array $exclude,
        bool $full,
        ?ExtractionContext $ctx = null,
        array $extraExtractors = [],
        array $menuProviders = [],
        ?array $accessProviders = null,
        array $functionalOptions = [],
    ): BuildReport {
        $functional = [$menuProviders, $accessProviders ?? [new DefaultAccessProvider], $functionalOptions];
        if (! $full) {
            return $this->build($root, new SqliteStore($storagePath), $projectPaths, $vendorPaths, $exclude, false, $ctx, $extraExtractors, null, $functional);
        }

        // A full build starts from nothing, so it is built next to the live graph and only moved
        // over it once it is finished. Until then the live graph keeps answering, and a build that
        // dies (an exception, or PHP running out of memory, which is not catchable) leaves it as it
        // was instead of leaving no graph at all (SPEC.md 1.28).
        $buildPath = $storagePath.self::BUILDING_SUFFIX;
        $this->discardFiles($buildPath);

        // Runs at the end of the process, which is the only place left once PHP is out of memory.
        /** @var bool $settled */
        $settled = false;
        register_shutdown_function(function () use ($buildPath, &$settled): void {
            if (! $settled) {
                $this->discardFiles($buildPath);
            }
        });

        try {
            $store = new SqliteStore($buildPath);
            $report = $this->build($root, $store, $projectPaths, $vendorPaths, $exclude, true, $ctx, $extraExtractors, $storagePath, $functional);
            $store->close();
            $this->swapIn($buildPath, $storagePath);
        } catch (\Throwable $e) {
            $this->discardFiles($buildPath);
            throw $e;
        } finally {
            $settled = true;
        }

        return $report;
    }

    /**
     * @param  string[]  $projectPaths
     * @param  string[]  $vendorPaths
     * @param  string[]  $exclude
     * @param  Extractor[]  $extraExtractors
     * @param  ?string  $historyFrom  the graph this build replaces: its history tables (SqliteStore::HISTORY_TABLES)
     *                                are carried into $store before this build is recorded
     * @param  array{0: MenuProvider[], 1: AccessProvider[], 2: array<string,mixed>}  $functional  the providers and options the functional layer runs with
     */
    private function build(
        string $root,
        SqliteStore $store,
        array $projectPaths,
        array $vendorPaths,
        array $exclude,
        bool $full,
        ?ExtractionContext $ctx,
        array $extraExtractors,
        ?string $historyFrom,
        array $functional,
    ): BuildReport {
        $start = microtime(true);
        $ctx ??= new ExtractionContext($root, booted: false);

        $projectFiles = iterator_to_array((new FileDiscovery($root, $projectPaths, $exclude, isProject: true))->discover());
        $vendorFiles = iterator_to_array((new FileDiscovery($root, $vendorPaths, $exclude, isProject: false))->discover());
        $allFiles = array_merge($projectFiles, $vendorFiles);

        $storedHashes = $store->fileHashes();
        $discoveredPaths = array_map(static fn (SourceFile $f) => $f->relativePath, $allFiles);
        $deletedPaths = array_values(array_diff(array_keys($storedHashes), $discoveredPaths));

        /** @var SourceFile[] $changedFiles */
        $changedFiles = array_values(array_filter(
            $allFiles,
            static fn (SourceFile $f) => $full || ! isset($storedHashes[$f->relativePath]) || $storedHashes[$f->relativePath] !== $f->hash,
        ));

        if ($deletedPaths !== []) {
            $store->deleteFiles($deletedPaths);
        }

        $phpExtractor = new PhpExtractor;
        // requiresBoot() itself is documentation only (nothing reads it - RouteExtractor and
        // BindingExtractor are gated by ExtractionContext null-checks the same way), so $ctx->booted
        // is the real gate here too: the compiler-based BladeExtractor needs a real BladeCompiler
        // from the container, DirectiveScanner (its own regex fallback) needs nothing booted at all.
        $bladeExtractor = $ctx->booted ? new BladeExtractor : new DirectiveScanner;
        /** @var Extractor[] */
        $fileExtractors = [$phpExtractor, $bladeExtractor, ...$extraExtractors];

        $warnings = [];
        $fragments = [];
        foreach ($changedFiles as $file) {
            $fragment = $this->extractWith($fileExtractors, $file, $ctx);
            if ($fragment !== null) {
                $fragments[$file->relativePath] = $fragment;
                $warnings = array_merge($warnings, $fragment->warnings);
            }
        }

        // One transaction for every file row, not one commit (and one fsync) per file: on the three
        // real apps measured on 2026-12-15 this loop alone was 31 to 41% of a --full build.
        $fileIds = $store->transaction(static function () use ($store, $changedFiles): array {
            $ids = [];
            foreach ($changedFiles as $file) {
                $ids[$file->relativePath] = $store->upsertFile($file, strlen($file->contents()));
            }

            return $ids;
        });

        // Read declared symbols for the changed files as still stored (pre-change) before anything
        // below overwrites their nodes, then compare against what they declare now. The union is
        // every symbol this build actually changed, added or removed.
        $affectedFiles = [];
        if (! $full && ($changedFiles !== [] || $deletedPaths !== [])) {
            $affectedFiles = $this->findAffectedFiles($root, $store, $phpExtractor, $changedFiles, $fileIds, $deletedPaths);
            foreach ($affectedFiles as $file) {
                $fragment = $this->extractWith($fileExtractors, $file, $ctx);
                if ($fragment !== null) {
                    $fragments[$file->relativePath] = $fragment;
                    $warnings = array_merge($warnings, $fragment->warnings);
                }
                $fileIds[$file->relativePath] = $store->fileId($file->relativePath);
            }
        }

        $filesToResolve = array_merge($changedFiles, $affectedFiles);

        $index = new SymbolIndex;
        $store->hydrateIndex($index, array_values($fileIds));
        foreach ($filesToResolve as $file) {
            foreach ($phpExtractor->classMetasFor($file->relativePath) as $classMeta) {
                $index->addClass($classMeta);
            }
            foreach ($phpExtractor->functionMetasFor($file->relativePath) as $name => $return) {
                $index->addFunction($name, $return);
            }
        }

        $totalNodes = 0;
        $totalEdges = 0;
        $totalUnresolved = 0;
        // Counting the reported node total needs to survive across every separate upsertNodes() call
        // in this one build, not just within a single call - two different files each referencing the
        // same external class (Illuminate\Support\Str, say) each produce their own extraNode with the
        // identical key, in two separate Resolver::resolveFile() calls (one per file). Each call's own
        // id-by-key result is correctly deduplicated on its own, but that alone still double-counts a
        // key seen in an earlier call - $seenNodeKeys is what makes a key count as a new node exactly
        // once for the whole build, matching the row it actually becomes (found 2026-09-08, the same
        // day as the per-call fix below: a real application still over-reported after that fix alone,
        // because it never covered a key repeating ACROSS files, only within one file's own nodes).
        $seenNodeKeys = [];
        $countNewNodes = function (array $nodeIds) use (&$seenNodeKeys): int {
            $new = 0;
            foreach (array_keys($nodeIds) as $key) {
                if (! isset($seenNodeKeys[$key])) {
                    $seenNodeKeys[$key] = true;
                    $new++;
                }
            }

            return $new;
        };

        // Pass 1: upsert every file's own nodes first, in its own transaction. Route/binding
        // extraction below and edge resolution in pass 2 both need these nodes to already exist:
        // an edge from one file in this batch can target a class declared by another file in the
        // same batch, and route/binding edges target project classes too. Markdown files' own doc
        // and section nodes are upserted here too, for the same reason: a same-page anchor link or
        // a link to another markdown file in this same batch needs that file's own doc node to
        // already exist by the time links are resolved in pass 2, not just be about to.
        $markdownExtractor = new MarkdownExtractor;
        $jsExtractor = new JsExtractor($this->typeStripper, (array) ($functional[2]['js_test_files'] ?? JsExtractor::TEST_FILES));
        $warnings = [...$warnings, ...$jsExtractor->prepare($filesToResolve)];
        /** @var array<string, ?array<string,mixed>> $jsSymbolsByFile */
        $jsSymbolsByFile = [];
        /** @var array<string, array<int, array{level: int, title: string, anchor: string, line: int, text: string}>> $markdownSectionsByFile */
        $markdownSectionsByFile = [];
        /** @var array<string, array<int, array{verb: ?string, url: string, runtime: int, line: int, source: ?string}>> $jsCallsByFile */
        $jsCallsByFile = [];
        /** @var array<string, array<string,int>> $nodeIdsByFile */
        $nodeIdsByFile = [];
        $store->transaction(function () use ($store, $filesToResolve, $fragments, $fileIds, $markdownExtractor, $jsExtractor, $countNewNodes, &$markdownSectionsByFile, &$jsCallsByFile, &$jsSymbolsByFile, &$nodeIdsByFile, &$totalNodes, &$warnings): void {
            foreach ($filesToResolve as $file) {
                if ($file->lang === 'md') {
                    $parsed = $markdownExtractor->nodes($file);
                    $markdownSectionsByFile[$file->relativePath] = $parsed['sections'];
                    $fileId = $fileIds[$file->relativePath];
                    $store->pruneStaleNodes($fileId, array_map(static fn ($n) => $n->key, $parsed['nodes']));
                    $store->clearFileOutput($fileId);
                    $nodeIdsByFile[$file->relativePath] = $store->upsertNodes($parsed['nodes'], $fileId);
                    $totalNodes += $countNewNodes($nodeIdsByFile[$file->relativePath]);

                    continue;
                }
                if ($file->lang === 'js') {
                    $parsed = $jsExtractor->nodes($file);
                    $jsCallsByFile[$file->relativePath] = $parsed['calls'];
                    $jsSymbolsByFile[$file->relativePath] = $parsed['symbols'];
                    $warnings = [...$warnings, ...$parsed['warnings']];
                    $fileId = $fileIds[$file->relativePath];
                    $store->pruneStaleNodes($fileId, array_map(static fn ($n) => $n->key, $parsed['nodes']));
                    $store->clearFileOutput($fileId);
                    $nodeIdsByFile[$file->relativePath] = $store->upsertNodes($parsed['nodes'], $fileId);
                    $totalNodes += $countNewNodes($nodeIdsByFile[$file->relativePath]);

                    continue;
                }
                $fragment = $fragments[$file->relativePath] ?? null;
                if ($fragment === null) {
                    continue;
                }
                $fileId = $fileIds[$file->relativePath];
                // A component is shared by every view that uses it: it is referenced, not owned.
                $components = array_values(array_filter($fragment->nodes, static fn ($n): bool => $n->type === NodeType::Component));
                $owned = array_values(array_filter($fragment->nodes, static fn ($n): bool => $n->type !== NodeType::Component));
                $store->releaseComponents();
                $store->pruneStaleNodes($fileId, array_map(static fn ($n) => $n->key, $owned));
                $store->clearFileOutput($fileId);
                $nodeIdsByFile[$file->relativePath] = [
                    ...$store->upsertNodes($owned, $fileId),
                    ...$store->upsertReferencedNodes($components),
                ];
                $totalNodes += $countNewNodes($nodeIdsByFile[$file->relativePath]);
            }
        });

        // Routes and container bindings are not tied to one file (SPEC.md section 4's own
        // extractor table: their input is "booted router"/"booted container", not a file set), so
        // they run once per build here - now that every project class/method node exists, their
        // own edges (routes_to, uses_middleware, binds) can resolve their target IDs too.
        [$routeNodeCount, $routeEdgeCount, $routeWarnings] = $this->extractRoutes($ctx, $index, $store, $countNewNodes);
        $warnings = array_merge($warnings, $routeWarnings);
        $totalNodes += $routeNodeCount;
        $totalEdges += $routeEdgeCount;
        $totalEdges += $this->extractBindings($ctx, $index, $store);

        // Express routes (SPEC.md section 4.10) are put together across modules from what pass 1
        // kept of each one, so they come after it, and before pass 2, where a call from the
        // browser looks for the route it requests. Their unresolved rows wait for pass 3, which
        // replaces each resolved file's rows.
        $express = (new ExpressRoutes($store, (array) ($functional[2]['authorization']['calls'] ?? []), (array) ($functional[2]['routes'] ?? [])))->build();
        $totalNodes += $this->storeExpressRoutes($store, $express, $countNewNodes, $totalEdges);
        $warnings = array_merge($warnings, $express['warnings']);
        $routeKeysByName = $store->routeKeysByName();

        $resolver = new Resolver($index, $routeKeysByName, new AccessCheckDetector((array) ($functional[2]['authorization']['calls'] ?? [])), $this->authUsers($ctx, $index));

        $store->transaction(function () use ($store, $ctx, $filesToResolve, $fragments, $fileIds, $phpExtractor, $bladeExtractor, $resolver, $markdownExtractor, $markdownSectionsByFile, $jsExtractor, $jsCallsByFile, $jsSymbolsByFile, $nodeIdsByFile, $countNewNodes, &$totalNodes, &$totalEdges, &$totalUnresolved, &$warnings): void {
            // Pass 2: resolve each file's calls/instantiates/etc, but still don't look up target
            // node IDs yet - an extraNode (view, table, component) created while resolving one
            // file could be the target of an edge from a file resolved earlier in this same loop.
            // Markdown files resolve their links and mentions here too, now that every other
            // file's nodes - including every other markdown file's own doc/section nodes from pass
            // 1 above, and the routes/bindings extracted between pass 1 and here - exist to search.
            // JS files resolve their requests edges here for the identical reason: route nodes only
            // exist from that same routes/bindings step between pass 1 and here.
            /** @var array<string, array{0: int, 1: array<string,int>, 2: Edge[], 3: UnresolvedRow[]}> $perFile */
            $perFile = [];
            foreach ($filesToResolve as $file) {
                $fileId = $fileIds[$file->relativePath];
                $nodeIds = $nodeIdsByFile[$file->relativePath] ?? [];

                if ($file->lang === 'md') {
                    $sections = $markdownSectionsByFile[$file->relativePath] ?? [];
                    $resolved = $markdownExtractor->edges($file, $sections, $store);
                    $perFile[$file->relativePath] = [$fileId, $nodeIds, $resolved['edges'], $resolved['unresolved']];

                    continue;
                }
                if ($file->lang === 'js') {
                    $calls = $jsCallsByFile[$file->relativePath] ?? [];
                    $resolved = $jsExtractor->edges($file, $calls, $store, $jsSymbolsByFile[$file->relativePath] ?? null);
                    $perFile[$file->relativePath] = [$fileId, $nodeIds, $resolved['edges'], $resolved['unresolved']];

                    continue;
                }

                $fragment = $fragments[$file->relativePath] ?? null;
                if ($fragment === null) {
                    continue;
                }

                $edges = $fragment->edges;
                $unresolved = [];
                // Neither extractor keeps a file's AST past extract(): it is parsed again here, one
                // file at a time, so only one tree is in memory at once (SPEC.md 1.29). A .blade.php
                // file's compiled PHP only exists when the build was booted (SPEC.md 1.21);
                // DirectiveScanner (the --no-boot fallback) has no compiler, so this stays null for
                // it - and PhpExtractor::statementsFor() is null for anything that is not PHP.
                $stmts = $file->lang === 'blade' && $bladeExtractor instanceof BladeExtractor
                    ? $bladeExtractor->statementsFor($file, $ctx)
                    : $phpExtractor->statementsFor($file);
                if ($stmts !== null) {
                    $resolved = $resolver->resolveFile($file->relativePath, $stmts);
                    $edges = array_merge($edges, $resolved['edges']);
                    $warnings = [...$warnings, ...$resolved['warnings']];
                    $unresolved = $bladeExtractor instanceof BladeExtractor && $file->lang === 'blade'
                        ? $bladeExtractor->filterRuntimeNoise($resolved['unresolved'])
                        : $resolved['unresolved'];
                    if ($resolved['extraNodes'] !== []) {
                        // extraNodes are only deduplicated within the one ReferenceVisitor instance
                        // that produced them (one per file) - two files referencing the same
                        // view/table/external class each contribute their own extraNode with the same
                        // key, in two separate upsertNodes() calls here. $countNewNodes (not a plain
                        // count()) is what makes that collapse in the total too, the same way it
                        // already collapses in the row this actually becomes.
                        $extraNodeIds = $store->upsertReferencedNodes($resolved['extraNodes']);
                        $totalNodes += $countNewNodes($extraNodeIds);
                        $nodeIds = array_merge($nodeIds, $extraNodeIds);
                    }
                }

                $perFile[$file->relativePath] = [$fileId, $nodeIds, $edges, $unresolved];
            }

            // Pass 3: every node any file's edges could target now exists in the store, so
            // resolving target keys to IDs no longer depends on file or extractor ordering.
            foreach ($perFile as [$fileId, $nodeIds, $edges, $unresolved]) {
                $targetKeys = array_merge(
                    array_map(static fn ($e) => $e->fromKey, $edges),
                    array_map(static fn ($e) => $e->toKey, $edges),
                );
                $nodeIds = array_merge($nodeIds, $store->nodeIds($targetKeys));

                $totalEdges += $store->insertEdges($edges, $nodeIds, $fileId);
                $totalUnresolved += $store->insertUnresolved($unresolved, $fileId);

                $deps = [];
                foreach ($edges as $edge) {
                    $deps = array_merge($deps, $edge->dependsOn);
                }
                foreach ($unresolved as $row) {
                    $deps = array_merge($deps, $row->dependsOn);
                }
                $store->replaceSymbolDeps($fileId, $deps);
            }
        });

        $totalUnresolved += $store->transaction(static fn (): int => $store->replaceExpressUnresolved($express['unresolved']));

        // Every edge of this build is in: a component no edge points at any more can go.
        $store->deleteOrphanComponents();

        // After every route, handler and rendered view of this build is stored, since the layer is
        // derived from them. Not file-bound, so it runs on every build, incremental ones included.
        $functionalReport = (new FunctionalLayer($store, $root, $functional[0], $functional[1], options: $functional[2]))->build($ctx);
        $totalNodes += $functionalReport['nodes'];
        $totalEdges += $functionalReport['edges'];

        // Before recordBuild(), so lastBuild() stays this build and not the oldest carried one.
        // Read now rather than when the build started: a query that found nothing while this build
        // was running is in the live graph's history too.
        if ($historyFrom !== null) {
            $store->restoreHistory(SqliteStore::readHistory($historyFrom));
        }

        $duration = microtime(true) - $start;
        $report = new BuildReport(
            $full ? 'full' : 'incremental',
            count($allFiles),
            count($changedFiles),
            count($affectedFiles),
            count($deletedPaths),
            $totalNodes,
            $totalEdges,
            $totalUnresolved,
            $duration,
            $warnings,
        );
        // Only a build that read every file with this version says the graph has what this version
        // keeps (BuildFeatures): a full one, or the first one on an empty graph. An incremental build
        // leaves the list as it was.
        if ($full || $storedHashes === []) {
            $store->setMeta(BuildFeatures::META_KEY, BuildFeatures::stored());
        }
        $store->recordBuild(
            gmdate('c', (int) $start),
            $report->mode,
            $report->filesSeen,
            $report->filesChanged,
            $report->filesAffected,
            $report->nodes,
            $report->edges,
            $report->unresolved,
            $report->warnings,
            $this->currentCommit($root),
        );
        $store->recordBuildWarnings($report->warnings);
        $store->pruneResolvedBuildWarnings(
            $report->warnings,
            $discoveredPaths,
            array_map(static fn (SourceFile $f) => $f->relativePath, [...$changedFiles, ...$affectedFiles]),
            routesRead: $ctx->router !== null,
        );

        return $report;
    }

    /** Replaces the live graph with a finished one. Both are in the same directory, so the move is atomic. */
    private function swapIn(string $builtPath, string $storagePath): void
    {
        // The journal of the graph being replaced belongs to that file. Left next to the new one,
        // SQLite would replay it into it.
        foreach (['-wal', '-shm'] as $suffix) {
            @unlink($storagePath.$suffix);
        }
        if (! rename($builtPath, $storagePath)) {
            throw new \RuntimeException("Mapin: built the new graph but could not move it over {$storagePath}.");
        }
    }

    private function discardFiles(string $path): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($path.$suffix);
        }
    }

    /**
     * Every supporting extractor gets a turn, not just the first one to claim the file - a plugin
     * extractor (config('mapin.extractors'), docs/EXTENDING.md) that also supports `.php` files
     * needs to run alongside PhpExtractor, contributing its own nodes and edges on top, not replace
     * it. For the two built-in extractors this is unchanged behaviour: their own supports() checks
     * are mutually exclusive by lang, so at most one of them ever matches a given file anyway.
     *
     * @param  Extractor[]  $extractors
     */
    private function extractWith(array $extractors, SourceFile $file, ExtractionContext $ctx): ?Fragment
    {
        $nodes = [];
        $edges = [];
        $warnings = [];
        $matched = false;
        foreach ($extractors as $extractor) {
            if (! $extractor->supports($file)) {
                continue;
            }
            $matched = true;
            $fragment = $extractor->extract($file, $ctx);
            $nodes = [...$nodes, ...$fragment->nodes];
            $edges = [...$edges, ...$fragment->edges];
            $warnings = [...$warnings, ...$fragment->warnings];
        }

        return $matched ? new Fragment($nodes, $edges, $warnings) : null;
    }

    /**
     * @param  callable(array<string,int>):int  $countNewNodes
     * @return array{0: int, 1: int, 2: string[]} [nodes persisted, edges persisted, warnings]
     */
    private function extractRoutes(ExtractionContext $ctx, SymbolIndex $index, SqliteStore $store, callable $countNewNodes): array
    {
        $extractor = new RouteExtractor;
        $fragment = $extractor->extract($ctx, $index);
        if ($fragment->nodes === [] && $fragment->edges === []) {
            return [0, 0, $fragment->warnings];
        }

        $nodeCount = 0;
        $edgeCount = $store->transaction(function () use ($store, $fragment, $countNewNodes, &$nodeCount): int {
            $store->clearRouteData(array_map(static fn ($n) => $n->key, $fragment->nodes));
            $routeNodeIds = $store->upsertNodes($fragment->nodes, null);
            $nodeCount = $countNewNodes($routeNodeIds);
            $targetKeys = array_merge(
                array_map(static fn ($e) => $e->fromKey, $fragment->edges),
                array_map(static fn ($e) => $e->toKey, $fragment->edges),
            );
            $nodeIds = array_merge($routeNodeIds, $store->nodeIds($targetKeys));

            return $store->insertEdges($fragment->edges, $nodeIds, null);
        });

        return [$nodeCount, $edgeCount, $fragment->warnings];
    }

    /**
     * @param  array{nodes: Node[], edges: Edge[], unresolved: array<string, list<UnresolvedRow>>, warnings: string[]}  $express
     * @return int new nodes
     */
    private function storeExpressRoutes(SqliteStore $store, array $express, callable $countNewNodes, int &$totalEdges): int
    {
        return $store->transaction(function () use ($store, $express, $countNewNodes, &$totalEdges): int {
            $store->clearExpressRoutes(array_map(static fn ($n) => $n->key, $express['nodes']));
            if ($express['nodes'] === []) {
                return 0;
            }
            $routeNodeIds = $store->upsertNodes($express['nodes'], null);
            $targetKeys = array_map(static fn ($e) => $e->toKey, $express['edges']);
            $totalEdges += $store->insertEdges($express['edges'], [...$routeNodeIds, ...$store->nodeIds($targetKeys)], null);

            return $countNewNodes($routeNodeIds);
        });
    }

    /**
     * The user model `auth()->user()` and `$request->user()` return, per guard: from the booted app's
     * `auth` config, or the conventional `App\Models\User` without a boot (SPEC.md 3.3).
     */
    private function authUsers(ExtractionContext $ctx, SymbolIndex $index): AuthUsers
    {
        if (! $ctx->booted || $ctx->container === null) {
            return AuthUsers::guessed($index);
        }
        $config = $ctx->container->bound('config') ? $ctx->container->make('config') : null;
        $auth = $config instanceof Repository ? $config->get('auth') : null;

        return AuthUsers::fromConfig(is_array($auth) ? $auth : []);
    }

    private function extractBindings(ExtractionContext $ctx, SymbolIndex $index, SqliteStore $store): int
    {
        $extractor = new BindingExtractor;
        $fragment = $extractor->extract($ctx, $index);
        if ($fragment->edges === []) {
            return 0;
        }

        return $store->transaction(function () use ($store, $fragment): int {
            $store->clearBindingData();
            $targetKeys = array_merge(
                array_map(static fn ($e) => $e->fromKey, $fragment->edges),
                array_map(static fn ($e) => $e->toKey, $fragment->edges),
            );
            $nodeIds = $store->nodeIds($targetKeys);

            return $store->insertEdges($fragment->edges, $nodeIds, null);
        });
    }

    /**
     * Files whose own content did not change but whose earlier resolution depended on a symbol
     * that one of the changed files added, removed or changed - see SPEC.md section 1.4 and
     * section 5, and SqliteStore's symbol_deps table.
     *
     * A JavaScript module is one symbol, `jsmodule:<path>`: what reads it (an import, a call into
     * it) depends on all of it, and so does what looked for it and did not find it. A deleted
     * file counts as changed for this.
     *
     * @param  SourceFile[]  $changedFiles
     * @param  array<string,int>  $changedFileIds  keyed by relative path
     * @param  string[]  $deletedPaths
     * @return SourceFile[]
     */
    private function findAffectedFiles(string $root, SqliteStore $store, PhpExtractor $extractor, array $changedFiles, array $changedFileIds, array $deletedPaths = []): array
    {
        $oldSymbols = $store->declaredSymbolsForFiles(array_values($changedFileIds));

        $newSymbols = array_map(static fn (string $path): string => 'jsmodule:'.$path, $deletedPaths);
        foreach ($changedFiles as $file) {
            if ($file->lang === 'js') {
                $newSymbols[] = 'jsmodule:'.$file->relativePath;

                continue;
            }
            foreach ($extractor->classMetasFor($file->relativePath) as $classMeta) {
                $newSymbols[] = strtolower($classMeta->fqcn);
                foreach ($classMeta->interfaces as $interface) {
                    $newSymbols[] = strtolower($interface);
                }
            }
            foreach ($extractor->functionMetasFor($file->relativePath) as $name => $return) {
                $newSymbols[] = 'function:'.strtolower($name);
            }
        }

        $changedSymbols = array_values(array_unique(array_merge($oldSymbols, $newSymbols)));
        if ($changedSymbols === []) {
            return [];
        }

        $affectedFileIds = array_values(array_diff($store->filesDependingOn($changedSymbols), array_values($changedFileIds)));
        if ($affectedFileIds === []) {
            return [];
        }

        $files = [];
        foreach ($store->filesById($affectedFileIds) as $row) {
            $absolutePath = $root.'/'.$row['path'];
            if (! is_file($absolutePath)) {
                // Deleted between the last build and now, but not through this build's own
                // discovery pass (e.g. removed by something else mid-build) - nothing to re-resolve.
                continue;
            }
            $files[] = new SourceFile($row['path'], $absolutePath, $row['lang'], Hasher::hashFile($absolutePath), $row['is_project']);
        }

        return $files;
    }

    /** @return string[] */
    public function autoDetectVendorPaths(string $root): array
    {
        $candidates = [
            'vendor/laravel/framework/src/Illuminate',
            'vendor/illuminate',
            'vendor/nesbot/carbon/src',
        ];

        return array_values(array_filter($candidates, static fn ($path) => is_dir($root.'/'.$path)));
    }

    private function currentCommit(string $root): ?string
    {
        // git itself first: it follows a worktree's .git file and packed refs, which reading
        // .git/HEAD by hand does not. The file read stays as the fallback for a machine where the
        // git binary is not available to PHP, which is the case it was written for.
        $head = (new GitStatus)->headCommit($root);
        if ($head !== null && $head !== '') {
            return substr($head, 0, 12);
        }
        if (! is_dir($root.'/.git')) {
            return null;
        }
        $head = @file_get_contents($root.'/.git/HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        if (! str_starts_with($head, 'ref:')) {
            return substr($head, 0, 12);
        }
        $ref = trim(substr($head, 4));
        $refPath = $root.'/.git/'.$ref;

        return is_file($refPath) ? substr(trim((string) file_get_contents($refPath)), 0, 12) : null;
    }
}
