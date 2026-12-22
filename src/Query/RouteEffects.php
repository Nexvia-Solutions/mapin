<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Functional\Surface\Text;
use Mapin\Functional\Translation\Translations;
use Mapin\Store\SqliteStore;

/**
 * What happens when a route runs (SPEC.md section 4.8), read from the stored graph: the models and
 * tables it writes, the events and jobs it dispatches and the listeners and observers they wake,
 * the mails and notifications it builds, the outbound HTTP calls, where it redirects and the
 * messages the user reads after it. It is what a "what happens when you save" section is written
 * from.
 *
 * It walks `calls` edges from the route's handler, `depth` hops into project methods (confidence
 * 0.8 or more, the same bar as the access analysis), plus the sync listeners of the events it
 * dispatches and the observers of the models it writes. Every effect carries the conditions it was
 * reached under: those of each call on the way and its own, outermost first (ControlFlow). No
 * condition means it runs whenever the route does, as far as a static reading can tell: an early
 * `return`, an exception thrown before it, or a loop over nothing is not seen.
 *
 * It reads the graph and never the code, so it needs a graph built with this version (the `when`
 * edge meta, `members`, a table write's real `op`, and the method facts).
 */
final class RouteEffects
{
    /** A callee is only followed at or above this confidence (SPEC.md 3.3), the access analysis's bar. */
    public const MIN_CONFIDENCE = 0.8;

    /** Eloquent and query-builder methods that write. */
    public const WRITES = [
        'create', 'createmany', 'createquietly', 'forcecreate', 'save', 'savequietly', 'saveorfail', 'savemany', 'push',
        'update', 'updatequietly', 'updateorfail', 'updateorcreate', 'firstorcreate', 'upsert', 'insert', 'insertgetid', 'insertorignore',
        'delete', 'deletequietly', 'deleteorfail', 'destroy', 'forcedelete', 'forcedestroy', 'restore', 'restorequietly',
        'increment', 'decrement', 'incrementquietly', 'decrementquietly', 'incrementeach', 'decrementeach', 'touch', 'truncate',
        'attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot',
        'associate', 'dissociate',
    ];

    /** Writes on the rows that join two models, not on either of them. */
    private const PIVOT_WRITES = ['attach', 'detach', 'sync', 'syncwithoutdetaching', 'syncwithpivotvalues', 'toggle', 'updateexistingpivot'];

    /** The most conditions an effect shows, outermost first; `when_more` says how many were left out. */
    private const MAX_CONDITIONS = 4;

    /** What a write makes the model fire, for its observers. A write on a query builder fires nothing. */
    private const EVENTS = [
        'create' => ['creating', 'created', 'saving', 'saved'],
        'update' => ['updating', 'updated', 'saving', 'saved'],
        'save' => ['creating', 'created', 'updating', 'updated', 'saving', 'saved'],
        'delete' => ['deleting', 'deleted'],
        'restore' => ['restoring', 'restored'],
    ];

    /** Methods that start a query: a write after one of them on the same line is a mass write. */
    private const QUERY_STARTS = ['where', 'wherein', 'wherenotin', 'wherekey', 'wherenull', 'wherenotnull', 'wherehas', 'query', 'withtrashed', 'onlytrashed', 'wherebetween', 'wheredate', 'orwhere'];

    private const HTTP_CLIENTS = [
        'Illuminate\Support\Facades\Http' => 'Http',
        'Illuminate\Http\Client\Factory' => 'Http',
        'Illuminate\Http\Client\PendingRequest' => 'Http',
        'GuzzleHttp\Client' => 'Guzzle',
        'GuzzleHttp\ClientInterface' => 'Guzzle',
    ];

