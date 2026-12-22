<?php

declare(strict_types=1);

namespace Mapin\Store;

use Mapin\Extract\ClassMeta;
use Mapin\Extract\Contracts\SourceFile;
use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Extract\SymbolIndex;
use Mapin\Graph\Edge;
use Mapin\Graph\Node;
use Mapin\Graph\NodeType;

final class SqliteStore
{
    /**
     * What a rebuild cannot give back: every other table is derived from the source tree, these
     * three record what happened to the graph (which queries found nothing, which files failed to
     * compile, which builds ran). A full build and a schema upgrade both start from an empty graph,
     * and both carry these across (SPEC.md 1.28).
     */
    public const HISTORY_TABLES = ['builds', 'query_misses', 'build_warnings'];

    private \PDO $pdo;

    public function __construct(private readonly string $path)
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->pdo = $this->open();
    }

    private function open(): \PDO
    {
        $pdo = new \PDO('sqlite:'.$this->path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        if (! Schema::isCurrent($pdo)) {
            $history = self::historyRows($pdo);
            Schema::reset($pdo);
            Schema::install($pdo);
            self::insertHistory($pdo, $history);
        }

        return $pdo;
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /**
     * Folds the journal into the database file and drops the connection, leaving one
     * self-contained file that can be moved. The store cannot be used afterwards.
     */
    public function close(): void
    {
        $this->pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $this->pdo->exec('PRAGMA journal_mode = DELETE');
        unset($this->pdo);
    }

    /**
     * The rows of HISTORY_TABLES in the graph file at $path, keyed by table. Empty when there is no
     * graph there, or it cannot be read: a file that is not a database holds nothing to carry
     * over, and this must never create the file it is asked about.
     *
     * @return array<string, array<int, array<string,mixed>>>
     */
    public static function readHistory(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        try {
            $pdo = new \PDO('sqlite:'.$path);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

            return self::historyRows($pdo);
        } catch (\PDOException) {
            return [];
        }
    }

    /**
     * Puts rows from readHistory() into this store, keeping their ids so an export bookkeeping
     * column (`exported_at`) still points at the same rows. Columns this schema no longer has are
     * dropped, and a row that cannot go in (a missing NOT NULL column, a duplicate) is skipped
     * rather than failing the build that is carrying it.
     *
     * @param  array<string, array<int, array<string,mixed>>>  $history
     */
    public function restoreHistory(array $history): void
    {
        self::insertHistory($this->pdo, $history);
    }

    /** @return array<string, array<int, array<string,mixed>>> */
    private static function historyRows(\PDO $pdo): array
    {
        $history = [];
        foreach (self::HISTORY_TABLES as $table) {
            try {
                $stmt = $pdo->query("SELECT * FROM {$table} ORDER BY id");
            } catch (\PDOException) {
                // Not there: a brand new file, or a schema older than the table.
                continue;
            }
            $history[$table] = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        }

        return $history;
    }

    /** @param  array<string, array<int, array<string,mixed>>>  $history */
    private static function insertHistory(\PDO $pdo, array $history): void
    {
        $pdo->beginTransaction();
        try {
            foreach (self::HISTORY_TABLES as $table) {
                $rows = $history[$table] ?? [];
                if ($rows === []) {
                    continue;
                }
                $info = $pdo->query("PRAGMA table_info({$table})");
                $known = array_column($info !== false ? $info->fetchAll(\PDO::FETCH_ASSOC) : [], 'name');
                $columns = array_values(array_intersect(array_keys($rows[0]), $known));
                if ($columns === []) {
                    continue;
                }
                $stmt = $pdo->prepare(sprintf(
                    'INSERT OR IGNORE INTO %s (%s) VALUES (%s)',
                    $table,
                    implode(', ', $columns),
                    implode(', ', array_fill(0, count($columns), '?')),
                ));
                foreach ($rows as $row) {
                    $stmt->execute(array_map(static fn (string $column) => $row[$column] ?? null, $columns));
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @return array<string,string> relative path => content hash, for every stored file */
    public function fileHashes(): array
    {
        $stmt = $this->pdo->query('SELECT path, hash FROM files');

        return $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_KEY_PAIR) : [];
    }

    /** @param string[] $paths */
    public function deleteFiles(array $paths): void
    {
        if ($paths === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($paths), '?'));
        $this->pdo->prepare("DELETE FROM files WHERE path IN ($placeholders)")->execute(array_values($paths));
    }

    public function upsertFile(SourceFile $file, int $size): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO files (path, lang, is_project, hash, size, extracted_at) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(path) DO UPDATE SET lang = excluded.lang, is_project = excluded.is_project,
                hash = excluded.hash, size = excluded.size, extracted_at = excluded.extracted_at',
        );
        $stmt->execute([$file->relativePath, $file->lang, (int) $file->isProject, $file->hash, $size, gmdate('c')]);

        return $this->fileId($file->relativePath);
    }

    public function fileId(string $path): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM files WHERE path = ?');
        $stmt->execute([$path]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new \RuntimeException("Mapin: file not found in store: {$path}");
        }

        return (int) $id;
    }

    /**
     * @param  Node[]  $nodes
     * @return array<string,int> key to id
     */
    public function upsertNodes(array $nodes, ?int $fileId): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO nodes (type, name, key, file_id, line, meta) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET type = excluded.type, name = excluded.name,
                file_id = excluded.file_id, line = excluded.line, meta = excluded.meta',
        );
        foreach ($nodes as $node) {
            $stmt->execute([$node->type->value, $node->name, $node->key, $fileId, $node->line, $node->meta === [] ? null : json_encode($node->meta)]);
        }

        return $this->nodeIds(array_map(static fn (Node $n) => $n->key, $nodes));
    }

    /**
     * For nodes a file only refers to (a view it renders, a table it writes, a class it imports
     * from outside the project): creates the ones that do not exist yet and leaves the rest alone.
     * upsertNodes() would overwrite the existing row with this reference's empty file, line and
     * meta, and a rendered view would lose the file that declares it (508 of 927 views did on a
     * real app, found 2026-12-15 with the functional layer).
     *
     * @param  Node[]  $nodes
     * @return array<string,int> key => id
     */
    public function upsertReferencedNodes(array $nodes): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO nodes (type, name, key, file_id, line, meta) VALUES (?, ?, ?, NULL, ?, ?)
             ON CONFLICT(key) DO NOTHING',
        );
        foreach ($nodes as $node) {
            $stmt->execute([$node->type->value, $node->name, $node->key, $node->line, $node->meta === [] ? null : json_encode($node->meta)]);
        }

        return $this->nodeIds(array_map(static fn (Node $n) => $n->key, $nodes));
    }

    /**
     * A Blade component belongs to no file: many views use it. It used to take the file of the last
     * view that mentioned it, so when that view stopped using it, pruning that file deleted the
     * component and, by cascade, the `uses_component` edges of every other view. Components are
     * now referenced nodes (never overwritten, no owner); a graph built before this has its
     * components released here, and deleteOrphanComponents() removes the ones nobody uses.
     */
    public function releaseComponents(): void
    {
        $this->pdo->exec("UPDATE nodes SET file_id = NULL WHERE type = 'component' AND file_id IS NOT NULL");
    }

    /** A component with no edge at all: the last view that used it stopped (or was deleted). */
    public function deleteOrphanComponents(): int
    {
        return (int) $this->pdo->exec(
            "DELETE FROM nodes WHERE type = 'component' AND file_id IS NULL
             AND NOT EXISTS (SELECT 1 FROM edges WHERE edges.to_id = nodes.id OR edges.from_id = nodes.id)",
        );
    }

    /**
     * @param  string[]  $keys
     * @return array<string,int>
     */
    public function nodeIds(array $keys): array
    {
        $keys = array_values(array_unique($keys));
        $result = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT key, id FROM nodes WHERE key IN ($placeholders)");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_KEY_PAIR) as $key => $id) {
                $result[$key] = (int) $id;
            }
        }

        return $result;
    }

    /** @return string[] node keys currently stored for this file */
    public function nodeKeysForFile(int $fileId): array
    {
        $stmt = $this->pdo->prepare('SELECT key FROM nodes WHERE file_id = ?');
        $stmt->execute([$fileId]);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Removes nodes that belonged to this file but were not produced by the latest extraction.
     *
     * @param  string[]  $survivingKeys
     */
    public function pruneStaleNodes(int $fileId, array $survivingKeys): void
    {
        $existing = $this->nodeKeysForFile($fileId);
        $stale = array_diff($existing, $survivingKeys);
        if ($stale === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($stale), '?'));
        $this->pdo->prepare("DELETE FROM nodes WHERE file_id = ? AND key IN ($placeholders)")
            ->execute([$fileId, ...array_values($stale)]);
    }

    public function clearFileOutput(int $fileId): void
    {
        $this->pdo->prepare('DELETE FROM edges WHERE file_id = ?')->execute([$fileId]);
        $this->pdo->prepare('DELETE FROM unresolved WHERE file_id = ?')->execute([$fileId]);
    }

    /**
     * @param  Edge[]  $edges
     * @param  array<string,int>  $nodeIds
     */
    public function insertEdges(array $edges, array $nodeIds, ?int $fileId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO edges (type, from_id, to_id, file_id, line, resolution, confidence, meta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(type, from_id, to_id, file_id, line) DO UPDATE SET resolution = excluded.resolution,
                confidence = excluded.confidence, meta = excluded.meta',
        );
        // Measured as a real COUNT(*) delta, not by deduplicating the tuple in PHP (tried first,
        // reverted 2026-09-08): `line` is nullable, and SQLite's own UNIQUE index treats every NULL
        // as distinct from every other NULL, so two Edge objects sharing (type, from_id, to_id,
        // file_id) with line=null are NOT the same row on conflict - they are two real rows. A PHP
        // string key built from those same columns can't reproduce that without reimplementing
        // SQLite's own null-handling; asking the table what actually changed sidesteps needing to.
        $before = (int) $this->pdo->query('SELECT COUNT(*) FROM edges')->fetchColumn();
        foreach ($edges as $edge) {
            $fromId = $nodeIds[$edge->fromKey] ?? null;
            $toId = $nodeIds[$edge->toKey] ?? null;
            if ($fromId === null || $toId === null) {
                continue;
            }
            $stmt->execute([
                $edge->type->value, $fromId, $toId, $fileId, $edge->line,
                $edge->resolution?->value, $edge->confidence, $edge->meta === [] ? null : json_encode($edge->meta),
            ]);
        }

        return ((int) $this->pdo->query('SELECT COUNT(*) FROM edges')->fetchColumn()) - $before;
    }

    /** @param UnresolvedRow[] $rows */
    public function insertUnresolved(array $rows, int $fileId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO unresolved (file_id, line, kind, expression, receiver_hint, member, candidates) VALUES (?, ?, ?, ?, ?, ?, ?)',
        );
        foreach ($rows as $row) {
            $stmt->execute([$fileId, $row->line, $row->kind, $row->expression, $row->receiverHint, $row->member, $row->candidates === [] ? null : json_encode($row->candidates)]);
        }

        return count($rows);
    }

    /**
     * Hydrates a SymbolIndex from every class/function node NOT belonging to one of the given
     * file ids, without re-parsing anything - this is what makes an incremental build fast.
     *
     * @param  int[]  $excludeFileIds
     */
    public function hydrateIndex(SymbolIndex $index, array $excludeFileIds = []): void
    {
        $exclude = $excludeFileIds === [] ? '' : ' AND file_id NOT IN ('.implode(',', array_fill(0, count($excludeFileIds), '?')).')';
        // The PHP index only: a JavaScript class or function shares the node types, not the namespace.
        $exclude .= " AND NOT EXISTS (SELECT 1 FROM files WHERE files.id = nodes.file_id AND files.lang = 'js')";

        $classes = $this->pdo->prepare("SELECT key, name, file_id, line, meta FROM nodes WHERE type = 'class'{$exclude}");
        $classes->execute($excludeFileIds);
        $metaByKey = [];
        foreach ($classes->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode($row['meta'] ?? '{}', true) ?? [];
            $class = ClassMeta::fromMeta($row['name'], $meta, null, (int) $row['line']);
            $metaByKey[$row['key']] = $class;
        }

        if ($metaByKey !== []) {
            $methods = $this->pdo->prepare("SELECT key, name, meta FROM nodes WHERE type = 'method'{$exclude}");
            $methods->execute($excludeFileIds);
            foreach ($methods->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $classKey = substr($row['key'], 0, strrpos($row['key'], '::'));
                $classKey = str_replace('method:', 'class:', $classKey);
                if (isset($metaByKey[$classKey])) {
                    $meta = json_decode($row['meta'] ?? '{}', true) ?? [];
                    // What a method tells the user is not part of what resolving a call needs.
                    unset($meta['messages'], $meta['redirects']);
                    $metaByKey[$classKey]->addMethod($row['name'], $meta);
                }
            }
        }

        foreach ($metaByKey as $class) {
            $index->addClass($class);
        }

        $functions = $this->pdo->prepare("SELECT name, meta FROM nodes WHERE type = 'function'{$exclude}");
        $functions->execute($excludeFileIds);
        foreach ($functions->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode($row['meta'] ?? '{}', true) ?? [];
            $index->addFunction($row['name'], $meta['return'] ?? null);
        }
    }

    /**
     * The symbols (lowercase class FQCNs, plus each class's own implemented interfaces, plus
     * "function:name" for functions) declared by these files as currently stored - read this
     * before anything in this build overwrites their nodes, so it reflects what was true before
     * the change. Used with the fresh set from the new extraction to build the full set of symbols
     * that changed, which SqliteStore::filesDependingOn() then resolves to affected files.
     *
     * @param  int[]  $fileIds
     * @return string[]
     */
    public function declaredSymbolsForFiles(array $fileIds): array
    {
        $fileIds = array_values($fileIds);
        if ($fileIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($fileIds), '?'));
        $stmt = $this->pdo->prepare("SELECT type, name, meta FROM nodes WHERE file_id IN ({$placeholders}) AND type IN ('class', 'function')
            AND NOT EXISTS (SELECT 1 FROM files WHERE files.id = nodes.file_id AND files.lang = 'js')");
        $stmt->execute($fileIds);
        $symbols = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($row['type'] === 'function') {
                $symbols[] = 'function:'.strtolower($row['name']);

                continue;
            }
            $symbols[] = strtolower($row['name']);
            $meta = json_decode($row['meta'] ?? '{}', true) ?? [];
            foreach ($meta['interfaces'] ?? [] as $interface) {
                $symbols[] = strtolower($interface);
            }
        }

        return array_values(array_unique($symbols));
    }

    /**
     * Replaces the set of symbols this file's resolution depended on. Called once per file that
     * gets (re)resolved this build, changed or merely affected - a file with no dependencies left
     * (every reference resolved with zero index lookups, or the file has none) clears its rows.
     *
     * @param  string[]  $symbols
     */
    public function replaceSymbolDeps(int $fileId, array $symbols): void
    {
        $this->pdo->prepare('DELETE FROM symbol_deps WHERE file_id = ?')->execute([$fileId]);
        $symbols = array_values(array_unique($symbols));
        if ($symbols === []) {
            return;
        }
        $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO symbol_deps (file_id, symbol) VALUES (?, ?)');
        foreach ($symbols as $symbol) {
            $stmt->execute([$fileId, $symbol]);
        }
    }

    /**
     * Every stored file id whose resolution consulted at least one of these symbols - the files an
     * incremental build must re-resolve even though their own content did not change, because a
     * changed file added, removed or changed one of the symbols they depend on.
     *
     * @param  string[]  $symbols
     * @return int[]
     */
    public function filesDependingOn(array $symbols): array
    {
        $symbols = array_values(array_unique($symbols));
        if ($symbols === []) {
            return [];
        }
        $found = [];
        foreach (array_chunk($symbols, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT DISTINCT file_id FROM symbol_deps WHERE symbol IN ({$placeholders})");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $found[(int) $id] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * @param  int[]  $fileIds
     * @return array<int, array{path: string, lang: string, is_project: bool, hash: string}>
     */
    public function filesById(array $fileIds): array
    {
        $fileIds = array_values($fileIds);
        if ($fileIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($fileIds), '?'));
        $stmt = $this->pdo->prepare("SELECT id, path, lang, is_project, hash FROM files WHERE id IN ({$placeholders})");
        $stmt->execute($fileIds);
        $result = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['id']] = [
                'path' => $row['path'],
                'lang' => $row['lang'],
                'is_project' => (bool) $row['is_project'],
                'hash' => $row['hash'],
            ];
        }

        return $result;
    }

    /** @param string[] $warnings */
    public function recordBuild(string $startedAt, string $mode, int $filesSeen, int $filesChanged, int $filesAffected, int $nodes, int $edges, int $unresolved, array $warnings, ?string $commit): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO builds (started_at, finished_at, commit_hash, mode, files_seen, files_changed, files_affected, nodes, edges, unresolved, warnings)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $stmt->execute([$startedAt, gmdate('c'), $commit, $mode, $filesSeen, $filesChanged, $filesAffected, $nodes, $edges, $unresolved, $warnings === [] ? null : json_encode($warnings)]);
    }

    /** @return array<string,mixed>|null */
    public function lastBuild(): ?array
    {
        $stmt = $this->pdo->query('SELECT * FROM builds ORDER BY id DESC LIMIT 1');
        $row = $stmt !== false ? $stmt->fetch(\PDO::FETCH_ASSOC) : false;

        return $row === false ? null : $row;
    }

    /**
     * Called once from Query::envelope() for every answer with found: false - never for a query
     * whose result is merely an empty list. Purely local: this only ever writes to this project's
     * own graph.sqlite, exactly like every other write in this class.
     *
     * @param  array<string,mixed>  $args
     * @param  array<int, array{key: string, score: float}>  $suggestions
     */
    public function recordQueryMiss(string $tool, array $args, array $suggestions): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO query_misses (tool, args, suggestions, occurred_at) VALUES (?, ?, ?, ?)',
        );
        $stmt->execute([$tool, $args === [] ? null : json_encode($args), $suggestions === [] ? null : json_encode($suggestions), gmdate('c')]);
    }

    /** @return array<int,array{id:int,tool:string,args:?string,suggestions:?string,occurred_at:string}> */
    public function unexportedQueryMisses(): array
    {
        $stmt = $this->pdo->query('SELECT id, tool, args, suggestions, occurred_at FROM query_misses WHERE exported_at IS NULL ORDER BY id');

        return $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
    }

    /** @param  int[]  $ids */
    public function markQueryMissesExported(array $ids, string $exportedAt): void
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare("UPDATE query_misses SET exported_at = ? WHERE id IN ($placeholders)")
            ->execute([$exportedAt, ...$ids]);
    }

    /**
     * Called once per build (BuildRunner::run(), after $warnings is fully accumulated) with
     * whatever warnings that build produced - upserted by the warning text itself (the table's own
     * UNIQUE constraint), not appended, so a file that fails to parse/compile on every build from
     * now until someone fixes it stays one row, `last_seen_at` moving forward each time rather than
     * flooding the table. `first_seen_at`/`exported_at` are only ever set on the initial INSERT -
     * SQLite's own `excluded.*` only exists inside the ON CONFLICT clause, so those two columns
     * simply never appear in the UPDATE half.
     *
     * @param  string[]  $warnings
     */
    public function recordBuildWarnings(array $warnings): void
    {
        if ($warnings === []) {
            return;
        }
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(
            'INSERT INTO build_warnings (warning, first_seen_at, last_seen_at) VALUES (?, ?, ?)
             ON CONFLICT(warning) DO UPDATE SET last_seen_at = excluded.last_seen_at',
        );
        foreach (array_unique($warnings) as $warning) {
            $stmt->execute([$warning, $now, $now]);
        }
    }

    /**
     * Drops the warnings that stopped being true, so a file that was fixed (or deleted) does not
     * keep a row forever. A warning starts "path: message" for PHP and Blade files; anything else
     * (an LLM extraction failure) has no file to check and stays.
     *
     * A row goes when its file is no longer part of the project, or when the file was parsed again
     * in this build and did not produce the same warning. An unchanged file is not parsed again, so
     * a file that is still broken keeps its row through every incremental build.
     *
     * Exported or not, the row goes in the build that shows the fix. The one cost is a warning that
     * was fixed before anyone ran `mapin:warnings`: it is never exported, which is the point of
     * the export being about problems that are still there. Telling "fixed but not yet exported"
     * apart would need a column of its own, and it only matters if a compile failure was Mapin's
     * limitation and the author rewrote the template to get around it.
     *
     * A warning that starts "routes: " comes from reading the router, which every booted build
     * does in full: it goes as soon as a build that read the router no longer produces it. One
     * that starts "express: " comes from the Express routes, which every build puts together.
     *
     * @param  string[]  $current  warnings this build produced
     * @param  string[]  $discoveredPaths  every file this build saw
     * @param  string[]  $reparsedPaths  files parsed again in this build (changed and affected)
     * @param  bool  $routesRead  whether this build read the booted router
     * @return int rows removed
     */
    public function pruneResolvedBuildWarnings(array $current, array $discoveredPaths, array $reparsedPaths, bool $routesRead = false): int
    {
        $discovered = array_flip($discoveredPaths);
        $reparsed = array_flip($reparsedPaths);
        $stillTrue = array_flip($current);

        $stale = [];
        $rows = $this->pdo->query('SELECT id, warning FROM build_warnings');
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            if (str_starts_with((string) $row['warning'], 'routes: ')) {
                if ($routesRead && ! isset($stillTrue[$row['warning']])) {
                    $stale[] = (int) $row['id'];
                }

                continue;
            }
            // The Express routes step runs on every build, so its warnings are as current as it is.
            if (str_starts_with((string) $row['warning'], 'express: ')) {
                if (! isset($stillTrue[$row['warning']])) {
                    $stale[] = (int) $row['id'];
                }

                continue;
            }
            if (preg_match('/^([^:]+\.php): /', (string) $row['warning'], $m) !== 1) {
                continue;
            }
            $gone = ! isset($discovered[$m[1]]);
            $resolved = isset($reparsed[$m[1]]) && ! isset($stillTrue[$row['warning']]);
            if ($gone || $resolved) {
                $stale[] = (int) $row['id'];
            }
        }
        if ($stale === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($stale), '?'));
        $this->pdo->prepare("DELETE FROM build_warnings WHERE id IN ($placeholders)")->execute($stale);

        return count($stale);
    }

    /** @return array<int,array{id:int,warning:string,first_seen_at:string,last_seen_at:string,exported_at:?string}> */
    public function unexportedBuildWarnings(): array
    {
        $stmt = $this->pdo->query('SELECT id, warning, first_seen_at, last_seen_at, exported_at FROM build_warnings WHERE exported_at IS NULL ORDER BY id');

        return $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
    }

    /** @param  int[]  $ids */
    public function markBuildWarningsExported(array $ids, string $exportedAt): void
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->pdo->prepare("UPDATE build_warnings SET exported_at = ? WHERE id IN ($placeholders)")
            ->execute([$exportedAt, ...$ids]);
    }

    /**
     * Route and middleware nodes/edges are not owned by one file (routes come from the booted
     * router as a whole, SPEC.md 4), so incremental hash-diffing does not apply to them: every
     * booted build re-extracts the complete route table and this clears the previous one first,
     * rather than diffing which routes changed.
     *
     * Only the routes and middleware that are gone lose their node. The ones still registered keep
     * it, and its id: other files point at them (links_route from route(), requests from JS,
     * mentions from Markdown), and an incremental build does not resolve those files again. Deleting
     * every route node here, as this did until 2026-12-16, let the cascade take every one of those
     * edges on each incremental build.
     *
     * Only edges that leave a route are the router's to clear. A middleware can also be used from
     * code (a controller constructor, an authorization check), and that edge belongs to the file
     * it came from; so does a middleware node something still points at.
     *
     * @param  string[]  $currentKeys  route and middleware keys the router reports now
     */
    public function clearRouteData(array $currentKeys = []): void
    {
        // Express and declared routes (SPEC.md section 4.10) are not the router's: they have a step
        // of their own, and an `origin` that says so.
        $laravel = "type = 'route' AND (meta IS NULL OR json_extract(meta, '$.origin') IS NULL)";
        $this->pdo->exec(
            "DELETE FROM edges WHERE type IN ('routes_to', 'uses_middleware')
             AND from_id IN (SELECT id FROM nodes WHERE {$laravel})",
        );
        $current = array_flip($currentKeys);
        $stale = [];
        $rows = $this->pdo->query(
            "SELECT id, key FROM nodes WHERE ({$laravel})
             OR (type = 'middleware' AND NOT EXISTS (SELECT 1 FROM edges WHERE edges.to_id = nodes.id))",
        );
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_KEY_PAIR) : [] as $id => $key) {
            if (! isset($current[$key])) {
                $stale[] = (int) $id;
            }
        }
        foreach (array_chunk($stale, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("DELETE FROM nodes WHERE id IN ($placeholders)")->execute($chunk);
        }
    }

    /**
     * The Express and declared routes (SPEC.md section 4.10) are put together again on every build:
     * their edges go, and so do the ones that are not among `$currentKeys` any more. A route the
     * router also has (the same verb and path) is left to it.
     *
     * @param  string[]  $currentKeys
     */
    public function clearExpressRoutes(array $currentKeys): void
    {
        $express = "type = 'route' AND json_extract(meta, '$.origin') IS NOT NULL";
        $this->pdo->exec(
            "DELETE FROM edges WHERE type IN ('routes_to', 'uses_middleware')
             AND from_id IN (SELECT id FROM nodes WHERE {$express})",
        );
        $current = array_flip($currentKeys);
        $stale = [];
        $rows = $this->pdo->query("SELECT id, key FROM nodes WHERE {$express}");
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_KEY_PAIR) : [] as $id => $key) {
            if (! isset($current[$key])) {
                $stale[] = (int) $id;
            }
        }
        foreach (array_chunk($stale, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("DELETE FROM nodes WHERE id IN ($placeholders)")->execute($chunk);
        }
    }

    /**
     * What the Express routes step could not read (a path or a router only known at runtime, a
     * handler that is not a function of the graph), written again on every build.
     *
     * @param  array<string, list<UnresolvedRow>>  $rowsByPath
     * @return int rows written
     */
    public function replaceExpressUnresolved(array $rowsByPath): int
    {
        $this->pdo->exec("DELETE FROM unresolved WHERE receiver_hint = 'express' AND kind IN ('route_path', 'mounts', 'routes_to', 'registers', 'uses_middleware')");
        $count = 0;
        foreach ($rowsByPath as $path => $rows) {
            $count += $this->insertUnresolved($rows, $this->fileId((string) $path));
        }

        return $count;
    }

    /**
     * The functional layer (SPEC.md section 4.3) is derived from the whole stored graph, so it is
     * recomputed in full on every build and the previous one is cleared first. The edges go with
     * their nodes (ON DELETE CASCADE).
     */
    public function clearFunctionalData(): void
    {
        // The route-level access edges belong to routes, which survive the build, so they have to
        // go explicitly; screens and menu items take their own edges with them.
        $this->pdo->exec("DELETE FROM edges WHERE type IN ('requires_permission', 'belongs_to_module', 'requires_role')");
        // And so does the tree of declared permissions, written again from what the routes ask for.
        $this->pdo->exec("DELETE FROM edges WHERE type = 'child_of' AND from_id IN (SELECT id FROM nodes WHERE type = 'permission')");
        $this->pdo->exec("DELETE FROM nodes WHERE type IN ('screen', 'menu_item', 'field', 'action')");
    }

    /**
     * Modules, permissions and roles come from the code (file edges) as well as from the functional
     * layer; one that nothing points at any more is dropped here, after the layer has written.
     */
    public function deleteUnusedAccessNodes(): void
    {
        $this->pdo->exec(
            "DELETE FROM nodes WHERE type IN ('module', 'permission', 'role')
             AND id NOT IN (SELECT from_id FROM edges) AND id NOT IN (SELECT to_id FROM edges)",
        );
    }

    /** Same reasoning as clearRouteData(): the booted container's binding table is small and cheap to fully re-read every build. */
    public function clearBindingData(): void
    {
        $this->pdo->exec("DELETE FROM edges WHERE type = 'binds'");
    }

    /** @return array<string,string> route name => route node key, for every currently stored route that has one */
    public function routeKeysByName(): array
    {
        $stmt = $this->pdo->query("SELECT key, meta FROM nodes WHERE type = 'route'");
        $result = [];
        foreach ($stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $meta = json_decode($row['meta'] ?? '{}', true) ?? [];
            if (! empty($meta['name'])) {
                $result[$meta['name']] = $row['key'];
            }
        }

        return $result;
    }

    /**
     * What the functional layer (SPEC.md section 4.3) holds, and how much of the GET routes it
     * covers. "Covers" is measured, never assumed: a screen counts as in the menu only if a menu
     * item has an `opens` edge to it, and has a module or permission only if the edge exists.
     *
     * @return array<string,mixed>
     */
    public function functionalStats(): array
    {
        $count = fn (string $sql): int => (int) $this->pdo->query($sql)->fetchColumn();
        $nodes = [];
        foreach (['screen', 'menu_item', 'module', 'permission', 'role', 'field', 'action'] as $type) {
            $nodes[$type] = $count("SELECT COUNT(*) FROM nodes WHERE type = '{$type}'");
        }
        $edges = [];
        foreach (['served_by', 'displays', 'opens', 'child_of', 'belongs_to_module', 'requires_permission', 'requires_role', 'checks_permission', 'checks_role', 'defines_permission', 'has_field', 'has_action', 'submits_to'] as $type) {
            $edges[$type] = $count("SELECT COUNT(*) FROM edges WHERE type = '{$type}'");
        }
        // Access edges now start at routes as well as screens: only the screens' count here. A
        // requirement on `permission:(dynamic)` is a control Mapin saw and could not name, so it
        // does not count as "has a permission".
        $screensWith = fn (string $edgeType): int => $count(
            $edgeType === 'opens'
                ? "SELECT COUNT(DISTINCT e.to_id) FROM edges e WHERE e.type = 'opens'"
                : "SELECT COUNT(DISTINCT e.from_id) FROM edges e JOIN nodes s ON s.id = e.from_id AND s.type = 'screen' JOIN nodes t ON t.id = e.to_id WHERE e.type = '{$edgeType}' AND t.key != 'permission:(dynamic)'",
        );

        $report = $this->getMeta('functional_report');
        $access = $report !== null ? ((json_decode($report, true) ?? [])['access'] ?? null) : null;

        return [
            'access' => $access,
            'nodes' => $nodes,
            'edges' => $edges,
            'coverage' => [
                'get_routes' => $count("SELECT COUNT(*) FROM nodes WHERE type = 'route' AND EXISTS (SELECT 1 FROM json_each(nodes.meta, '\$.methods') WHERE value = 'GET')"),
                'screens' => $nodes['screen'],
                'screens_from_view' => $count("SELECT COUNT(*) FROM nodes WHERE type = 'screen' AND json_extract(meta, '\$.source') != 'menu'"),
                'screens_from_menu' => $count("SELECT COUNT(*) FROM nodes WHERE type = 'screen' AND json_extract(meta, '\$.source') = 'menu'"),
                'screens_in_menu' => $screensWith('opens'),
                'screens_with_module' => $screensWith('belongs_to_module'),
                'screens_with_permission' => $screensWith('requires_permission'),
                'screens_with_role' => $screensWith('requires_role'),
                'screens_with_fields' => $screensWith('has_field'),
                'screens_with_actions' => $screensWith('has_action'),
                'fields_with_label' => $count("SELECT COUNT(*) FROM nodes WHERE type = 'field' AND json_extract(meta, '\$.label') IS NOT NULL"),
                'fields_with_label_candidate_only' => $count("SELECT COUNT(*) FROM nodes WHERE type = 'field' AND json_extract(meta, '\$.label') IS NULL AND json_extract(meta, '\$.label_candidate') IS NOT NULL"),
                'actions_with_route' => $count("SELECT COUNT(DISTINCT from_id) FROM edges WHERE type = 'submits_to'"),
            ],
            'menu_unresolved' => $report !== null ? (int) ((json_decode($report, true) ?? [])['menu_unresolved'] ?? 0) : 0,
        ];
    }

    /** @return array<string,int> */
    public function counts(): array
    {
        return [
            'files' => (int) $this->pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(),
            'nodes' => (int) $this->pdo->query('SELECT COUNT(*) FROM nodes')->fetchColumn(),
            'edges' => (int) $this->pdo->query('SELECT COUNT(*) FROM edges')->fetchColumn(),
            'unresolved' => (int) $this->pdo->query('SELECT COUNT(*) FROM unresolved')->fetchColumn(),
        ];
    }

    /**
     * Edges and unresolved references that come from the project's own files, vendor code left out
     * (edges with no file, like routes read from the booted router, are the project's too). The
     * whole-graph ratio is dominated by the framework in a young app: a fresh skeleton has
     * little code of its own and nearly every call it makes lands in `vendor/`.
     *
     * @return array{edges: int, unresolved: int}
     */
    public function projectCounts(): array
    {
        $project = 'SELECT id FROM files WHERE is_project = 1';

        return [
            'edges' => (int) $this->pdo->query("SELECT COUNT(*) FROM edges WHERE file_id IS NULL OR file_id IN ({$project})")->fetchColumn(),
            'unresolved' => (int) $this->pdo->query("SELECT COUNT(*) FROM unresolved WHERE file_id IN ({$project})")->fetchColumn(),
        ];
    }

    /**
     * Docs-focused slice of counts(), for `mapin:docs` (SPEC.md section 9) to report on the
     * Markdown module specifically rather than the whole graph.
     *
     * @return array<string,int>
     */
    public function docsCounts(): array
    {
        $unresolvedStmt = $this->pdo->prepare("SELECT COUNT(*) FROM unresolved WHERE kind IN ('documents', 'links_doc')");
        $unresolvedStmt->execute();

        return [
            'docs' => (int) $this->pdo->query("SELECT COUNT(*) FROM nodes WHERE type = 'doc'")->fetchColumn(),
            'sections' => (int) $this->pdo->query("SELECT COUNT(*) FROM nodes WHERE type = 'section'")->fetchColumn(),
            'documents_edges' => (int) $this->pdo->query("SELECT COUNT(*) FROM edges WHERE type = 'documents'")->fetchColumn(),
            'links_doc_edges' => (int) $this->pdo->query("SELECT COUNT(*) FROM edges WHERE type = 'links_doc'")->fetchColumn(),
            'unresolved' => (int) $unresolvedStmt->fetchColumn(),
            // Always reported, whether or not --with-llm ran this particular invocation - a
            // standing view of how much semantic data the graph already carries from any past run.
            'concepts' => (int) $this->pdo->query("SELECT COUNT(*) FROM nodes WHERE type = 'concept'")->fetchColumn(),
            'mentions_edges' => (int) $this->pdo->query("SELECT COUNT(*) FROM edges WHERE type = 'mentions'")->fetchColumn(),
            'relates_concept_edges' => (int) $this->pdo->query("SELECT COUNT(*) FROM edges WHERE type = 'relates_concept'")->fetchColumn(),
        ];
    }

    /**
     * Ordering, not just filtering, has to know about an exact short-name hit - Query::find()'s own
     * exactMatches() can only rank what LIMIT lets through, and on a real application a common short
     * class name (e.g. "ServiceOrder") can share the `%name%` LIKE with a couple hundred other
     * nodes - other classes it's a substring of, their methods, their files, their routes, their
     * doc mentions. The old ORDER BY only ever compared the search term against the node's full
     * key ("class:App\Models\ServiceOrder" never equals "ServiceOrder"), which is a no-op for every
     * short-name search - the single most common way this method is actually called (SPEC.md
     * section 6.1: "FQCN or short class name") - so which 25 of 226 matches SQLite happened to
     * return, in whatever order rows physically sit in, decided whether exactMatches() ever got the
     * chance to see the real hit at all. Found 2026-09-08 from real usage: mapin:find "ServiceOrder"
     * reported not found while the exact node existed, confirmed by fetching the same 226-row match
     * set directly and finding the real node nowhere in the first 25.
     *
     * @return array<string,mixed>[]
     */
    public function findNodes(string $name, ?NodeType $type = null): array
    {
        $sql = 'SELECT nodes.*, files.path AS file_path FROM nodes LEFT JOIN files ON files.id = nodes.file_id
                WHERE (nodes.key = :exact OR nodes.name = :name OR nodes.key LIKE :like)';
        $params = ['exact' => $name, 'name' => $name, 'like' => '%'.$name.'%'];
        if ($type !== null) {
            $sql .= ' AND nodes.type = :type';
            $params['type'] = $type->value;
        }
        $sql .= ' ORDER BY (nodes.key = :exact2) DESC, (nodes.name = :name2) DESC, (nodes.name LIKE :suffix) DESC LIMIT 25';
        $params['exact2'] = $name;
        $params['name2'] = $name;
        // Same rule exactMatches() applies in PHP (the segment after the last backslash), mirrored
        // here in SQL so a genuine short-name hit survives the LIMIT instead of only being counted
        // if it happened to already be in the top 25 for some other reason.
        $params['suffix'] = '%\\'.$name;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Cap on how many rows one alias lookup returns. It bounds a pathological name (a middleware
     * alias used 400 times), not normal answers.
     */
    private const ALIAS_LIMIT = 100;

    /**
     * The other exact ways a developer names a node besides its key or its own `name` (SPEC.md
     * section 1.26): the lookups below are all equality or segment-aligned suffix tests, never a
     * LIKE, so what they return is something the search term genuinely identifies. Query::find()
     * labels every row with the rule that matched it.
     *
     * @param  array<string,string>  $params
     * @return array<string,mixed>[]
     */
    private function selectNodes(string $where, array $params, int $limit = self::ALIAS_LIMIT): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT nodes.*, files.path AS file_path FROM nodes LEFT JOIN files ON files.id = nodes.file_id
             WHERE '.$where.' ORDER BY nodes.key LIMIT '.$limit,
        );
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * `Class::method`, `Class@method` or `Namespace\Class::method`: the class half is a full FQCN
     * or any trailing run of whole namespace segments, the method half is the declared name.
     *
     * @return array<string,mixed>[]
     */
    public function findMethodsOfClass(string $class, string $method): array
    {
        $class = ltrim($class, '\\');

        return $this->selectNodes(
            "nodes.type = 'method' AND nodes.name = :method AND (nodes.key = :full OR substr(nodes.key, -length(:suffix)) = :suffix OR substr(nodes.key, -length(:js)) = :js)",
            ['method' => $method, 'full' => 'method:'.$class.'::'.$method, 'suffix' => '\\'.$class.'::'.$method, 'js' => '#'.$class.'::'.$method],
        );
    }

    /** @return array<string,mixed>[] */
    public function findRoutesNamed(string $routeName): array
    {
        return $this->selectNodes("nodes.type = 'route' AND json_extract(nodes.meta, '\$.name') = :name", ['name' => $routeName]);
    }

    /**
     * Every route whose URI is exactly `$uri`, whatever the HTTP method. Unlike findRoutesByUri()
     * this carries the file path joined in, because it feeds find()'s result rows.
     *
     * @return array<string,mixed>[]
     */
    public function findRoutesWithUri(string $uri): array
    {
        $tail = ' /'.ltrim($uri, '/');

        return $this->selectNodes("nodes.type = 'route' AND substr(nodes.key, -length(:tail)) = :tail", ['tail' => $tail]);
    }

    /**
     * `module.access` for `module.access:asistente_arqueo`, `module.access:auditoria_pos`, ...: the
     * alias is the part before the first colon, the rest are arguments the route passes it.
     *
     * @return array<string,mixed>[]
     */
    public function findMiddlewareByAlias(string $alias): array
    {
        return $this->selectNodes(
            "nodes.type = 'middleware' AND (nodes.name = :alias OR substr(nodes.name, 1, length(:alias) + 1) = :alias || ':')",
            ['alias' => $alias],
        );
    }

    /** @return array<string,mixed>[] classes whose FQCN ends with `\{$suffix}`, i.e. `$suffix` is a run of whole trailing segments */
    public function findClassesByNamespaceSuffix(string $suffix): array
    {
        return $this->selectNodes(
            "nodes.type = 'class' AND substr(nodes.name, -length(:suffix)) = :suffix",
            ['suffix' => '\\'.ltrim($suffix, '\\')],
        );
    }

    /**
     * Every class that declares a literal `$signature` (an Artisan command). The command name is
     * the first word of that string, which a JSON path alone cannot compare, so NameAliases does
     * the last step. Uncapped: the framework alone ships more commands than ALIAS_LIMIT.
     *
     * @return array<string,mixed>[]
     */
    public function findClassesDeclaringSignature(): array
    {
        return $this->selectNodes("nodes.type = 'class' AND json_extract(nodes.meta, '\$.signature') IS NOT NULL", [], 100000);
    }

    /** @return array<string,mixed>|null */
    public function findNodeByKey(string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM nodes WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>[] edges pointing at this node, with the caller node's key/name joined in */
    public function callersOf(string $key, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT edges.*, callers.key AS from_key, callers.name AS from_name, callers.type AS from_type, callers.meta AS from_meta
             FROM edges JOIN nodes callers ON callers.id = edges.from_id
             JOIN nodes targets ON targets.id = edges.to_id
             WHERE targets.key = ? ORDER BY edges.confidence DESC LIMIT ?',
        );
        $stmt->bindValue(1, $key, \PDO::PARAM_STR);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>[] edges this node points at, with the target node's key/name joined in */
    public function calleesOf(string $key, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT edges.*, targets.key AS to_key, targets.name AS to_name, targets.type AS to_type
             FROM edges JOIN nodes sources ON sources.id = edges.from_id
             JOIN nodes targets ON targets.id = edges.to_id
             WHERE sources.key = ? ORDER BY edges.confidence DESC LIMIT ?',
        );
        $stmt->bindValue(1, $key, \PDO::PARAM_STR);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>[] */
    public function unresolvedRows(?string $file, ?string $member, int $limit): array
    {
        $sql = 'SELECT unresolved.*, files.path AS file_path FROM unresolved
                LEFT JOIN files ON files.id = unresolved.file_id WHERE 1=1';
        $params = [];
        if ($file !== null) {
            $sql .= ' AND files.path LIKE ?';
            $params[] = '%'.$file.'%';
        }
        if ($member !== null) {
            $sql .= ' AND unresolved.member = ?';
            $params[] = $member;
        }
        $sql .= ' ORDER BY unresolved.id DESC LIMIT ?';
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            $stmt->bindValue($i + 1, $value, \PDO::PARAM_STR);
        }
        $stmt->bindValue(count($params) + 1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function findRouteByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM nodes WHERE type = 'route' AND json_extract(meta, '$.name') = ? LIMIT 1");
        $stmt->execute([$name]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Every route node whose URI matches, regardless of HTTP method - a route key embeds the
     * method (`route:GET /admin/orders`), but a bare URI mentioned in prose does not specify one,
     * so more than one match here is a genuine ambiguity, not a bug.
     *
     * @return array<string,mixed>[]
     */
    public function findRoutesByUri(string $uri): array
    {
        if (self::startsLikeUrlAuthority($uri)) {
            return [];
        }
        $uri = '/'.ltrim($uri, '/');
        $stmt = $this->pdo->prepare("SELECT * FROM nodes WHERE type = 'route' AND key LIKE 'route:% ' || ? ESCAPE '\\'");
        $stmt->execute([str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $uri)]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * `//` is never a path of this application: alone it is a code comment quoted in prose, and
     * followed by a name it is the host part of a URL (`http://login.example`, `//cdn.example/x`).
     * Trimming it to `/` turned both into the home route.
     */
    public static function startsLikeUrlAuthority(string $text): bool
    {
        return str_starts_with($text, '//');
    }

    /** @return array<string,mixed>[] every `doc` node with its file path joined in - LlmConceptExtractor's own entry point into what Markdown files exist to re-read. */
    public function docNodes(): array
    {
        $stmt = $this->pdo->query(
            "SELECT nodes.*, files.path AS file_path FROM nodes JOIN files ON files.id = nodes.file_id WHERE nodes.type = 'doc'",
        );

        return $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
    }

    /**
     * Merges into an existing node's stored meta rather than replacing it - unlike upsertNodes(),
     * which always overwrites a node's whole meta column. LlmConceptExtractor uses this to stamp a
     * section's `llm_hash` onto the exact same node MarkdownExtractor already wrote `anchor`/`level`
     * into, without a second write ever being able to clobber the first regardless of which ran more
     * recently.
     *
     * @param  array<string,mixed>  $meta
     */
    public function mergeNodeMeta(int $nodeId, array $meta): void
    {
        $stmt = $this->pdo->prepare('SELECT meta FROM nodes WHERE id = ?');
        $stmt->execute([$nodeId]);
        $current = json_decode((string) ($stmt->fetchColumn() ?: '{}'), true) ?? [];
        $merged = [...$current, ...$meta];
        $this->pdo->prepare('UPDATE nodes SET meta = ? WHERE id = ?')->execute([json_encode($merged), $nodeId]);
    }

    /**
     * Deletes the `mentions`/`relates_concept` edges a specific section previously produced, keyed
     * by (file_id, line) - the section's own heading line, the same attribution MarkdownExtractor
     * already uses to scope `documents`/`links_doc` edges to one section. Called before regenerating
     * a section whose content hash changed, so a stale concept link never survives next to a fresh one.
     */
    public function clearSectionConceptEdges(int $fileId, int $line): void
    {
        $this->pdo->prepare("DELETE FROM edges WHERE file_id = ? AND line = ? AND type IN ('mentions', 'relates_concept')")
            ->execute([$fileId, $line]);
    }

    /**
     * The generic key-value `meta` table (SPEC.md section 5), used so far only for
     * `schema_version` (Schema::install()) - CommunityDetector's own build-level summary (SPEC.md
     * section 8: "a summary... is written to meta") is not naturally a per-node fact the way
     * `nodes.meta.community` is, so it belongs here instead of on any single node.
     */
    public function setMeta(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute([$key, $value]);
    }

    public function getMeta(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM meta WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * Strips `community` out of every node's meta that currently has one, before CommunityDetector
     * writes a fresh run's assignments - without this, a node that no longer qualifies for the
     * projection (structurally ineligible, deleted, or simply excluded by a corrected projection
     * rule) keeps whatever community an earlier run gave it forever, since mergeNodeMeta() only
     * ever adds or updates a key, never removes one nothing in the new run touches.
     */
    public function clearCommunityMeta(): void
    {
        $stmt = $this->pdo->query("SELECT id, meta FROM nodes WHERE json_extract(meta, '$.community') IS NOT NULL");
        $rows = $stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        $update = $this->pdo->prepare('UPDATE nodes SET meta = ? WHERE id = ?');
        foreach ($rows as $row) {
            $meta = json_decode((string) $row['meta'], true) ?? [];
            unset($meta['community']);
            $update->execute([$meta === [] ? null : json_encode($meta), $row['id']]);
        }
    }

    /** @return array<int,string> node id => community key, for every node CommunityDetector has assigned one to */
    public function communityMembership(): array
    {
        $stmt = $this->pdo->query("SELECT id, json_extract(meta, '$.community') AS community FROM nodes WHERE json_extract(meta, '$.community') IS NOT NULL");
        $result = [];
        foreach ($stmt !== false ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $result[(int) $row['id']] = (string) $row['community'];
        }

        return $result;
    }

    /**
     * @param  int[]  $ids
     * @return array<int, array<string,mixed>> keyed by node id
     */
    public function nodesByIds(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $result = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare("SELECT * FROM nodes WHERE id IN ({$placeholders})");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $result[(int) $row['id']] = $row;
            }
        }

        return $result;
    }
}
