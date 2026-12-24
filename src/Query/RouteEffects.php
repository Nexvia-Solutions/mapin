<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Functional\Surface\Text;
use Mapin\Functional\Translation\Translations;
use Mapin\Resolve\ControlFlow;
use Mapin\Resolve\EloquentWrites;
use Mapin\Store\SqliteStore;

/**
 * What happens when a route runs (SPEC.md section 4.8), read from the stored graph: the models and
 * tables it writes, the events and jobs it dispatches and the listeners and observers they wake,
 * the mails and notifications it builds, the outbound HTTP calls, where it redirects and the
 * messages the user reads after it. It is what a "what happens when you save" section is written
 * from.
 *
 * It walks `calls` edges from the route's handler, `depth` hops into project methods (confidence
 * MIN_CONFIDENCE or more: a call on a model a relation or a query returns is followed, one only an
 * interface or a unique member name types is not), plus the sync listeners of the events it
 * dispatches and, for a write that fires the model's events (EloquentWrites), the model's observers,
 * its hooks (`static::created(...)`, only the lines of the hook) and the events of its
 * `$dispatchesEvents`. What it could not follow is said in `limits`: a hook, observer or listener
 * reached again from inside itself (a cycle, followed once), and what the depth left out. Every
 * effect carries the conditions it was reached under: those of each call on the way and its own,
 * outermost first, including what an earlier `if` or `abort_if()` that leaves says (ControlFlow),
 * and `when_more` (branches) and `when_more_guards` (guards) when some were left out, on an edge or
 * here. No condition means it runs whenever
 * the route does, as far as a static reading can tell: an exception thrown before it by a method it
 * calls, or a loop over nothing, is not seen.
 *
 * It reads the graph and never the code, so it needs a graph built with this version (the `when`
 * edge meta, `members`, a table write's real `op`, and the method facts).
 */
final class RouteEffects
{
    /**
     * A callee is only followed at or above this confidence (SPEC.md 3.3; mapin.effects.min_confidence).
     * 0.7 takes in a call on a model that a relation or a query returns, or on a variable assigned
     * from one (`$account = Account::where(...)->first(); $account->close()`), and one a
     * docblock types: a model's hooks and most of the writes a handler starts go this way. It leaves
     * out a call only an interface (0.6) or a unique member name (0.4) types. The access analysis
     * keeps 0.8.
     */
    public const MIN_CONFIDENCE = 0.7;

    /**
     * How many calls away from the handler it looks by default (mapin.effects.depth). 5 reaches what
     * the hooks of a write and the services they call write, at about the same time per route as 3.
     */
    public const DEPTH = 5;

    /** Eloquent and query-builder methods that write (EloquentWrites::WRITES). */
    public const WRITES = EloquentWrites::WRITES;

    /**
     * The most conditions an effect shows, outermost first; `when_more` says how many branches and
     * `when_more_guards` how many guards were left out, here and on the edges on the way. Guards go
     * first; a branch only when there are more than ControlFlow::MAX_BRANCHES, the innermost first.
     */
    private const MAX_CONDITIONS = 4;

    /** For a trace: the most ways from the handler one effect is listed by, past that a limit `ways`. */
    private const WAYS = 20;

    /**
     * Methods that start a query: in a graph built before `via` (EloquentWrites), a write after one
     * of them on the same line is read as a mass write.
     */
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

    private \PDOStatement $hooks;

    private \PDOStatement $modelEvents;

    /**
     * What the walk could not follow, said once each: a hook, observer or listener reached again from
     * inside itself (`cycle`), and what the depth left out (`depth`).
     *
     * @var array<string, array<string,mixed>>
     */
    private array $limits = [];

    private \PDOStatement $relationMethod;

    private \PDOStatement $mappedTable;

    /** @var array<string, array<string,mixed>|null> class key => its meta */
    private array $classMeta = [];

    /** @var array<string, bool> class key => whether it is a model */
    private array $models = [];

    /** How many calls away from the handler the walk is: the `depth` of what it finds now. */
    private int $hop = 0;

    /** The confidence a call needs for the walk to go into it (MIN_CONFIDENCE). */
    private readonly float $minConfidence;