    private const HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'send', 'request', 'getasync', 'postasync', 'requestasync', 'sendasync', 'pool'];

    private const MAILABLE = 'Illuminate\Mail\Mailable';

    private const NOTIFICATION = 'Illuminate\Notifications\Notification';

    private const SHOULD_QUEUE = 'Illuminate\Contracts\Queue\ShouldQueue';

    private readonly \PDO $pdo;

    private \PDOStatement $out;

    private \PDOStatement $node;

    private \PDOStatement $byKey;

    private \PDOStatement $listeners;

    private \PDOStatement $observers;

    private \PDOStatement $relationMethod;

    /** @var array<string, array<string,mixed>|null> class key => its meta */
    private array $classMeta = [];

    /** @var array<string, bool> class key => whether it is a model */
    private array $models = [];

    /** How many calls away from the handler the walk is: the `depth` of what it finds now. */
    private int $hop = 0;

    public function __construct(SqliteStore $store, private readonly int $depth = 3, private readonly ?Translations $translations = null)
    {
        $this->pdo = $store->pdo();
        $this->out = $this->pdo->prepare(
            "SELECT e.type, e.line, e.confidence, e.meta, t.id AS to_id, t.key AS to_key, t.type AS to_type, f.path
             FROM edges e JOIN nodes t ON t.id = e.to_id LEFT JOIN files f ON f.id = e.file_id
             WHERE e.from_id = ? AND e.type IN ('calls', 'instantiates', 'touches_table', 'dispatches', 'links_route')
             ORDER BY e.line, e.type, t.key",
        );
        $this->node = $this->pdo->prepare('SELECT id, key, type, name, meta FROM nodes WHERE id = ?');
        $this->byKey = $this->pdo->prepare('SELECT id, key, type, name, meta FROM nodes WHERE key = ?');
        $this->listeners = $this->pdo->prepare("SELECT f.key FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'listens' AND e.to_id = ? ORDER BY f.key");
        $this->observers = $this->pdo->prepare("SELECT f.key FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'observes' AND e.to_id = ? ORDER BY f.key");
        $this->relationMethod = $this->pdo->prepare(
            "SELECT t.key, t.meta FROM edges e JOIN nodes t ON t.id = e.to_id
             WHERE e.from_id = ? AND e.line = ? AND e.type = 'calls' AND t.type = 'method' AND json_extract(t.meta, '$.return') LIKE 'relation<%'",
        );
    }

    /**
     * The effects of one route, or null when the key is not a route of the graph.
     *
     * @return array<string,mixed>|null
     */
    public function forRoute(string $routeKey): ?array
    {
        $route = $this->fetch($this->byKey, $routeKey);
        if ($route === null || $route['type'] !== 'route') {
            return null;
        }
        $handler = $this->pdo->prepare("SELECT t.id, t.key FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'routes_to' AND e.from_id = ? AND t.type = 'method'");
        $handler->execute([(int) $route['id']]);
        $start = $handler->fetch(\PDO::FETCH_ASSOC) ?: null;
        $meta = json_decode((string) ($route['meta'] ?? '{}'), true) ?? [];

        $effects = $start === null ? $this->empty() : $this->walk((int) $start['id'], (string) $start['key']);

        return [
            'route' => $routeKey,
            'methods' => array_values((array) ($meta['methods'] ?? [])),
            'name' => $meta['name'] ?? null,
            'handler' => $start['key'] ?? null,
            'depth' => $this->depth,
            ...$effects,
        ];
    }

    /** @return array<string,mixed> */
    private function empty(): array
    {
        return ['reached' => 0, 'writes' => [], 'tables' => [], 'events' => [], 'jobs' => [], 'observers' => [], 'mails' => [], 'notifications' => [], 'http' => [], 'redirects' => [], 'messages' => []];
    }

    /** @return array<string,mixed> */
    private function walk(int $startId, string $startKey): array
    {
        /** @var array<string, array<string, array<string,mixed>>> $found kind => group key => effect */
        $found = [];
        $seen = [$startId => true];
        $frontier = [[$startId, $startKey, []]];
        for ($hop = 0; $hop <= $this->depth && $frontier !== []; $hop++) {
            $this->hop = $hop;
            $next = [];
            foreach ($frontier as [$id, $key, $path]) {
                $this->facts($id, $key, $path, $found);
                $edges = $this->edgesOf($id);
                foreach ($this->outbound($key, $edges, $path) as [$group, $effect]) {
                    $this->keep($found, 'http', $group, $effect);
                }
                foreach ($edges as $edge) {
                    $when = [...$path, ...$edge['when']];
                    foreach ($this->effectsOf($id, $key, $edge, $when) as [$kind, $group, $effect]) {
                        $this->keep($found, $kind, $group, $effect);
                        // A sync listener runs now, and an observer of a model written one by one too: follow
                        // them, one hop further like a call.
                        foreach ($hop < $this->depth ? ($effect['follow'] ?? []) : [] as $method) {
                            $target = $this->fetch($this->byKey, $method);
                            if ($target !== null && ! isset($seen[(int) $target['id']])) {
                                $seen[(int) $target['id']] = true;
                                $next[] = [(int) $target['id'], $method, $when];
                            }
                        }
                    }
                    if ($hop < $this->depth && $edge['type'] === 'calls' && $edge['to_type'] === 'method'
                        && ($edge['confidence'] ?? 0) >= self::MIN_CONFIDENCE && ! isset($seen[$edge['to_id']])) {
                        $seen[$edge['to_id']] = true;
                        $next[] = [$edge['to_id'], $edge['to_key'], $when];
                    }
                }
            }
            $frontier = $next;
        }

        $out = ['reached' => count($seen)];
        foreach (['writes', 'tables', 'events', 'jobs', 'observers', 'mails', 'notifications', 'http', 'redirects', 'messages'] as $kind) {
            $list = array_values($found[$kind] ?? []);
            // What always runs first, then what runs under fewer conditions, then what is closer to the
            // handler; the order the walk found them in breaks a tie (the sort is stable).
            usort($list, static fn (array $a, array $b): int => [count($a['when']), $a['depth']] <=> [count($b['when']), $b['depth']]);
            $list = array_values(array_map(static function (array $e): array {
                unset($e['follow']);
                if (count($e['when']) > self::MAX_CONDITIONS) {
                    $e['when_more'] = count($e['when']) - self::MAX_CONDITIONS;
                    $e['when'] = array_slice($e['when'], 0, self::MAX_CONDITIONS);
                }

                return $e;
            }, $list));
            $out[$kind] = $list;
        }

        return $out;
    }

    /**
     * @param  array<int, array{kind: string, cond: string}>  $path
     * @param  array<string, array<string, array<string,mixed>>>  $found
     */
    private function facts(int $id, string $key, array $path, array &$found): void
    {
        $node = $this->fetch($this->node, $id);
        $meta = json_decode((string) ($node['meta'] ?? '{}'), true) ?? [];
        foreach ((array) ($meta['messages'] ?? []) as $message) {
            $when = [...$path, ...($message['when'] ?? [])];
            $text = $this->translated($message);
            $effect = array_filter([
                'kind' => $message['kind'],
                'text' => $text,
                'source' => $text === null ? ($message['source'] ?? null) : null,
                'status' => $message['status'] ?? null,
                'text_i18n' => $message['text_i18n'] ?? null,
                'in' => $key,
                'line' => $message['line'] ?? null,
            ], static fn ($v): bool => $v !== null);
            $this->keep($found, 'messages', $message['kind']."\0".($text ?? $message['source'] ?? ''), [...$effect, 'when' => $when]);
        }
        foreach ((array) ($meta['redirects'] ?? []) as $redirect) {
            $when = [...$path, ...($redirect['when'] ?? [])];
            $this->keep($found, 'redirects', (string) $redirect['to'], ['to' => (string) $redirect['to'], 'in' => $key, 'line' => $redirect['line'] ?? null, 'when' => $when]);
        }
    }

    /**
     * @param  array<string,mixed>  $edge
     * @param  array<int, array{kind: string, cond: string}>  $when
     * @return array<int, array{0: string, 1: string, 2: array<string,mixed>}> kind, group key, effect
     */
    private function effectsOf(int $fromId, string $fromKey, array $edge, array $when): array
    {
        $meta = $edge['meta'];
        $at = ['in' => $fromKey, 'line' => $edge['line'], 'when' => $when];
        $target = $edge['to_key'];
        $class = $this->classOf($target);

        if ($edge['type'] === 'touches_table') {
            $op = (string) ($meta['op'] ?? 'query');

            return in_array(strtolower($op), ['query', 'create', 'table', 'drop', 'rename'], true) ? [] : [['tables', substr($target, 6)."\0".strtolower($op), ['table' => substr($target, 6), 'op' => $op, ...$at]]];
        }
        if ($edge['type'] === 'dispatches') {
            return $this->dispatched($target, $at);
        }
        if ($edge['type'] === 'links_route') {
            return ($meta['redirect'] ?? false) ? [['redirects', $target, ['to' => $target, ...$at]]] : [];
        }
        if ($edge['type'] === 'instantiates' && $class !== null) {
            if ($this->extendsClass($class, self::MAILABLE)) {
                return [['mails', $class, ['class' => $class, ...$at]]];
            }
            if ($this->extendsClass($class, self::NOTIFICATION)) {
                return [['notifications', $class, ['class' => $class, ...$at]]];
            }

            return [];
        }
        // A Closure made out of a method (`$order->update(...)`) writes nothing where it is made.
        if ($edge['type'] !== 'calls' || $class === null || ($meta['callable'] ?? false)) {
            return [];
        }

        $members = $this->members($meta);
        if (! $this->isModel($class)) {
            return [];
        }

        $writes = array_values(array_filter($members, static fn (string $m): bool => in_array(strtolower($m), self::WRITES, true)));
        if ($writes === []) {
            return [];
        }
        $on = is_string($meta['on'] ?? null) ? $meta['on'] : null;
        $mass = $on === 'builder' || array_intersect(array_map('strtolower', $members), self::QUERY_STARTS) !== [];
        $relation = null;
        if ($on !== null && str_starts_with($on, 'relation:')) {
            $relation = $this->relationAt($fromId, (int) $edge['line']);
        }

        $found = [];
        foreach ($writes as $write) {
            $op = $write;
            $model = $class;
            $through = null;
            $pivot = in_array(strtolower($write), self::PIVOT_WRITES, true);
            if ($relation !== null) {
                $through = $relation['owner'].'::'.$relation['method'];
                if ($pivot) {
                    // A pivot write changes the rows that join the two models, not the related one.
                    $model = $relation['owner'];
                }
            }
            $effect = array_filter([
                'model' => $model,
                'op' => $op,
                'relation' => $through,
                'pivot' => $pivot && $relation !== null ? true : null,
                'mass' => $mass ? true : null,
                ...$at,
            ], static fn ($v): bool => $v !== null);
            $effect['when'] = $at['when'];
            // A write on a query builder, or on a pivot, wakes no observer of the model.
            $observers = $mass || $pivot ? [] : $this->observersOf($model, $write);
            $effect['follow'] = [];
            foreach ($observers as $observer => $methods) {
                foreach ($methods as $method) {
                    $effect['follow'][] = 'method:'.$observer.'::'.$method;
                }
            }
            $found[] = ['writes', $model."\0".strtolower($op)."\0".($through ?? ''), $effect];
            foreach ($observers as $observer => $methods) {
                $found[] = ['observers', $observer."\0".$model, ['observer' => $observer, 'model' => $model, 'methods' => $methods, ...$at]];
            }
        }

        return $found;
    }

    /**
     * One outbound HTTP call per line that calls an HTTP client: `Http::withToken()->post()` is one
     * call, whatever part of the chain the graph could type. The verb is the first one named on the
     * line, or null when none is.
     *
     * @param  array<int, array<string,mixed>>  $edges
     * @param  array<int, array{kind: string, cond: string}>  $path
     * @return array<int, array{0: string, 1: array<string,mixed>}>
     */
    private function outbound(string $fromKey, array $edges, array $path): array
    {
        $byLine = [];
        foreach ($edges as $edge) {
            $class = $edge['type'] === 'calls' ? $this->classOf($edge['to_key']) : null;
            $client = $class !== null ? (self::HTTP_CLIENTS[$class] ?? null) : null;
            if ($client === null || ($edge['meta']['callable'] ?? false)) {
                continue;
            }
            $line = (int) $edge['line'];
            $byLine[$line] ??= ['client' => $client, 'method' => null, 'when' => $edge['when']];
            foreach ($this->members($edge['meta']) as $member) {
                if ($byLine[$line]['method'] === null && in_array(strtolower($member), self::HTTP_VERBS, true)) {
                    $byLine[$line]['method'] = strtoupper($member);
                }
            }
        }
        $found = [];
        foreach ($byLine as $line => $call) {
            $effect = array_filter(['client' => $call['client'], 'method' => $call['method'], 'in' => $fromKey, 'line' => $line], static fn ($v): bool => $v !== null);
            $found[] = [$call['client']."\0".($call['method'] ?? ''), [...$effect, 'when' => [...$path, ...$call['when']]]];
        }

        return $found;
    }

    /**
     * Every member named on an edge's line (`members`), or its one `member`.
     *
     * @param  array<string,mixed>  $meta
     * @return string[]
     */
    private function members(array $meta): array
    {
        return array_map('strval', (array) ($meta['members'] ?? (isset($meta['member']) ? [$meta['member']] : [])));
    }

    /**
     * An event with its listeners (a sync one is followed, a queued one only listed), or a job.
     *
     * @param  array<string,mixed>  $at
     * @return array<int, array{0: string, 1: string, 2: array<string,mixed>}>
     */
    private function dispatched(string $target, array $at): array
    {
        $class = $this->classOf($target);
        if ($class === null) {
            return [];
        }
        $node = $this->fetch($this->byKey, $target);
        $listeners = [];
        $follow = [];
        if ($node !== null) {
            $this->listeners->execute([(int) $node['id']]);
            foreach ($this->listeners->fetchAll(\PDO::FETCH_COLUMN) as $listenerKey) {
                $listener = (string) $this->classOf((string) $listenerKey);
                $queued = $this->implementsInterface($listener, self::SHOULD_QUEUE);
                $listeners[] = ['class' => $listener, ...($queued ? ['queued' => true] : [])];
                if (! $queued) {
                    $follow[] = 'method:'.$listener.'::handle';
                }
            }
        }
        if ($listeners === [] && $this->implementsInterface($class, self::SHOULD_QUEUE)) {
            return [['jobs', $class, ['job' => $class, 'queued' => true, ...$at]]];
        }
        if ($listeners === [] && $this->usesTrait($class, 'Illuminate\Foundation\Bus\Dispatchable') && ! $this->usesTrait($class, 'Illuminate\Foundation\Events\Dispatchable')) {
            return [['jobs', $class, ['job' => $class, ...$at]]];
        }

        return [['events', $class, ['event' => $class, 'listeners' => $listeners, ...$at, 'follow' => $follow]]];
    }

    /**
     * The observers of a model and the methods of each that a write wakes.
     *
     * @return array<string, string[]> observer class => its methods that run
     */
    private function observersOf(string $model, string $write): array
    {
        $events = $this->eventsOf($write);
        if ($events === []) {
            return [];
        }
        $node = $this->fetch($this->byKey, 'class:'.$model);
        if ($node === null) {
            return [];
        }
        $this->observers->execute([(int) $node['id']]);
        $found = [];
        foreach ($this->observers->fetchAll(\PDO::FETCH_COLUMN) as $observerKey) {
            $observer = (string) $this->classOf((string) $observerKey);
            $methods = array_values(array_filter($events, fn (string $event): bool => $this->fetch($this->byKey, 'method:'.$observer.'::'.$event) !== null));
            if ($methods !== []) {
                $found[$observer] = $methods;
            }
        }

        return $found;
    }

    /** @return string[] */
    private function eventsOf(string $write): array
    {
        $write = strtolower($write);

        return match (true) {
            in_array($write, ['create', 'createmany', 'forcecreate', 'firstorcreate'], true) => self::EVENTS['create'],
            in_array($write, ['update', 'updateorfail', 'increment', 'decrement', 'touch'], true) => self::EVENTS['update'],
            in_array($write, ['save', 'saveorfail', 'savemany', 'push', 'updateorcreate'], true) => self::EVENTS['save'],
            in_array($write, ['delete', 'deleteorfail', 'destroy', 'forcedelete', 'forcedestroy'], true) => self::EVENTS['delete'],
            $write === 'restore' => self::EVENTS['restore'],
            default => [],
        };
    }

    /**
     * The relation a write on line `$line` goes through: the call on that line to a relation
     * method of a model (`$order->items()->create()`).
     *
     * @return array{owner: string, method: string}|null
     */
    private function relationAt(int $fromId, int $line): ?array
    {
        $this->relationMethod->execute([$fromId, $line]);
        $row = $this->relationMethod->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || ! preg_match('/^method:(.+)::([^:]+)$/', (string) $row['key'], $m)) {
            return null;
        }

        return ['owner' => $m[1], 'method' => $m[2]];
    }

    /**
     * Keeps one effect per group: the one reached under the fewest conditions (BFS order breaks a
     * tie), with how many places reach it.
     *
     * @param  array<string, array<string, array<string,mixed>>>  $found
     * @param  array<string,mixed>  $effect
     */
    private function keep(array &$found, string $kind, string $group, array $effect): void
    {
        $effect['depth'] = $this->hop;
        $existing = $found[$kind][$group] ?? null;
        if ($existing === null) {
            $found[$kind][$group] = [...$effect, 'places' => 1];

            return;
        }
        $places = $existing['places'] + 1;
        if (count($effect['when']) < count($existing['when'])) {
            $found[$kind][$group] = [...$effect, 'places' => $places];
        } else {
            $found[$kind][$group]['places'] = $places;
        }
    }

    /**
     * Every edge out of a node, with its meta decoded and its conditions.
     *
     * @return array<int, array<string,mixed>>
     */
    private function edgesOf(int $id): array
    {
        $this->out->execute([$id]);
        $edges = [];
        foreach ($this->out->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $edges[] = [
                'type' => $row['type'],
                'line' => $row['line'] !== null ? (int) $row['line'] : null,
                'confidence' => $row['confidence'] !== null ? (float) $row['confidence'] : null,
                'meta' => $meta,
                'when' => array_values((array) ($meta['when'] ?? [])),
                'to_id' => (int) $row['to_id'],
                'to_key' => (string) $row['to_key'],
                'to_type' => (string) $row['to_type'],
            ];
        }

        return $edges;
    }

    /** The class a key names: a class itself, a method's class, or an external one. */
    private function classOf(string $key): ?string
    {
        if (preg_match('/^(?:class|external):(.+)$/', $key, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^method:(.+)::[^:]+$/', $key, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function isModel(string $class): bool
    {
        if (! isset($this->models[$class])) {
            $node = $this->fetch($this->byKey, 'class:'.$class);
            $mapped = false;
            if ($node !== null) {
                $q = $this->pdo->prepare("SELECT 1 FROM edges WHERE type = 'maps_table' AND from_id = ? LIMIT 1");
                $q->execute([(int) $node['id']]);
                $mapped = $q->fetchColumn() !== false;
            }
            $this->models[$class] = $mapped;
        }

        return $this->models[$class];
    }

    /** @return array<string,mixed>|null */
    private function metaOf(string $class): ?array
    {
        if (! array_key_exists($class, $this->classMeta)) {
            $node = $this->fetch($this->byKey, 'class:'.$class);
            $this->classMeta[$class] = $node === null ? null : (json_decode((string) ($node['meta'] ?? '{}'), true) ?? []);
        }

        return $this->classMeta[$class];
    }

    private function extendsClass(string $class, string $ancestor, int $depth = 0): bool
    {
        if (strcasecmp($class, $ancestor) === 0) {
            return true;
        }
        $parent = $depth < 12 ? ($this->metaOf($class)['parent'] ?? null) : null;

        return is_string($parent) && $this->extendsClass($parent, $ancestor, $depth + 1);
    }

    private function implementsInterface(string $class, string $interface, int $depth = 0): bool
    {
        $meta = $depth < 12 ? $this->metaOf($class) : null;
        if ($meta === null) {
            return false;
        }
        foreach ((array) ($meta['interfaces'] ?? []) as $declared) {
            if (strcasecmp((string) $declared, $interface) === 0 || $this->implementsInterface((string) $declared, $interface, $depth + 1)) {
                return true;
            }
        }
        $parent = $meta['parent'] ?? null;

        return is_string($parent) && $this->implementsInterface($parent, $interface, $depth + 1);
    }

    private function usesTrait(string $class, string $trait, int $depth = 0): bool
    {
        $meta = $depth < 12 ? $this->metaOf($class) : null;
        if ($meta === null) {
            return false;
        }
        foreach ((array) ($meta['traits'] ?? []) as $used) {
            if (strcasecmp((string) $used, $trait) === 0) {
                return true;
            }
        }
        $parent = $meta['parent'] ?? null;

        return is_string($parent) && $this->usesTrait($parent, $trait, $depth + 1);
    }

    /** @param array<string,mixed> $message */
    private function translated(array $message): ?string
    {
        $template = $message['text_i18n'] ?? null;
        if ($this->translations !== null && is_string($template)) {
            $translations = $this->translations;

            return Text::renderTemplate($template, static fn (string $key): ?string => $translations->get($key));
        }

        return isset($message['text']) ? (string) $message['text'] : null;
    }

    /** @return array<string,mixed>|null */
    private function fetch(\PDOStatement $statement, int|string $value): ?array
    {
        $statement->execute([$value]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}