    /**
     * @param  float|null  $minConfidence  null reads mapin.effects.min_confidence (MIN_CONFIDENCE)
     * @param  bool  $trace  for Journey: each effect also says what ran it (`by`: handler, hook, observer or
     *                       listener), the hook, observer or listener that did (`trigger`) and the methods on
     *                       the way (`trail`); a write, a message and a redirect are kept once per place they
     *                       are written instead of once per model or text, so none hides another
     */
    public function __construct(SqliteStore $store, private readonly int $depth = self::DEPTH, private readonly ?Translations $translations = null, ?float $minConfidence = null, private readonly bool $trace = false)
    {
        $this->minConfidence = $minConfidence ?? (function_exists('config') ? (float) config('mapin.effects.min_confidence', self::MIN_CONFIDENCE) : self::MIN_CONFIDENCE);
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
        $this->observers = $this->pdo->prepare("SELECT f.key FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'observes' AND e.to_id = ? AND f.type = 'class' ORDER BY f.key");
        $this->hooks = $this->pdo->prepare(
            "SELECT f.id AS from_id, f.key AS from_key, e.line, e.meta FROM edges e JOIN nodes f ON f.id = e.from_id
             WHERE e.type = 'hooks' AND e.to_id = ? ORDER BY e.line, f.key",
        );
        $this->modelEvents = $this->pdo->prepare("SELECT t.key, e.meta FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'dispatches' AND e.from_id = ? ORDER BY t.key");
        $this->mappedTable = $this->pdo->prepare(
            "SELECT t.name FROM edges e JOIN nodes c ON c.id = e.from_id JOIN nodes t ON t.id = e.to_id WHERE e.type = 'maps_table' AND c.key = ? LIMIT 1",
        );
        $this->relationMethod = $this->pdo->prepare(
            "SELECT t.key, t.meta FROM edges e JOIN nodes t ON t.id = e.to_id
             WHERE e.from_id = ? AND e.line = ? AND e.type = 'calls' AND t.type = 'method' AND json_extract(t.meta, '$.return') LIKE 'relation<%'",
        );
    }

    /**
     * The conditions of one effect as a line of text, for mapin:effects and mapin:skeleton: what
     * `when` keeps, joined, and what it left out. With nothing kept and nothing left out it runs
     * always; with nothing kept and only guards left out it runs after those checks, which is not
     * always (the skeleton's on_save keeps only the branches and counts every guard).
     *
     * @param  array<string,mixed>  $effect
     */
    public static function describeWhen(array $effect): string
    {
        $kept = implode(' > ', array_map(static fn (array $c): string => $c['kind'].' '.$c['cond'], $effect['when'] ?? []));
        $branches = (int) ($effect['when_more'] ?? 0);
        $guards = (int) ($effect['when_more_guards'] ?? 0);
        if ($kept === '' && $branches === 0) {
            return $guards === 0 ? 'always' : "after {$guards} ".($guards === 1 ? 'check' : 'checks');
        }
        $more = array_filter([
            $branches > 0 ? "+{$branches} ".($branches === 1 ? 'branch' : 'branches') : null,
            $guards > 0 ? "+{$guards} ".($guards === 1 ? 'check' : 'checks') : null,
        ]);

        return trim($kept.($more !== [] ? ' ('.implode(', ', $more).' not shown)' : ''));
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
        return ['reached' => 0, 'writes' => [], 'tables' => [], 'events' => [], 'jobs' => [], 'observers' => [], 'hooks' => [], 'mails' => [], 'notifications' => [], 'http' => [], 'redirects' => [], 'messages' => [], 'limits' => []];
    }

    /** @return array<string,mixed> */
    private function walk(int $startId, string $startKey): array
    {
        /** @var array<string, array<string, array<string,mixed>>> $found kind => group key => effect */
        $found = [];
        $this->limits = [];
        $cut = [];
        // What the writes read in each method run (hooks, observers, listeners), by what was
        // followed: a method by its id, a hook by its method and lines, like $seen.
        $fires = [];
        // What has been followed: a method by its id, a hook by its method and lines.
        $seen = [(string) $startId => true];
        // A method to read, the conditions on the way to it, the lines it is limited to (a hook's),
        // what led to it (to tell a cycle from a second way in), and how many conditions the edges on
        // the way left out, and how many of those were guards.
        // ... and, for a trace, what ran it: the handler's own calls, or a hook, observer or listener.
        $frontier = [[$startId, $startKey, [], null, [(string) $startId => true], [0, 0], ['by' => 'handler', 'trigger' => null, 'trail' => [$startKey]]]];
        // For a trace: every way into a method or a hook the walk goes into (the first, and those it
        // skips because it was read already), and what the first way had gathered when it got there.
        $ways = [];
        $entered = [];
        for ($hop = 0; $hop <= $this->depth && $frontier !== []; $hop++) {
            $this->hop = $hop;
            $next = [];
            foreach ($frontier as [$id, $key, $path, $lines, $chain, $hidden, $origin]) {
                $ident = $key.($lines !== null ? '@'.$lines[0].'-'.$lines[1] : '');
                $this->facts($id, $key, $path, $hidden, $found, $lines, $origin);
                $edges = $this->edgesOf($id);
                if ($lines !== null) {
                    $edges = array_values(array_filter($edges, static fn (array $e): bool => $e['line'] !== null && $e['line'] >= $lines[0] && $e['line'] <= $lines[1]));
                }
                foreach ($this->outbound($key, $edges, $path, $hidden) as [$group, $effect]) {
                    $this->keep($found, 'http', $group, $effect);
                }
                foreach ($edges as $edge) {
                    $when = [...$path, ...$edge['when']];
                    $more = [$hidden[0] + $edge['more'], $hidden[1] + $edge['more_guards']];
                    foreach ($this->effectsOf($id, $key, $edge, $when, $more, $origin) as [$kind, $group, $effect]) {
                        // For a trace, what is woken from two places is two effects, each with its conditions.
                        $this->keep($found, $kind, $group.(in_array($kind, ['writes', 'redirects'], true) ? '' : $this->place($key, $edge['line'])), $effect);
                        // A sync listener runs now, and so do the observers and hooks of a model written one by
                        // one: follow them, one hop further like a call.
                        foreach ($effect['follow'] ?? [] as $target) {
                            $node = $this->fetch($this->byKey, $target['key']);
                            if ($node === null) {
                                continue;
                            }
                            $at = (string) $node['id'].($target['lines'] !== null ? '@'.$target['lines'][0].'-'.$target['lines'][1] : '');
                            $fires[(string) $id.($lines !== null ? '@'.$lines[0].'-'.$lines[1] : '')][$at] = $target['what'];
                            $to = $target['key'].($target['lines'] !== null ? '@'.$target['lines'][0].'-'.$target['lines'][1] : '');
                            if ($this->trace && ! isset($chain[$at]) && ($hop < $this->depth || isset($seen[$at]))) {
                                $ways[$to][] = ['from' => $ident, 'to' => $to, 'line' => $edge['line'], 'when' => $when, 'more' => $more, 'follow' => $target['what']];
                                $entered[$to] ??= [count($when), $more];
                            }
                            if (isset($chain[$at])) {
                                $this->limit('cycle', $target['what'], ['in' => $key, 'line' => $edge['line']]);
                            } elseif (isset($seen[$at])) {
                                continue;
                            } elseif ($hop >= $this->depth) {
                                $this->limit('depth', $target['what']);
                            } else {
                                $seen[$at] = true;
                                $by = strstr($target['what'], ' ', true);
                                $next[] = [(int) $node['id'], $target['key'], $when, $target['lines'], [...$chain, $at => true], $more,
                                    ['by' => $by === false ? 'handler' : $by, 'trigger' => $target['what'], 'trail' => [...$origin['trail'], $to]]];
                            }
                        }
                    }
                    if ($this->trace && $edge['type'] === 'calls' && $edge['to_type'] === 'method' && $this->followed($edge)
                        && ! isset($chain[(string) $edge['to_id']]) && ($hop < $this->depth || isset($seen[(string) $edge['to_id']]))) {
                        $ways[$edge['to_key']][] = ['from' => $ident, 'to' => $edge['to_key'], 'line' => $edge['line'], 'when' => $when, 'more' => $more, 'follow' => null];
                        $entered[$edge['to_key']] ??= [count($when), $more];
                    }
                    if ($edge['type'] === 'calls' && $edge['to_type'] === 'method' && $this->followed($edge)
                        && isset($seen[(string) $edge['to_id']])) {
                        // Read already, by another way: what its own writes run may be on this way,
                        // a cycle that closes through it (a hook that calls back the method that
                        // saves). Only its own writes: not those of the methods it calls.
                        foreach ($fires[(string) $edge['to_id']] ?? [] as $at => $what) {
                            if (isset($chain[$at])) {
                                $this->limit('cycle', $what, ['in' => $key, 'line' => $edge['line']]);
                            }
                        }
                    } elseif ($edge['type'] === 'calls' && $edge['to_type'] === 'method' && $this->followed($edge)) {
                        if ($hop >= $this->depth) {
                            $cut[$edge['to_id']] = true;
                        } else {
                            $seen[(string) $edge['to_id']] = true;
                            $next[] = [$edge['to_id'], $edge['to_key'], $when, null, [...$chain, (string) $edge['to_id'] => true], $more,
                                [...$origin, 'trail' => [...$origin['trail'], $edge['to_key']]]];
                        }
                    }
                }
            }
            $frontier = $next;
        }
        if ($cut !== []) {
            $this->limits['depth'] = [...($this->limits['depth'] ?? ['kind' => 'depth', 'depth' => $this->depth]), 'calls_not_followed' => count($cut)];
        }

        $out = ['reached' => count($seen)];
        foreach (['writes', 'tables', 'events', 'jobs', 'observers', 'hooks', 'mails', 'notifications', 'http', 'redirects', 'messages'] as $kind) {
            $list = array_values($found[$kind] ?? []);
            if ($this->trace && ! in_array($kind, ['http', 'redirects', 'messages'], true)) {
                $list = array_merge(...array_map(fn (array $e): array => $this->everyWay($e, $startKey, $ways, $entered), $list ?: [[]]));
                $list = array_values(array_filter($list));
            }
            // What runs on fewer branches first, then what is closer to the handler, then what passed
            // fewer checks on the way (rank()); the order the walk found them in breaks a tie (the sort
            // is stable).
            usort($list, static fn (array $a, array $b): int => self::rank($a) <=> self::rank($b));
            $list = array_values(array_map(static function (array $e): array {
                [$e['when'], $branches, $guards] = ControlFlow::fit($e['when'], self::MAX_CONDITIONS, 'outer');
                $more = ['when_more' => $branches + $e['more'], 'when_more_guards' => $guards + $e['more_guards']];
                unset($e['follow'], $e['more'], $e['more_guards']);

                return [...$e, ...array_filter($more)];
            }, $list));
            $out[$kind] = $list;
        }
        $out['limits'] = array_values($this->limits);

        return $out;
    }

    /**
     * How an effect ranks among the others of its kind, fewer first: the conditions that are no guard
     * (the branch, case, catch or loop it is on), then how many calls away from the handler it is,
     * then the guards (checks it passed on the way). Those an edge left out count by what they were;
     * `quiet` is no condition on whether it runs.
     *
     * @param  array<string,mixed>  $effect
     * @return array{0: int, 1: int, 2: int}
     */
    private static function rank(array $effect): array
    {
        $guards = (int) $effect['more_guards'];
        $branches = (int) $effect['more'];
        foreach ($effect['when'] as $condition) {
            if ($condition['kind'] === 'quiet') {
                continue;
            }
            ($condition['guard'] ?? false) ? $guards++ : $branches++;
        }

        return [$branches, (int) $effect['depth'], $guards];
    }

    /**
     * What the walk reached through a method or a hook it went into by more than one way (a service
     * the handler calls from two places, a helper called twice) is one row per way from the handler,
     * up to WAYS: each with the conditions of its own way and those inside, the methods on it, what
     * ran it (the last hook, observer or listener on the way), `own`, the conditions inside what ran
     * it (all of them, before they are cut to MAX_CONDITIONS), and `from`, the calls on it that the
     * other ways do not share (a call into a method more than one way reaches). Past WAYS it is a
     * limit `ways`. Writes, and what they wake; not the ways out (redirects and messages), which are
     * the handler's.
     *
     * @param  array<string,mixed>  $effect
     * @param  array<string, array<int, array{from: string, to: string, line: ?int, when: array<int, array<string,mixed>>, more: array{0: int, 1: int}, follow: ?string}>>  $ways
     * @param  array<string, array{0: int, 1: array{0: int, 1: int}}>  $entered
     * @return array<int, array<string,mixed>>
     */
    private function everyWay(array $effect, string $startKey, array $ways, array $entered): array
    {
        if ($effect === []) {
            return [];
        }
        $trail = (array) ($effect['trail'] ?? []);
        $forked = false;
        foreach (array_slice($trail, 1) as $node) {
            $forked = $forked || count($ways[$node] ?? []) > 1;
        }
        if (! $forked) {
            return [$effect];
        }
        $paths = $this->pathsTo((string) end($trail), $startKey, $ways, [], self::WAYS + 1);
        if ($paths === []) {
            return [$effect];
        }
        if (count($paths) > self::WAYS) {
            $paths = array_slice($paths, 0, self::WAYS);
            $this->limit('ways', (string) ($effect['in'] ?? ''), ['line' => $effect['line'] ?? null, 'shown' => self::WAYS]);
        }
        [$count, [$branches, $guards]] = $entered[(string) end($trail)] ?? [0, [0, 0]];
        $inner = array_slice($effect['when'], $count);
        $rows = [];
        foreach ($paths as $path) {
            $when = [];
            $more = [0, 0];
            $from = [];
            $by = null;
            $own = 0;
            foreach ($path as $way) {
                [$at, $before] = $entered[$way['from']] ?? [0, [0, 0]];
                $when = [...$when, ...array_slice($way['when'], $at)];
                $more = [$more[0] + $way['more'][0] - $before[0], $more[1] + $way['more'][1] - $before[1]];
                if (count($ways[$way['to']] ?? []) > 1) {
                    $from[] = $way['from'].':'.$way['line'];
                }
                if ($way['follow'] !== null) {
                    $by = $way['follow'];
                    $own = count($when);
                }
            }
            $row = [
                ...$effect,
                'when' => [...$when, ...$inner],
                'more' => $more[0] + $effect['more'] - $branches,
                'more_guards' => $more[1] + $effect['more_guards'] - $guards,
                'trail' => [$startKey, ...array_column($path, 'to')],
                'from' => $from,
                'own' => $by !== null ? array_slice([...$when, ...$inner], $own) : [],
                'by' => $by !== null ? (strstr($by, ' ', true) ?: 'handler') : 'handler',
                'trigger' => $by,
                'depth' => count($path),
            ];
            if ($by === null) {
                unset($row['trigger']);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Every way from the handler to a method or hook, as the list of calls (and hooks woken) on it,
     * the handler's first; `max` at most.
     *
     * @param  array<string, array<int, array<string,mixed>>>  $ways
     * @param  array<string, true>  $visited
     * @return array<int, array<int, array<string,mixed>>>
     */
    private function pathsTo(string $node, string $startKey, array $ways, array $visited, int $max): array
    {
        if ($node === $startKey) {
            return [[]];
        }
        $paths = [];
        foreach ($ways[$node] ?? [] as $way) {
            if (isset($visited[$way['from']])) {
                continue;
            }
            foreach ($this->pathsTo($way['from'], $startKey, $ways, [...$visited, $node => true], $max - count($paths)) as $path) {
                $paths[] = [...$path, $way];
                if (count($paths) >= $max) {
                    return $paths;
                }
            }
        }

        return $paths;
    }

    /**
     * What a trace adds to an effect: what ran it and the methods on the way. Nothing without one.
     *
     * @param  array{by: string, trigger: ?string, trail: string[]}  $origin
     * @return array<string,mixed>
     */
    private function traced(array $origin): array
    {
        return $this->trace ? array_filter($origin, static fn ($v): bool => $v !== null) : [];
    }

    /** What a trace adds to a group key, so each place is kept apart. Nothing without one. */
    private function place(string $in, ?int $line): string
    {
        return $this->trace ? "\0".$in.':'.($line ?? '') : '';
    }

    /** @param  array<string,mixed>  $edge  whether the walk goes into the method a call reaches */
    private function followed(array $edge): bool
    {
        return ($edge['confidence'] ?? 0) >= $this->minConfidence;
    }

    /**
     * Notes what the walk did not follow, once per kind and thing: a `cycle` (a hook, observer or
     * listener reached again from inside itself, which runs again in the application and is read
     * once here) or the `depth` (what is one hop past the last one).
     *
     * @param  array<string,mixed>  $where
     */
    private function limit(string $kind, string $what, array $where = []): void
    {
        if ($kind === 'depth') {
            $this->limits['depth'] ??= ['kind' => 'depth', 'depth' => $this->depth];
            $this->limits['depth']['not_followed'][] = $what;
            $this->limits['depth']['not_followed'] = array_values(array_unique($this->limits['depth']['not_followed']));

            return;
        }
        // A cycle once per place it closes: the same hook can come back by more than one way.
        $this->limits[$kind."\0".$what."\0".implode("\0", $where)] ??= ['kind' => $kind, 'what' => $what, ...$where];
    }

    /**
     * @param  array<int, array{kind: string, cond: string}>  $path
     * @param  array{0: int, 1: int}  $hidden  branches and guards the edges on the way left out
     * @param  array<string, array<string, array<string,mixed>>>  $found
     * @param  array{0: int, 1: int}|null  $lines  only what is written on these lines (a hook)
     * @param  array{by: string, trigger: ?string, trail: string[]}  $origin  what ran this method
     */
    private function facts(int $id, string $key, array $path, array $hidden, array &$found, ?array $lines, array $origin): void
    {
        $more = static fn (array $fact): array => ['more' => $hidden[0] + (int) ($fact['when_more'] ?? 0), 'more_guards' => $hidden[1] + (int) ($fact['when_more_guards'] ?? 0)];
        $node = $this->fetch($this->node, $id);
        $meta = json_decode((string) ($node['meta'] ?? '{}'), true) ?? [];
        $inside = static fn (array $fact): bool => $lines === null || (isset($fact['line']) && $fact['line'] >= $lines[0] && $fact['line'] <= $lines[1]);
        foreach (array_filter((array) ($meta['messages'] ?? []), $inside) as $message) {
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
            $this->keep($found, 'messages', $message['kind']."\0".($text ?? $message['source'] ?? '').$this->place($key, $message['line'] ?? null), [...$effect, 'when' => $when, ...$more($message), ...$this->traced($origin)]);
        }
        foreach (array_filter((array) ($meta['redirects'] ?? []), $inside) as $redirect) {
            $when = [...$path, ...($redirect['when'] ?? [])];
            $this->keep($found, 'redirects', (string) $redirect['to'].$this->place($key, $redirect['line'] ?? null), ['to' => (string) $redirect['to'], 'in' => $key, 'line' => $redirect['line'] ?? null, 'when' => $when, ...$more($redirect), ...$this->traced($origin)]);
        }
    }

    /**
     * @param  array<string,mixed>  $edge
     * @param  array<int, array{kind: string, cond: string}>  $when
     * @param  array{0: int, 1: int}  $more  branches and guards the edges on the way and this one left out
     * @param  array{by: string, trigger: ?string, trail: string[]}  $origin  what ran the method the edge is in
     * @return array<int, array{0: string, 1: string, 2: array<string,mixed>}> kind, group key, effect
     */
    private function effectsOf(int $fromId, string $fromKey, array $edge, array $when, array $more, array $origin): array
    {
        $meta = $edge['meta'];
        $at = ['in' => $fromKey, 'line' => $edge['line'], 'when' => $when, 'more' => $more[0], 'more_guards' => $more[1], ...$this->traced($origin)];
        $target = $edge['to_key'];
        $class = $this->classOf($target);

        if ($edge['type'] === 'touches_table') {
            $op = (string) ($meta['op'] ?? 'query');

            if (in_array(strtolower($op), ['query', 'create', 'table', 'drop', 'rename'], true)) {
                return [];
            }
            $table = substr($target, 6);
            // A table on a named connection is another table than the default one of that name.
            $connection = is_string($meta['connection'] ?? null) ? $meta['connection'] : null;

            return [['tables', $table."\0".strtolower($op)."\0".($connection ?? (isset($meta['connection_unknown']) ? '?' : '')), array_filter([
                'table' => $table,
                'op' => $op,
                'connection' => $connection,
                'connection_unknown' => isset($meta['connection_unknown']) ? true : null,
                'columns' => isset($meta['columns']) && $meta['columns'] !== [] ? array_values((array) $meta['columns']) : null,
                'columns_unknown' => isset($meta['columns_unknown']) ? true : null,
            ], static fn ($v): bool => $v !== null) + $at]];
        }
        if ($edge['type'] === 'dispatches') {
            return $this->dispatched($target, $at);
        }
        if ($edge['type'] === 'links_route') {
            return ($meta['redirect'] ?? false) ? [['redirects', $target.$this->place($fromKey, $edge['line']), ['to' => $target, ...$at]]] : [];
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

        $writes = array_values(array_filter($members, static fn (string $m): bool => EloquentWrites::isWrite($m)));
        if ($writes === []) {
            return [];
        }
        $on = is_string($meta['on'] ?? null) ? $meta['on'] : null;
        $via = (array) ($meta['via'] ?? []);
        $columns = (array) ($meta['columns'] ?? []);
        $pivotColumns = (array) ($meta['pivot_columns'] ?? []);
        $pivotUnknown = (array) ($meta['pivot_columns_unknown'] ?? []);
        // A graph built before `via` only knows the line: a query start on it, or a builder receiver.
        $lineIsQuery = $on === 'builder' || array_intersect(array_map('strtolower', $members), self::QUERY_STARTS) !== [];
        $quiet = in_array('quiet', array_column($when, 'kind'), true);
        $relation = null;
        if ($on !== null && str_starts_with($on, 'relation:')) {
            $relation = $this->relationAt($fromId, (int) $edge['line']);
        }

        $found = [];
        foreach ($writes as $write) {
            // A collection has no write of its own: `push()` adds an item to it (Laravel's Collection),
            // and no other write method exists on one.
            if (($via[$write] ?? null) === EloquentWrites::VIA_COLLECTION) {
                continue;
            }
            $model = $class;
            $through = null;
            $pivot = EloquentWrites::isPivot($write);
            $mass = isset($via[$write]) ? EloquentWrites::throughQuery($write, (string) $via[$write]) : $lineIsQuery;
            if ($relation !== null) {
                $through = $relation['owner'].'::'.$relation['method'];
                if ($pivot) {
                    // A pivot write changes the rows that join the two models, not the related one.
                    $model = $relation['owner'];
                }
            }
            // A write through a query, on a pivot, quiet or inside withoutEvents() fires no model event.
            $events = $mass || $pivot || $quiet ? [] : EloquentWrites::events($write);
            $effect = array_filter([
                'model' => $model,
                'op' => $write,
                'relation' => $through,
                'pivot' => $pivot && $relation !== null ? true : null,
                'mass' => $mass ? true : null,
                'quiet' => ! $mass && ! $pivot && $events === [] && ($quiet || str_ends_with(strtolower($write), 'quietly')) ? true : null,
                'columns' => isset($columns[$write]) && $columns[$write] !== [] ? array_values((array) $columns[$write]) : null,
                // The rows that join the two models: their table, the other model and the columns named.
                ...($pivot && $relation !== null && $relation['pivot'] !== null ? [
                    'related' => $class,
                    ...$this->pivotTable($relation['pivot']),
                    'pivot_columns' => isset($pivotColumns[$write]) && $pivotColumns[$write] !== [] ? array_values((array) $pivotColumns[$write]) : null,
                    'pivot_columns_unknown' => isset($pivotUnknown[$write]) ? true : null,
                ] : []),
                ...$at,
            ], static fn ($v): bool => $v !== null);
            $effect['when'] = $at['when'];
            $effect['more'] = $at['more'];
            $effect['more_guards'] = $at['more_guards'];
            $effect['follow'] = [];
            $observers = $events === [] ? [] : $this->observersOf($model, $events);
            foreach ($observers as $observer => $methods) {
                foreach ($methods as $method) {
                    $effect['follow'][] = ['key' => 'method:'.$observer.'::'.$method, 'lines' => null, 'what' => 'observer '.$observer.'::'.$method];
                }
            }
            $hooks = $events === [] ? [] : $this->hooksOf($model, $events);
            foreach ($hooks as $hook) {
                $effect['follow'][] = ['key' => $hook['in'], 'lines' => $hook['until'] !== null ? [$hook['line'], $hook['until']] : null,
                    'what' => 'hook '.$model.' '.$hook['event'].' ('.$hook['in'].':'.$hook['line'].')'];
            }
            // A write through a query and a quiet one fire nothing, the same write on the model fires
            // its events: each is a group of its own, so the place kept for one cannot hide the other.
            $fires = $mass ? 'query' : (($effect['quiet'] ?? false) ? 'quiet' : '');
            $found[] = ['writes', $model."\0".strtolower($write)."\0".($through ?? '')."\0".$fires.$this->place($fromKey, $edge['line']), $effect];
            foreach ($observers as $observer => $methods) {
                $found[] = ['observers', $observer."\0".$model, ['observer' => $observer, 'model' => $model, 'methods' => $methods, ...$at]];
            }
            foreach ($hooks as $hook) {
                $found[] = ['hooks', $hook['in']."\0".$hook['line'], ['model' => $model, 'event' => $hook['event'], 'hook' => $hook['in'], 'hook_line' => $hook['line'], ...$at]];
            }
            foreach ($events === [] ? [] : $this->modelEventsOf($model, $events) as $event) {
                foreach ($this->dispatched($event, $at) as $dispatched) {
                    $found[] = $dispatched;
                }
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
     * @param  array{0: int, 1: int}  $hidden  branches and guards the edges on the way left out
     * @return array<int, array{0: string, 1: array<string,mixed>}>
     */
    private function outbound(string $fromKey, array $edges, array $path, array $hidden): array
    {
        $byLine = [];
        foreach ($edges as $edge) {
            $class = $edge['type'] === 'calls' ? $this->classOf($edge['to_key']) : null;
            $client = $class !== null ? (self::HTTP_CLIENTS[$class] ?? null) : null;
            if ($client === null || ($edge['meta']['callable'] ?? false)) {
                continue;
            }
            $line = (int) $edge['line'];
            $byLine[$line] ??= ['client' => $client, 'method' => null, 'when' => $edge['when'], 'more' => $edge['more'], 'more_guards' => $edge['more_guards']];
            foreach ($this->members($edge['meta']) as $member) {
                if ($byLine[$line]['method'] === null && in_array(strtolower($member), self::HTTP_VERBS, true)) {
                    $byLine[$line]['method'] = strtoupper($member);
                }
            }
        }
        $found = [];
        foreach ($byLine as $line => $call) {
            $effect = array_filter(['client' => $call['client'], 'method' => $call['method'], 'in' => $fromKey, 'line' => $line], static fn ($v): bool => $v !== null);
            $found[] = [$call['client']."\0".($call['method'] ?? ''), [...$effect, 'when' => [...$path, ...$call['when']], 'more' => $hidden[0] + $call['more'], 'more_guards' => $hidden[1] + $call['more_guards']]];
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
                    $follow[] = ['key' => 'method:'.$listener.'::handle', 'lines' => null, 'what' => 'listener '.$listener.'::handle'];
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
     * The observers of a model and the methods of each that these events wake. An observer
     * registered by name (`Order::observe(...)`, in a provider) is that class's only: a parent's is
     * not woken by its children's writes. One a parent registers with `static::observe()` in its
     * boot, or with `#[ObservedBy]`, does reach its children in Laravel; the graph does not keep
     * either apart, so it is not followed for a child (a limit, SPEC.md section 4.8).
     *
     * @param  string[]  $events
     * @return array<string, string[]> observer class => its methods that run
     */
    private function observersOf(string $model, array $events): array
    {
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

    /**
     * The hooks these events run for a model: those registered for the model itself, those its
     * traits register (`bootSoftStamps()`), and those a parent model registers with `static::`,
     * `self::` or `parent::` (Laravel registers them for the class being booted). A hook a parent
     * registers by its own name (`Order::created()`) is that parent's only.
     *
     * @param  string[]  $events
     * @return array<int, array{in: string, line: int, until: ?int, event: string}>
     */
    private function hooksOf(string $model, array $events): array
    {
        $found = [];
        foreach ($this->hookOwners($model) as [$owner, $own]) {
            $node = $this->fetch($this->byKey, 'class:'.$owner);
            if ($node === null) {
                continue;
            }
            $this->hooks->execute([(int) $node['id']]);
            foreach ($this->hooks->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
                if (! in_array($meta['event'] ?? null, $events, true) || (! $own && ! ($meta['forwards'] ?? false))) {
                    continue;
                }
                $found[] = ['in' => (string) $row['from_key'], 'line' => (int) $row['line'], 'until' => isset($meta['until']) ? (int) $meta['until'] : null, 'event' => (string) $meta['event']];
            }
        }

        return $found;
    }

    /**
     * Where a model's hooks are registered: the model (its own), its traits and theirs, and its
     * parents and their traits (only what they register with `static::`).
     *
     * @return array<int, array{0: string, 1: bool}> class or trait, whether a hook registered on it by name holds
     */
    private function hookOwners(string $model): array
    {
        $owners = [];
        $class = $model;
        for ($depth = 0; $class !== null && $depth < 12; $depth++) {
            $owners[] = [$class, $depth === 0];
            $meta = $this->metaOf($class);
            $traits = (array) ($meta['traits'] ?? []);
            for ($i = 0; $i < count($traits) && $i < 50; $i++) {
                $owners[] = [(string) $traits[$i], false];
                foreach ((array) ($this->metaOf((string) $traits[$i])['traits'] ?? []) as $used) {
                    $traits[] = $used;
                }
            }
            $parent = $meta['parent'] ?? null;
            $class = is_string($parent) ? $parent : null;
        }

        return $owners;
    }

    /**
     * The event classes a model's `$dispatchesEvents` maps these events to: the first class up its
     * parents that declares one (the property is inherited, and replaced by a child's).
     *
     * @param  string[]  $events
     * @return string[] event keys (`class:...`)
     */
    private function modelEventsOf(string $model, array $events): array
    {
        $class = $model;
        for ($depth = 0; $class !== null && $depth < 12; $depth++) {
            $node = $this->fetch($this->byKey, 'class:'.$class);
            if ($node !== null) {
                $this->modelEvents->execute([(int) $node['id']]);
                $rows = array_filter($this->modelEvents->fetchAll(\PDO::FETCH_ASSOC), static fn (array $r): bool => isset((json_decode((string) $r['meta'], true) ?? [])['events']));
                if ($rows !== []) {
                    $found = [];
                    foreach ($rows as $row) {
                        $mapped = (array) (json_decode((string) $row['meta'], true)['events'] ?? []);
                        if (array_intersect($mapped, $events) !== []) {
                            $found[] = (string) $row['key'];
                        }
                    }

                    return $found;
                }
            }
            $parent = $this->metaOf($class)['parent'] ?? null;
            $class = is_string($parent) ? $parent : null;
        }

        return [];
    }

    /**
     * The relation a write on line `$line` goes through: the call on that line to a relation
     * method of a model (`$order->items()->create()`).
     *
     * @return array{owner: string, method: string, pivot: array<string,mixed>|null}|null
     */
    private function relationAt(int $fromId, int $line): ?array
    {
        $this->relationMethod->execute([$fromId, $line]);
        $row = $this->relationMethod->fetch(\PDO::FETCH_ASSOC);
        if ($row === false || ! preg_match('/^method:(.+)::([^:]+)$/', (string) $row['key'], $m)) {
            return null;
        }
        $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];

        return ['owner' => $m[1], 'method' => $m[2], 'pivot' => is_array($meta['pivot'] ?? null) ? $meta['pivot'] : null];
    }

    /**
     * What a pivot write says of its pivot: `pivot_table`, from the relation (a class given as the
     * table is read through the table it maps; `pivot_qualified` when a database name goes before
     * it), or `pivot_table_unknown`. Nothing from a graph built before the pivot was kept.
     *
     * @param  array<string,mixed>|null  $pivot
     * @return array<string, string|true>
     */
    private function pivotTable(?array $pivot): array
    {
        if ($pivot === null) {
            return [];
        }
        if (is_string($pivot['table'] ?? null)) {
            return ['pivot_table' => $pivot['table'], ...(isset($pivot['qualified']) ? ['pivot_qualified' => true] : [])];
        }
        if (is_string($pivot['model'] ?? null)) {
            $this->mappedTable->execute(['class:'.$pivot['model']]);
            $table = $this->mappedTable->fetchColumn();
            if (is_string($table)) {
                return ['pivot_table' => $table, 'pivot_model' => $pivot['model']];
            }
        }

        return ['pivot_table_unknown' => true];
    }

    /**
     * The connection of a table write or group, for a line of text: nothing on the default one.
     *
     * @param  array<string,mixed>  $row
     */
    public static function describeConnection(array $row): string
    {
        return match (true) {
            isset($row['connection_unknown']) => ' on a connection made at run time',
            isset($row['connection']) => ' on '.$row['connection'],
            default => '',
        };
    }

    /**
     * Keeps one effect per group (for a write: model, write, relation, and whether it goes through a
     * query or is quiet): the one that ranks first (rank(): fewest branches, then closest,
     * then fewest guards; BFS order breaks a tie), with how many places reach it.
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
        // The columns of a write are those of every place that reaches it.
        $columns = array_values(array_unique([...($existing['columns'] ?? []), ...($effect['columns'] ?? [])]));
        if (self::rank($effect) < self::rank($existing)) {
            $found[$kind][$group] = [...$effect, 'places' => $places];
        } else {
            $found[$kind][$group]['places'] = $places;
        }
        if ($columns !== []) {
            $found[$kind][$group]['columns'] = $columns;
        }
        // A table write some place names with columns made at run time keeps saying so.
        if (isset($existing['columns_unknown']) || isset($effect['columns_unknown'])) {
            $found[$kind][$group]['columns_unknown'] = true;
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
                'more' => (int) ($meta['when_more'] ?? 0),
                'more_guards' => (int) ($meta['when_more_guards'] ?? 0),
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
