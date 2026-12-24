<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Functional\Translation\Translations;
use Mapin\Resolve\EloquentWrites;
use Mapin\Store\BuildFeatures;
use Mapin\Store\SqliteStore;

/**
 * A journey (SPEC.md section 4.11): what a click sends, what it writes and under which condition,
 * what that wakes, where the user lands and what they read, and then where what was saved is seen.
 * The first part is RouteEffects in its trace mode; the new part is `seen_in`.
 *
 * `seen_in` has one group per model written, in the order of `writes`. A screen sees a model when
 * the GET route that serves it reaches a read of the model (a query on it, a relation that returns
 * it, a collection of it, or a query on its table) in `readDepth` calls or fewer, or when one of the
 * views it is drawn from does. A GET that is no screen (JSON, mostly) goes up to the screens that
 * ask for it: a button that sends it, or a view that names its route. The screens are ordered by:
 * the one the journey leads to, those that show more distinctive columns the journey writes (the
 * view or the handler names them; a column is distinctive when few models have one with that name),
 * fewer calls between the handler and the read, the start's module, and the route name. Past the
 * cap only those that show a distinctive column are shown, up to a total per model; the next ones
 * are listed by name and the rest counted. What reads the model without reaching a screen is
 * counted apart by what it is (a command, a job, a listener, a route that is no screen, or a
 * service that nothing reaches in `readDepth` calls). Nothing is left out without being counted.
 *
 * It reads the graph, the views and handlers of the screens it found only to tell whether they
 * name a column, and the files of the models for their `$fillable`. A relation read as a property
 * (`$bin->moves`) is seen only when the code goes on with the collection it gives (`->sum()`,
 * `->where()`); one a view reads off a variable the controller passes is not.
 */
final class Journey
{
    /** Screens shown per model the journey itself writes (mapin.journey.limit). */
    public const LIMIT = 5;

    /** Screens shown per model only a hook, observer or listener writes (mapin.journey.hook_limit). */
    public const HOOK_LIMIT = 3;

    /** How many calls away from a GET handler a read still counts (mapin.journey.read_depth). */
    public const READ_DEPTH = 3;

    /** Screens shown per model at most, counting those past the cap that show a distinctive column (mapin.journey.column_limit). */
    public const COLUMN_LIMIT = 20;

    /** Screens past the cap listed by name, before the rest is only counted (mapin.journey.more_names). */
    public const MORE_NAMES = 30;

    /**
     * A column is distinctive when no more models have one with its name than the name at this
     * percentile, with the names of the application ordered by how many models have each.
     */
    private const DISTINCTIVE_PERCENTILE = 90;

    /**
     * How many calls between a screen and the read of a model it reads another one through. The
     * relation is read off what the handler loaded: on a large app, one call more found the same
     * screens and a few more that were not, and took longer.
     */
    private const RELATION_DEPTH = 0;

    /**
     * Calls on a model that read none of its rows: registering an observer or a hook, declaring a
     * relation, building a model in memory.
     */
    private const NOT_READS = ['observe', 'retrieved', 'booted', 'boot', 'addGlobalScope', 'withoutEvents', 'flushEventListeners', 'make',
        'belongsTo', 'hasMany', 'hasOne', 'belongsToMany', 'morphTo', 'morphMany', 'morphOne', 'morphToMany', 'morphedByMany', 'hasManyThrough', 'hasOneThrough'];

    private const COMMAND = 'Illuminate\Console\Command';

    private const SHOULD_QUEUE = 'Illuminate\Contracts\Queue\ShouldQueue';

    private readonly \PDO $pdo;

    private \PDOStatement $byKey;

    private \PDOStatement $byId;

    private \PDOStatement $callers;

    private \PDOStatement $routesOf;

    /** @var array<string, string> path => contents ('' when it cannot be read) */
    private array $files = [];

    /** @var array<string, string> views and handlers => the text a screen shows from */
    private array $texts = [];

    /** @var array<string, array<string, array<string,mixed>>> model => the screens that read it */
    private array $owners = [];

    /** @var array<string, array<string, true>> screen or method => the names it reads off objects or loads */
    private array $named = [];

    /** @var array<string, string> method key => its lines */
    private array $methodTexts = [];

    /** @var array<string, list<array{id: int, key: string}>>|null model => the relation methods that return it */
    private ?array $relations = null;

    /** @var array<int, list<array{id: int, key: string, name: string}>> route id => screens it serves */
    private array $screensOf = [];

    /** @var array<int, int> reach memo, "node id:budget" => bit set of what it reaches */
    private array $reach = [];

    /** @var array<string, array<string,mixed>|null> class => meta */
    private array $classMeta = [];

    /** @var array<string, array{name: ?string, unknown?: string, class?: string}> model => the connection it queries */
    private array $connections = [];

    /** @var array<string, list<string>> table => the models that map it */
    private array $tableModels = [];

    /** @var array<int, array<int, array{screen: string, route: string, name: string, handler: string, views: string[]}>> route id => screens asking for it */
    private array $asking = [];

    /** @var array<string, array{columns: array<string, true>, from: string}> model => the columns it declares and where they were read */
    private array $modelColumns = [];

    /** @var array{models: array<string, int>, count: int, at_most: int, without_fillable: int, from_graph: int}|null */
    private ?array $distinctive = null;

    /** Whether the graph keeps connections (BuildFeatures `table_writes`): an older one is not crossed by them. */
    private bool $byConnection;

    public function __construct(
        private readonly SqliteStore $store,
        private readonly string $projectRoot,
        private readonly int $depth = RouteEffects::DEPTH,
        private readonly ?Translations $translations = null,
        private readonly int $limit = self::LIMIT,
        private readonly int $hookLimit = self::HOOK_LIMIT,
        private readonly int $readDepth = self::READ_DEPTH,
        private readonly int $columnLimit = self::COLUMN_LIMIT,
        private readonly int $moreNames = self::MORE_NAMES,
    ) {
        $this->pdo = $store->pdo();
        $this->byConnection = ! isset(BuildFeatures::missing($store->getMeta(BuildFeatures::META_KEY))['table_writes']);
        $this->byKey = $this->pdo->prepare('SELECT id, key, type, name, file_id, line, meta FROM nodes WHERE key = ?');
        $this->byId = $this->pdo->prepare('SELECT id, key, type, name, file_id, line, meta FROM nodes WHERE id = ?');
        $this->callers = $this->pdo->prepare(
            "SELECT e.from_id, e.line, f.key, f.type FROM edges e JOIN nodes f ON f.id = e.from_id
             WHERE e.type = 'calls' AND e.to_id = ? AND COALESCE(e.confidence, 1) >= CAST(? AS REAL) AND f.type IN ('method', 'function', 'file')
             ORDER BY f.key, e.line",
        );
        $this->routesOf = $this->pdo->prepare(
            "SELECT r.id, r.key, r.meta FROM edges e JOIN nodes r ON r.id = e.from_id WHERE e.type = 'routes_to' AND e.to_id = ? AND r.type = 'route' ORDER BY r.key",
        );
    }

    /**
     * The journey that starts at a route.
     *
     * @return array<string,mixed>|null null when the key is no route of the graph
     */
    public function fromRoute(string $routeKey): ?array
    {
        $route = $this->node($routeKey);
        if ($route === null || $route['type'] !== 'route') {
            return null;
        }
        $from = $this->actionsSending((int) $route['id']);
        $screens = array_values(array_unique(array_column($from, 'screen')));
        $start = [
            'kind' => 'route',
            'key' => $routeKey,
            'label' => $this->routeName($route) ?? substr($routeKey, 6),
            'screen' => count($screens) === 1 ? $screens[0] : null,
            'from' => $from,
        ];
        $requests = [['route' => $routeKey, 'verb' => $this->verbOf($route), 'certain' => true]];

        return $this->follow($start, $requests, $routeKey);
    }

    /**
     * The journey that starts at a button, a link or a form of a screen: the requests it sends, and
     * the rest from the first one that is no GET.
     *
     * @return array<string,mixed>|null null when the key is no action of the graph
     */
    public function fromAction(string $actionKey): ?array
    {
        $action = $this->node($actionKey);
        if ($action === null || $action['type'] !== 'action') {
            return null;
        }
        $meta = json_decode((string) ($action['meta'] ?? '{}'), true) ?? [];
        $screen = $this->screenOfAction((int) $action['id']);
        $start = ['kind' => 'action', 'key' => $actionKey, 'label' => $meta['label'] ?? $meta['id'] ?? null, 'screen' => $screen];
        $requests = [];
        $q = $this->pdo->prepare("SELECT t.id, t.key, t.meta AS route_meta, e.meta FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'submits_to' AND e.from_id = ? ORDER BY e.id");
        $q->execute([(int) $action['id']]);
        $target = $meta['target_route'] ?? null;
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $edge = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $requests[] = array_filter([
                'route' => (string) $row['key'],
                'verb' => $this->verbSent((string) $row['route_meta'], $edge),
                'via' => $edge['via'] ?? null,
                'certain' => ! ($edge['possible'] ?? false),
                'when' => $edge['when'] ?? null,
            ], static fn ($v): bool => $v !== null);
        }
        // Where the action goes first: its target, then in the order its handlers send them.
        usort($requests, static fn (array $a, array $b): int => ($a['route'] === $target ? 0 : 1) <=> ($b['route'] === $target ? 0 : 1));
        $writing = array_values(array_filter($requests, static fn (array $r): bool => $r['verb'] !== 'GET'));

        return $this->follow($start, $requests, $writing[0]['route'] ?? null);
    }

    /**
     * A whole screen: the buttons, links and forms of it that send something that is no GET, one
     * short line each. The journey of one is asked for with its action key.
     *
     * @return array<string,mixed>|null null when the key is no screen of the graph
     */
    public function fromScreen(string $screenKey): ?array
    {
        $screen = $this->node($screenKey);
        if ($screen === null || $screen['type'] !== 'screen') {
            return null;
        }
        $q = $this->pdo->prepare(
            "SELECT a.key, a.meta, r.key AS route, r.meta AS route_meta, s.meta AS edge_meta FROM edges h JOIN nodes a ON a.id = h.to_id
             JOIN edges s ON s.from_id = a.id AND s.type = 'submits_to' JOIN nodes r ON r.id = s.to_id
             WHERE h.type = 'has_action' AND h.from_id = ? ORDER BY a.key, s.id",
        );
        $q->execute([(int) $screen['id']]);
        $actions = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $edge = json_decode((string) ($row['edge_meta'] ?? '{}'), true) ?? [];
            $verb = $this->verbSent((string) $row['route_meta'], $edge);
            if ($verb === 'GET') {
                continue;
            }
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $actions[] = array_filter([
                'action' => (string) $row['key'],
                'label' => $meta['label'] ?? $meta['id'] ?? null,
                'route' => (string) $row['route'],
                'verb' => $verb,
                'via' => $edge['via'] ?? null,
                'certain' => ! ($edge['possible'] ?? false),
            ], static fn ($v): bool => $v !== null);
        }

        return [
            'start' => ['kind' => 'screen', 'key' => $screenKey, 'label' => $screen['name']],
            'actions' => $actions,
            'graph_note' => 'one journey per action: ask again with its action key',
        ];
    }

    /**
     * @param  array<string,mixed>  $start
     * @param  array<int, array<string,mixed>>  $requests
     * @return array<string,mixed>
     */
    private function follow(array $start, array $requests, ?string $routeKey): array
    {
        $base = ['start' => $start, 'requests' => $requests, 'followed' => $routeKey, 'depth' => $this->depth, 'read_depth' => $this->readDepth];
        if ($routeKey === null) {
            return [...$base, 'outcomes' => [], 'writes' => [], 'triggers' => [], 'seen_in' => [], 'limits' => []];
        }
        $effects = (new RouteEffects($this->store, $this->depth, $this->translations, trace: true))->forRoute($routeKey);
        if ($effects === null) {
            return [...$base, 'outcomes' => [], 'writes' => [], 'triggers' => [], 'seen_in' => [], 'limits' => []];
        }
        $outcomes = $this->outcomes($effects);
        $writes = $this->writes($effects);
        $triggers = $this->triggers($effects, $writes);
        $landing = [];
        foreach ($outcomes as $outcome) {
            if (isset($outcome['redirect']['route'])) {
                $landing[$outcome['redirect']['route']] = true;
            }
        }
        $startModule = $this->moduleOf((string) ($effects['handler'] ?? ''), (string) ($effects['name'] ?? ''));
        $seenIn = $this->seenIn($writes, $landing, $start['screen'] ?? null, $startModule);

        return array_filter([
            ...$base,
            'handler' => $effects['handler'],
            'reached' => $effects['reached'],
            'outcomes' => $outcomes,
            'writes' => $writes,
            'triggers' => $triggers,
            'seen_in' => $seenIn,
            'distinctive' => $this->distinctive === null ? null : [
                'at_most' => $this->distinctive['at_most'],
                'models' => $this->distinctive['count'],
                'without_fillable' => $this->distinctive['without_fillable'],
                'from_graph' => $this->distinctive['from_graph'],
            ],
            'limits' => $effects['limits'],
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * One row per way out of the handler's own code: where it sends the user and what they read
     * there. A message and a redirect written on the same line go together; a message flashed
     * before goes with every redirect after it in the same method under its conditions (and maybe
     * more); what is left is a row of its own.
     *
     * @param  array<string,mixed>  $effects
     * @return array<int, array<string,mixed>>
     */
    private function outcomes(array $effects): array
    {
        $own = static fn (array $e): bool => ($e['by'] ?? 'handler') === 'handler';
        $redirects = array_values(array_filter($effects['redirects'], $own));
        $messages = array_values(array_filter($effects['messages'], $own));
        $rows = [];
        foreach ($redirects as $i => $redirect) {
            $rows[$i] = ['redirect' => $redirect, 'messages' => []];
        }
        $loose = [];
        foreach ($messages as $message) {
            $paired = [];
            foreach ($redirects as $i => $redirect) {
                if ($redirect['in'] === $message['in'] && $redirect['line'] === $message['line']) {
                    $paired = [$i];
                    break;
                }
            }
            if ($paired === []) {
                // A flash stays in the session: every redirect after it in the same method, under its
                // conditions and maybe more, carries it.
                foreach ($redirects as $i => $redirect) {
                    if ($redirect['in'] === $message['in'] && $redirect['line'] > $message['line']
                        && self::startsWith($redirect['when'], $message['when'])) {
                        $paired[] = $i;
                    }
                }
            }
            if ($paired === []) {
                $loose[] = $message;
            }
            foreach ($paired as $i) {
                $rows[$i]['messages'][] = $message;
            }
        }
        foreach ($rows as $i => $row) {
            usort($rows[$i]['messages'], static fn (array $a, array $b): int => ($a['line'] ?? 0) <=> ($b['line'] ?? 0));
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->outcome($row['redirect'], $row['messages']);
        }
        foreach ($loose as $message) {
            $out[] = $this->outcome(null, [$message]);
        }
        // In the order they are written, the handler's first.
        usort($out, static fn (array $a, array $b): int => [$a['depth'] ?? 0, $a['line'] ?? 0] <=> [$b['depth'] ?? 0, $b['line'] ?? 0]);
        // The same way out reached from two places under the same conditions is one row; under other
        // conditions it is a row of its own, so no row reads as if it only happened under one.
        $kept = [];
        foreach ($out as $row) {
            $group = json_encode([$row['redirect'] ?? null, $row['response'] ?? null, array_map(static fn (array $m): array => [$m['kind'], $m['text'] ?? $m['source'] ?? ''], $row['messages']), $row['when']]);
            if (isset($kept[$group])) {
                $kept[$group]['places']++;

                continue;
            }
            $kept[$group] = [...$row, 'places' => 1];
        }

        return array_values(array_map(static function (array $row): array {
            unset($row['depth']);

            return $row;
        }, $kept));
    }

    /**
     * @param  array<string,mixed>|null  $redirect
     * @param  array<int, array<string,mixed>>  $messages
     * @return array<string,mixed>
     */
    private function outcome(?array $redirect, array $messages): array
    {
        $first = $redirect ?? $messages[0];
        $when = $first['when'];
        foreach ($messages as $message) {
            if (count($message['when']) > count($when)) {
                $when = $message['when'];
            }
        }
        $status = null;
        foreach ($messages as $message) {
            $status ??= $message['status'] ?? null;
        }

        return array_filter([
            'when' => $when,
            'when_more' => $first['when_more'] ?? null,
            'when_more_guards' => $first['when_more_guards'] ?? null,
            'redirect' => $redirect !== null ? $this->landing((string) $redirect['to']) : null,
            'response' => $status !== null ? ['status' => $status] : null,
            'messages' => array_values(array_map(static fn (array $m): array => array_filter([
                'kind' => $m['kind'],
                'text' => $m['text'] ?? null,
                'source' => $m['source'] ?? null,
                'text_i18n' => $m['text_i18n'] ?? null,
            ], static fn ($v): bool => $v !== null), $messages)),
            'in' => $first['in'],
            'line' => $first['line'],
            'depth' => $first['depth'],
        ], static fn ($v): bool => $v !== null && $v !== []) + ['messages' => [], 'when' => []];
    }

    /** @return array<string,mixed> where a redirect lands: back, a path, or a route and the screen it serves */
    private function landing(string $to): array
    {
        if (! str_starts_with($to, 'route:')) {
            return $to === 'back' ? ['back' => true] : ['path' => $to];
        }
        $route = $this->node($to);
        if ($route === null) {
            return ['route' => $to];
        }
        $screens = $this->screensServing((int) $route['id']);

        return array_filter(['route' => $to, 'name' => $this->routeName($route), 'screen' => $screens[0]['key'] ?? null], static fn ($v): bool => $v !== null);
    }

    /**
     * What the journey writes, each place once: the handler's own calls first, then what the hooks,
     * observers and listeners it wakes write.
     *
     * @param  array<string,mixed>  $effects
     * @return array<int, array<string,mixed>>
     */
    private function writes(array $effects): array
    {
        $rows = [];
        foreach ($effects['writes'] as $write) {
            $rows[] = $this->write($write, ['model' => $write['model']]);
        }
        foreach ($effects['tables'] as $write) {
            $rows[] = $this->write($write, ['table' => $write['table']]);
        }
        // What a hook, observer or listener writes under the same conditions inside it is one row
        // whatever way woke it: the handler's own writes keep a row per way (`from`), because each way
        // has its own condition.
        $kept = [];
        foreach ($rows as $row) {
            if ($row['by'] === 'handler') {
                unset($row['own']);
                $kept[] = $row;

                continue;
            }
            $group = implode("\0", [$row['model'] ?? $row['table'], $row['connection'] ?? '', $row['op'], $row['in'], $row['line'], $row['trigger'] ?? '', json_encode($row['own'] ?? [])]);
            if (isset($kept[$group])) {
                $kept[$group] = self::merged($kept[$group], $row);
                unset($kept[$group]['via']);

                continue;
            }
            unset($row['from'], $row['own']);
            $kept[$group] = $row;
        }
        $rows = array_values($kept);
        usort($rows, static fn (array $a, array $b): int => ($a['by'] === 'handler' ? 0 : 1) <=> ($b['by'] === 'handler' ? 0 : 1));

        return $rows;
    }

    /**
     * @param  array<string,mixed>  $effect
     * @param  array<string,string>  $what
     * @return array<string,mixed>
     */
    private function write(array $effect, array $what): array
    {
        $trail = (array) ($effect['trail'] ?? []);

        return array_filter([
            ...$what,
            'op' => $effect['op'],
            'columns' => $effect['columns'] ?? null,
            'columns_unknown' => $effect['columns_unknown'] ?? null,
            'connection' => $effect['connection'] ?? null,
            'connection_unknown' => $effect['connection_unknown'] ?? null,
            'relation' => $effect['relation'] ?? null,
            'pivot' => $effect['pivot'] ?? null,
            'related' => $effect['related'] ?? null,
            'pivot_table' => $effect['pivot_table'] ?? null,
            'pivot_model' => $effect['pivot_model'] ?? null,
            'pivot_table_unknown' => $effect['pivot_table_unknown'] ?? null,
            'pivot_qualified' => $effect['pivot_qualified'] ?? null,
            'pivot_columns' => $effect['pivot_columns'] ?? null,
            'pivot_columns_unknown' => $effect['pivot_columns_unknown'] ?? null,
            'mass' => $effect['mass'] ?? null,
            'quiet' => $effect['quiet'] ?? null,
            'when' => $effect['when'],
            'when_more' => $effect['when_more'] ?? null,
            'when_more_guards' => $effect['when_more_guards'] ?? null,
            'at' => self::short((string) $effect['in']).':'.$effect['line'],
            'in' => $effect['in'],
            'line' => $effect['line'],
            'by' => $effect['by'] ?? 'handler',
            'trigger' => $effect['trigger'] ?? null,
            'own' => $effect['own'] ?? null,
            'from' => array_values(array_map(static fn ($f): string => self::short((string) $f), (array) ($effect['from'] ?? []))),
            'via' => array_values(array_map(self::short(...), array_slice($trail, 1, -1))),
            'depth' => $effect['depth'],
            'places' => $effect['places'],
        ], static fn ($v): bool => $v !== null && $v !== []) + ['when' => []];
    }

    /**
     * What the journey wakes, each with what it writes (the writes it is the closest trigger of).
     *
     * @param  array<string,mixed>  $effects
     * @param  array<int, array<string,mixed>>  $writes
     * @return array<int, array<string,mixed>>
     */
    private function triggers(array $effects, array $writes): array
    {
        $writesOf = static function (array $whats) use ($writes): array {
            $out = [];
            foreach ($writes as $write) {
                if (isset($write['trigger']) && in_array($write['trigger'], $whats, true)) {
                    $out[] = array_filter(['model' => $write['model'] ?? null, 'table' => $write['table'] ?? null, 'op' => $write['op'], 'columns' => $write['columns'] ?? null], static fn ($v): bool => $v !== null);
                }
            }

            return $out;
        };
        $rows = [];
        foreach ($effects['hooks'] as $hook) {
            $what = 'hook '.$hook['model'].' '.$hook['event'].' ('.$hook['hook'].':'.$hook['hook_line'].')';
            $rows[] = $this->trigger('hook', $hook['model'].' '.$hook['event'], $hook, ['model' => $hook['model'], 'event' => $hook['event'], 'at' => self::short($hook['hook']).':'.$hook['hook_line']], $writesOf([$what]));
        }
        foreach ($effects['observers'] as $observer) {
            $whats = array_map(static fn (string $m): string => 'observer '.$observer['observer'].'::'.$m, $observer['methods']);
            $rows[] = $this->trigger('observer', $observer['observer'], $observer, ['model' => $observer['model'], 'events' => $observer['methods']], $writesOf($whats));
        }
        foreach ($effects['events'] as $event) {
            $whats = array_map(static fn (array $l): string => 'listener '.$l['class'].'::handle', $event['listeners']);
            $rows[] = $this->trigger('event', $event['event'], $event, ['listeners' => $event['listeners']], $writesOf($whats));
        }
        foreach ($effects['jobs'] as $job) {
            $rows[] = $this->trigger('job', $job['job'], $job, ['queued' => $job['queued'] ?? null], []);
        }
        foreach ($effects['mails'] as $mail) {
            $rows[] = $this->trigger('mail', $mail['class'], $mail, [], []);
        }
        foreach ($effects['notifications'] as $notification) {
            $rows[] = $this->trigger('notification', $notification['class'], $notification, [], []);
        }
        // What two ways wake from the same place under the same conditions inside what it runs in is
        // one row.
        $kept = [];
        foreach ($rows as $row) {
            $group = implode("\0", [$row['kind'], $row['name'], $row['inside'] ?? '', json_encode($row['own'] ?? [])]);
            if (isset($kept[$group])) {
                $kept[$group] = self::merged($kept[$group], $row);

                continue;
            }
            unset($row['own']);
            $kept[$group] = $row;
        }

        return array_values($kept);
    }

    /**
     * Two ways to one row: `ways` counts them, `when` keeps the conditions every way has (those inside
     * the hook, observer or listener, which are the same, and those before it that the ways share),
     * and `when_per_way` says some way has more of its own, not listed, so the row never reads as if
     * it happened with no condition when each way has one.
     *
     * @param  array<string,mixed>  $kept
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private static function merged(array $kept, array $row): array
    {
        $both = array_values(array_filter($kept['when'], static fn (array $c): bool => in_array($c, $row['when'], true)));
        $perWay = ($kept['when_per_way'] ?? false) || count($both) < count($kept['when']) || count($both) < count($row['when'])
            || isset($kept['when_more']) || isset($row['when_more']);
        unset($kept['when_more'], $kept['when_more_guards']);

        return [...$kept, 'ways' => ($kept['ways'] ?? 1) + 1, 'when' => $both, ...($perWay ? ['when_per_way' => true] : [])];
    }

    /**
     * @param  array<string,mixed>  $effect
     * @param  array<string,mixed>  $extra
     * @param  array<int, array<string,mixed>>  $writes
     * @return array<string,mixed>
     */
    private function trigger(string $kind, string $name, array $effect, array $extra, array $writes): array
    {
        return array_filter([
            'kind' => $kind,
            'name' => $name,
            ...$extra,
            'when' => $effect['when'],
            'when_more' => $effect['when_more'] ?? null,
            'when_more_guards' => $effect['when_more_guards'] ?? null,
            'by' => $effect['by'] ?? 'handler',
            'inside' => $effect['trigger'] ?? null,
            'own' => $effect['own'] ?? null,
            'writes' => $writes,
        ], static fn ($v): bool => $v !== null && $v !== []) + ['when' => [], 'writes' => []];
    }

    /**
     * @param  array<int, array<string,mixed>>  $writes
     * @param  array<string, true>  $landing  route keys the journey redirects to
     * @return array<int, array<string,mixed>>
     */
    private function seenIn(array $writes, array $landing, ?string $startScreen, string $startModule): array
    {
        $groups = [];
        foreach ($writes as $write) {
            // A table on a named connection is not its namesake on the default one.
            $on = isset($write['connection_unknown']) ? '?' : ($write['connection'] ?? '');
            $what = isset($write['model']) ? 'model:'.$write['model'] : 'table:'.$on.':'.$write['table'];
            $groups[$what] ??= ['what' => $write['model'] ?? $write['table'], 'table' => isset($write['table']), 'ops' => [], 'by' => [], 'columns' => [], 'extra' => array_filter([
                'connection' => $write['connection'] ?? null,
                'connection_unknown' => isset($write['connection_unknown']) ? true : null,
            ])];
            if (isset($write['columns_unknown'])) {
                $groups[$what]['extra']['columns_unknown'] = true;
            }
            $groups[$what]['ops'][$write['op']] = true;
            $groups[$what]['by'][$write['by']] = true;
            foreach ($write['columns'] ?? [] as $column) {
                $groups[$what]['columns'][$column] = true;
            }
            // A write on the rows that join two models is seen where those rows are, in a group of
            // its own; the owner's group stays.
            if (isset($write['pivot'], $write['relation']) && (isset($write['pivot_table']) || isset($write['pivot_table_unknown']))) {
                $key = 'pivot:'.($write['pivot_table'] ?? $write['relation']);
                $groups[$key] ??= ['what' => $write['pivot_table'] ?? $write['relation'], 'table' => true, 'ops' => [], 'by' => [], 'columns' => [], 'extra' => ['pivot' => array_filter([
                    'relation' => $write['relation'],
                    'owner' => $write['model'],
                    'related' => $write['related'] ?? null,
                    'model' => $write['pivot_model'] ?? null,
                    'table_unknown' => isset($write['pivot_table_unknown']) ? true : null,
                    'qualified' => isset($write['pivot_qualified']) ? true : null,
                ])]];
                $groups[$key]['ops'][$write['op']] = true;
                $groups[$key]['by'][$write['by']] = true;
                foreach ($write['pivot_columns'] ?? [] as $column) {
                    $groups[$key]['columns'][$column] = true;
                }
                if (isset($write['pivot_columns_unknown'])) {
                    $groups[$key]['extra']['columns_unknown'] = true;
                }
            }
        }
        $out = [];
        foreach ($groups as $group) {
            $own = isset($group['by']['handler']);
            // A column that names another row (`*_id`) shows that row, not this one.
            $columns = array_values(array_filter(array_keys($group['columns']), static fn (string $c): bool => ! str_ends_with($c, '_id')));
            $out[] = $this->group($group['what'], $group['table'], array_keys($group['ops']), $own ? 'handler' : (string) array_key_first($group['by']), $columns, $landing, $startScreen, $startModule, $own ? $this->limit : $this->hookLimit, $group['extra']);
        }

        return $out;
    }

    /**
     * Where one model (or table) is seen.
     *
     * @param  string[]  $ops
     * @param  string[]  $written  what the journey writes of it, but the keys of other rows
     * @param  array<string, true>  $landing
     * @param  array{connection?: string, connection_unknown?: true, columns_unknown?: true, pivot?: array<string,mixed>}  $table  of a table written with DB::table(): its connection, and what the writes do not name; of a pivot, its relation and the two models
     * @return array<string,mixed>
     */
    private function group(string $what, bool $isTable, array $ops, string $by, array $written, array $landing, ?string $startScreen, string $startModule, int $limit, array $table = []): array
    {
        $distinctive = $this->distinctive();
        $columns = array_values(array_filter($written, static fn (string $c): bool => ($distinctive['models'][$c] ?? 0) <= $distinctive['at_most']));
        $limits = [];
        $relations = null;
        $models = [];
        if (! $isTable) {
            $readers = $this->modelReaders($what, $limits);
        } elseif (isset($table['connection_unknown'])) {
            // On a connection made at run time it could be any table of that name: none is counted.
            $readers = [];
            $limits['connection'] = ['kind' => 'write_connection_unknown', 'table' => $what];
        } elseif (isset($table['pivot'])) {
            $relations = $this->pivotRelations(isset($table['pivot']['table_unknown']) ? null : $what, (string) $table['pivot']['relation']);
            // What goes through the relation reads its rows whatever the connection.
            $readers = [...$this->pivotReaders($what, $table['pivot'], $limits, $models, $connection), ...$this->relationCallers($relations)];
            if ($connection !== null) {
                $table['connection'] = $connection;
            }
        } elseif (! $this->byConnection) {
            // A graph built before connections were kept answers as it did: the queries on the table.
            $readers = $this->tableReaders($what);
        } else {
            $readers = $this->tableGroupReaders($what, $table['connection'] ?? null, $limits, $models);
        }
        if (! $isTable) {
            $declared = $this->modelColumns($what);
            if ($declared['from'] === 'casts') {
                $limits['columns'] = ['kind' => 'columns_without_fillable', 'model' => $what];
            } elseif ($declared['from'] !== 'fillable') {
                $limits['columns'] = ['kind' => 'columns_from_graph', 'model' => $what, 'file' => $declared['from']];
            }
        }
        $candidates = $this->screensReading($readers, $limits);
        foreach ($isTable ? $models : [$what] as $model) {
            $candidates = $this->throughRelations($model, $candidates);
        }
        if ($relations !== null) {
            $candidates = $this->throughPivot($relations, $candidates);
        }

        foreach ($candidates as $key => $candidate) {
            $why = [];
            if (isset($landing[$candidate['route']])) {
                $why[] = 'redirect';
            }
            if ($candidate['screen'] === $startScreen) {
                $why[] = 'start';
            }
            $shown = $columns === [] ? [] : $this->columnsShown($candidate, $columns);
            if ($shown !== []) {
                $why[] = 'shows '.implode(', ', $shown);
            }
            if (isset($candidate['asks'])) {
                $why[] = 'asks '.substr($candidate['asks'], 6);
            }
            $candidates[$key]['why'] = $why;
            $candidates[$key]['rank'] = [
                isset($landing[$candidate['route']]) ? 0 : 1,
                -count($shown),
                $candidate['hops'],
                isset($candidate['relation']) ? 1 : 0,
                $this->moduleOf($candidate['handler'], $candidate['name']) === $startModule && $startModule !== '' ? 0 : 1,
                $candidate['name'],
                $candidate['screen'],
            ];
            $candidates[$key]['landing'] = isset($landing[$candidate['route']]);
            $candidates[$key]['distinct'] = $shown !== [];
        }
        usort($candidates, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        // The landing always; then up to the cap; past it, those that show a distinctive column, up
        // to the total per model.
        $shown = [];
        $rest = [];
        foreach ($candidates as $candidate) {
            if ($candidate['landing'] || count($shown) < $limit || ($candidate['distinct'] && count($shown) < $this->columnLimit)) {
                $shown[] = array_filter([
                    'screen' => $candidate['screen'],
                    'route' => $candidate['route'],
                    'why' => $candidate['why'],
                    'hops' => $candidate['hops'],
                    'path' => $candidate['path'],
                ], static fn ($v): bool => $v !== []) + ['why' => []];
            } else {
                $rest[] = $candidate;
            }
        }
        $more = array_map(static fn (array $c): string => $c['screen'], array_slice($rest, 0, $this->moreNames));
        $byModule = [];
        foreach (array_slice($rest, $this->moreNames) as $candidate) {
            $module = $this->screenModule($candidate);
            $byModule[$module] = ($byModule[$module] ?? 0) + 1;
        }
        ksort($byModule);

        return array_filter([
            $isTable ? 'table' : 'model' => isset($table['pivot']['table_unknown']) ? null : $what,
            'pivot' => $table['pivot'] ?? null,
            'connection' => $table['connection'] ?? null,
            // The models of the table, whose readers count too; two or more when they share it.
            'models' => $models === [] ? null : $models,
            'columns_unknown' => isset($table['columns_unknown']) ? true : null,
            'ops' => $ops,
            'by' => $by,
            'columns' => $columns,
            'screens' => count($candidates),
            'shown' => $shown,
            'more' => $more,
            'left_out' => $byModule === [] ? null : ['total' => array_sum($byModule), 'by_module' => $byModule],
            'not_screens' => $this->notScreens($readers),
            'limits' => array_values($limits),
        ], static fn ($v): bool => $v !== null && $v !== []) + ['screens' => 0, 'shown' => []];
    }

    /**
     * The nodes that read a model: a query or a call on it (not only to write), a collection of it,
     * a relation method that returns it, and a query on its table on the connection the model uses.
     *
     * @param  array<string, array<string,mixed>>  $limits
     * @return array<int, array{id: int, key: string, type: string, line: ?int, how: string}>
     */
    private function modelReaders(string $model, array &$limits = []): array
    {
        $class = $this->node('class:'.$model);
        if ($class === null) {
            return [];
        }
        $readers = [];
        $q = $this->pdo->prepare("SELECT e.from_id, e.line, e.meta, f.key, f.type FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'calls' AND e.to_id = ? ORDER BY f.key, e.line");
        $q->execute([(int) $class['id']]);
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $members = array_values((array) ($meta['members'] ?? [$meta['member'] ?? '']));
            $reads = array_values(array_filter($members, static fn (string $m): bool => $m !== '' && ! EloquentWrites::isWrite($m)
                && ! in_array($m, self::NOT_READS, true) && ! in_array($m, EloquentWrites::EVENTS, true)));
            // A chain that ends in a write (`whereKey(...)->increment(...)`) picks the rows it writes.
            $writes = array_filter($members, static fn (string $m): bool => $m !== '' && EloquentWrites::isWrite($m));
            if ($reads === [] || $writes !== [] || ($meta['callable'] ?? false)) {
                continue;
            }
            $readers[] = ['id' => (int) $row['from_id'], 'key' => (string) $row['key'], 'type' => (string) $row['type'], 'line' => $row['line'] !== null ? (int) $row['line'] : null,
                'how' => self::short('class:'.$model).($meta['on'] ?? null ? ' ('.$meta['on'].')' : '').' '.implode(', ', $reads)];
        }
        // A relation method that returns the model, called anywhere.
        $calls = $this->pdo->prepare("SELECT e.from_id, e.line, f.key, f.type FROM edges e JOIN nodes f ON f.id = e.from_id WHERE +e.type = 'calls' AND e.to_id = ? ORDER BY f.key, e.line");
        foreach ($this->relationsTo($model) as $relation) {
            $calls->execute([(int) $relation['id']]);
            foreach ($calls->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $readers[] = ['id' => (int) $row['from_id'], 'key' => (string) $row['key'], 'type' => (string) $row['type'], 'line' => $row['line'] !== null ? (int) $row['line'] : null,
                    'how' => self::short((string) $relation['key']).'()'];
            }
        }
        $table = $this->pdo->prepare("SELECT t.name FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'maps_table' AND e.from_id = ? LIMIT 1");
        $table->execute([(int) $class['id']]);
        $name = $table->fetchColumn();
        if (! is_string($name)) {
            return $readers;
        }
        if (! $this->byConnection) {
            return [...$readers, ...$this->tableReaders($name)];
        }
        $connection = $this->connectionOf($model);
        if (isset($connection['unknown'])) {
            $limits['connection:'.$model] = ['kind' => 'connection_unknown', 'model' => $model, 'table' => $name, 'why' => $connection['unknown'], 'class' => $connection['class']];

            return $readers;
        }

        return [...$readers, ...$this->tableReaders($name, $connection['name'])];
    }

    /**
     * What reads a table written with DB::table(): the queries on it on the same connection, and
     * what reads the models of the table that use that connection. A model whose connection is
     * another, or cannot be read, is left out and said.
     *
     * @param  array<string, array<string,mixed>>  $limits
     * @param  list<string>  $models  the models whose readers count
     * @return array<int, array{id: int, key: string, type: string, line: ?int, how: string}>
     */
    private function tableGroupReaders(string $table, ?string $connection, array &$limits, array &$models): array
    {
        $readers = $this->tableReaders($table, $connection);
        $elsewhere = [];
        foreach ($this->modelsOf($table) as $model) {
            $of = $this->connectionOf($model);
            if (isset($of['unknown'])) {
                $limits['connection:'.$model] = ['kind' => 'connection_unknown', 'model' => $model, 'table' => $table, 'why' => $of['unknown'], 'class' => $of['class']];

                continue;
            }
            if ($of['name'] !== $connection) {
                $elsewhere[$model] = $of['name'];

                continue;
            }
            $models[] = $model;
            $readers = [...$readers, ...$this->modelReaders($model, $limits)];
        }
        if ($elsewhere !== []) {
            $limits['elsewhere'] = ['kind' => 'models_on_another_connection', 'table' => $table, 'connection' => $connection, 'models' => $elsewhere];
        }

        // modelReaders() adds the table's own queries again: once each.
        $once = [];
        foreach ($readers as $reader) {
            $once[$reader['id'].':'.$reader['line'].':'.$reader['how']] ??= $reader;
        }

        return array_values($once);
    }

    /**
     * What reads a pivot table outside its relation: the queries on it and the models that map it,
     * on the connection of its rows. Laravel reads and writes them on the connection of the related
     * model, which is the owner's when the related one names none; two models on different
     * connections are not guessed at, and neither is a model whose connection cannot be read. The
     * screens that load the relation count either way (throughPivot()).
     *
     * @param  array<string,mixed>  $pivot
     * @param  array<string, array<string,mixed>>  $limits
     * @param  list<string>  $models
     * @return array<int, array{id: int, key: string, type: string, line: ?int, how: string}>
     */
    private function pivotReaders(string $table, array $pivot, array &$limits, array &$models, ?string &$connection): array
    {
        $connection = null;
        if (isset($pivot['table_unknown'])) {
            $limits['pivot'] = ['kind' => 'pivot_table_unknown', 'relation' => $pivot['relation']];

            return [];
        }
        if (isset($pivot['qualified'])) {
            // In another database: a query on a table of that name on a connection is not on it.
            $limits['pivot'] = ['kind' => 'pivot_table_in_another_database', 'table' => $table, 'relation' => $pivot['relation']];

            return [];
        }
        $ends = ['owner' => (string) $pivot['owner'], 'related' => (string) ($pivot['related'] ?? '')];
        $of = [];
        foreach ($ends as $end => $model) {
            $of[$end] = $model === '' ? ['name' => null] : $this->connectionOf($model);
            if (isset($of[$end]['unknown'])) {
                $limits['connection:'.$model] = ['kind' => 'connection_unknown', 'model' => $model, 'table' => $table, 'why' => $of[$end]['unknown'], 'class' => $of[$end]['class']];

                return [];
            }
        }
        if ($of['related']['name'] !== null && $of['related']['name'] !== $of['owner']['name']) {
            $limits['pivot'] = ['kind' => 'pivot_models_on_other_connections', 'table' => $table, 'models' => [$ends['owner'] => $of['owner']['name'], $ends['related'] => $of['related']['name']]];

            return [];
        }
        $connection = $of['owner']['name'];

        return $this->tableGroupReaders($table, $connection, $limits, $models);
    }

    /**
     * The relations on a pivot: the one written and every relation declared on the same pivot
     * table, its inverse among them.
     *
     * @return list<string> method keys
     */
    private function pivotRelations(?string $table, string $written): array
    {
        $relations = ['method:'.$written => true];
        if ($table !== null) {
            $q = $this->pdo->prepare("SELECT key FROM nodes WHERE type = 'method' AND json_extract(meta, '$.pivot.table') = ? ORDER BY key");
            $q->execute([$table]);
            foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $key) {
                $relations[(string) $key] = true;
            }
        }

        return array_keys($relations);
    }

    /**
     * The calls to relation methods, anywhere (a method of the model that wraps one counts, and so
     * does what calls it, through screensReading()).
     *
     * @param  list<string>  $relations
     * @return array<int, array{id: int, key: string, type: string, line: ?int, how: string}>
     */
    private function relationCallers(array $relations): array
    {
        $readers = [];
        $calls = $this->pdo->prepare("SELECT e.from_id, e.line, f.key, f.type FROM edges e JOIN nodes t ON t.id = e.to_id JOIN nodes f ON f.id = e.from_id WHERE t.key = ? AND +e.type = 'calls' ORDER BY f.key, e.line");
        foreach ($relations as $relation) {
            $calls->execute([$relation]);
            foreach ($calls->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $readers[] = ['id' => (int) $row['from_id'], 'key' => (string) $row['key'], 'type' => (string) $row['type'], 'line' => $row['line'] !== null ? (int) $row['line'] : null,
                    'how' => self::short($relation).'()'];
            }
        }

        return $readers;
    }

    /**
     * The screens that load a pivot's relation, from either model: those that read the model a
     * relation is declared on and name the relation (namesRelation()), as `with('tags')` does.
     *
     * @param  list<string>  $relations
     * @param  array<string, array<string,mixed>>  $candidates
     * @return array<string, array<string,mixed>>
     */
    private function throughPivot(array $relations, array $candidates): array
    {
        foreach ($relations as $relationKey) {
            [$owner, $name] = array_pad(explode('::', substr($relationKey, 7), 2), 2, '');
            if ($name === '') {
                continue;
            }
            foreach ($this->ownerScreens($owner) as $screen => $candidate) {
                $current = $candidates[$screen] ?? null;
                if (($current !== null && $current['hops'] <= $candidate['hops']) || ! $this->namesRelation($candidate, $name)) {
                    continue;
                }
                $candidates[$screen] = [...$candidate, 'path' => [...$candidate['path'], 'relation '.self::short($relationKey)], 'relation' => $relationKey];
            }
        }

        return $candidates;
    }

    /**
     * The models that map a table (declared or by convention), once per table.
     *
     * @return list<string>
     */
    private function modelsOf(string $table): array
    {
        if (! isset($this->tableModels[$table])) {
            $q = $this->pdo->prepare("SELECT c.key FROM edges e JOIN nodes c ON c.id = e.from_id JOIN nodes t ON t.id = e.to_id WHERE e.type = 'maps_table' AND t.key = ? ORDER BY c.key");
            $q->execute(['table:'.$table]);
            $this->tableModels[$table] = array_values(array_map(static fn ($k): string => substr((string) $k, 6), $q->fetchAll(\PDO::FETCH_COLUMN)));
        }

        return $this->tableModels[$table];
    }

    /**
     * The database connection a model queries: the literal `$connection` the model, a trait of it
     * or a parent declares, null for the default one. Unknown, and why, when a class or trait of the
     * project decides it in getConnectionName() (`method`), when the declared value is no literal
     * (`value`), or when a parent class is not in the graph (`parent`).
     *
     * @return array{name: ?string, unknown?: string, class?: string}
     */
    private function connectionOf(string $model): array
    {
        if (isset($this->connections[$model])) {
            return $this->connections[$model];
        }
        $chain = $this->declarers($model);
        $found = ['name' => null];
        foreach ($chain as [$class, $meta]) {
            if (($meta['project'] ?? false) && $this->node('method:'.$class.'::getConnectionName') !== null) {
                $found = ['name' => null, 'unknown' => 'method', 'class' => $class];

                return $this->connections[$model] = $found;
            }
        }
        foreach ($chain as [$class, $meta]) {
            if ($meta === null) {
                $found = ['name' => null, 'unknown' => 'parent', 'class' => $class];
                break;
            }
            if (is_string($meta['connection'] ?? null)) {
                $found = ['name' => $meta['connection']];
                break;
            }
            if (isset($meta['connection_unknown'])) {
                $found = ['name' => null, 'unknown' => 'value', 'class' => $class];
                break;
            }
        }

        return $this->connections[$model] = $found;
    }

    /**
     * A class, its traits and its parents, in the order PHP reads a property from them, down to the
     * framework's own classes (which name no connection). A parent outside the graph ends the list
     * with no meta; a trait outside it is left out.
     *
     * @return list<array{0: string, 1: array<string,mixed>|null}>
     */
    private function declarers(string $class, bool $trait = false, int $depth = 0): array
    {
        if ($depth > 16 || str_starts_with($class, 'Illuminate\\')) {
            return [];
        }
        $meta = $this->metaOf($class);
        if ($meta === null) {
            return $trait ? [] : [[$class, null]];
        }
        $chain = [[$class, $meta]];
        foreach ((array) ($meta['traits'] ?? []) as $used) {
            $chain = [...$chain, ...$this->declarers((string) $used, true, $depth + 1)];
        }
        if (! $trait && is_string($meta['parent'] ?? null) && $meta['parent'] !== '') {
            $chain = [...$chain, ...$this->declarers($meta['parent'], false, $depth + 1)];
        }

        return $chain;
    }

    /**
     * The queries on a table through the query builder on one connection (null is the default one).
     * A query on a connection made at run time is no reader of any.
     *
     * @return array<int, array{id: int, key: string, type: string, line: ?int, how: string}>
     */
    private function tableReaders(string $table, ?string $connection = null): array
    {
        $node = $this->node('table:'.$table);
        if ($node === null) {
            return [];
        }
        $q = $this->pdo->prepare("SELECT e.from_id, e.line, e.meta, f.key, f.type FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'touches_table' AND e.to_id = ? ORDER BY f.key, e.line");
        $q->execute([(int) $node['id']]);
        $readers = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            if (($meta['op'] ?? 'query') !== 'query' || isset($meta['connection_unknown']) || ($meta['connection'] ?? null) !== $connection) {
                continue;
            }
            $readers[] = ['id' => (int) $row['from_id'], 'key' => (string) $row['key'], 'type' => (string) $row['type'], 'line' => $row['line'] !== null ? (int) $row['line'] : null,
                'how' => "table {$table}".($connection !== null ? " on {$connection}" : '')];
        }

        return $readers;
    }

    /**
     * The screens that reach these reads, each by its shortest way: a breadth-first walk up the
     * callers, `readDepth` calls at most, from every read at once.
     *
     * @param  array<int, array{id: int, key: string, type: string, line: ?int, how: string}>  $readers
     * @param  array<string, array<string,mixed>>  $limits
     * @return array<string, array<string,mixed>> screen key => candidate
     */
    private function screensReading(array $readers, array &$limits, ?int $depth = null): array
    {
        $depth ??= $this->readDepth;
        // node id => [hops, the node one call closer to the read (or null at a read), the read's how]
        $seen = [];
        $level = [];
        foreach ($readers as $reader) {
            if (! isset($seen[$reader['id']])) {
                $seen[$reader['id']] = [0, null, $reader['how'], $reader['key'], $reader['type']];
                $level[] = $reader['id'];
            }
        }
        $candidates = [];
        for ($hops = 0; $level !== [] && $hops <= $depth; $hops++) {
            $next = [];
            foreach ($level as $id) {
                [, , , $key, $type] = $seen[$id];
                foreach ($this->screensAt($id, $key, $type, $limits) as $found) {
                    $path = [...$found['lead'], ...$this->pathFrom($id, $seen)];
                    $candidate = ['screen' => $found['screen'], 'route' => $found['route'], 'name' => $found['name'], 'handler' => $found['handler'], 'hops' => $hops, 'path' => $path, 'views' => $found['views'], 'asks' => $found['asks'] ?? null, 'answers' => $found['answers'] ?? null, 'reader' => $this->readAt($id, $seen)];
                    $current = $candidates[$found['screen']] ?? null;
                    if ($current === null || [$candidate['hops'], isset($candidate['asks']) ? 1 : 0] < [$current['hops'], isset($current['asks']) ? 1 : 0]) {
                        $candidates[$found['screen']] = array_filter($candidate, static fn ($v): bool => $v !== null);
                    }
                }
                if ($hops === $depth || $type === 'file') {
                    continue;
                }
                $this->callers->execute([$id, RouteEffects::MIN_CONFIDENCE]);
                foreach ($this->callers->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $caller = (int) $row['from_id'];
                    if (! isset($seen[$caller])) {
                        $seen[$caller] = [$hops + 1, $id, null, (string) $row['key'], (string) $row['type']];
                        $next[] = $caller;
                    }
                }
            }
            $level = $next;
        }

        return $candidates;
    }

    /**
     * The screens a node is the entry of: a GET handler that serves one, a GET handler a screen asks
     * for, and a view a screen is drawn from.
     *
     * @param  array<string, array<string,mixed>>  $limits
     * @return array<int, array{screen: string, route: string, name: string, handler: string, views: string[], lead: string[], asks?: string, answers?: string}>
     */
    private function screensAt(int $id, string $key, string $type, array &$limits): array
    {
        $found = [];
        if ($type === 'file') {
            foreach ($this->screensDrawingFile($id) as $screen) {
                $found[] = [...$screen, 'lead' => ['view '.substr($key, 5)]];
            }

            return $found;
        }
        if ($type !== 'method') {
            return [];
        }
        $this->routesOf->execute([$id]);
        foreach ($this->routesOf->fetchAll(\PDO::FETCH_ASSOC) as $route) {
            if ($this->verbOf($route) !== 'GET') {
                continue;
            }
            $screens = $this->screensServing((int) $route['id']);
            foreach ($screens as $screen) {
                $found[] = [...$this->screenRow($screen, (string) $route['key'], $key), 'lead' => [substr((string) $route['key'], 6)]];
            }
            if ($screens !== []) {
                continue;
            }
            // A GET that is no screen goes up to the screens that ask for it.
            $asking = $this->screensAsking((int) $route['id']);
            foreach ($asking as $screen) {
                $found[] = [...$screen, 'lead' => [substr($screen['route'], 6), 'asks '.substr((string) $route['key'], 6)], 'asks' => (string) $route['key'], 'answers' => $key];
            }
            if ($asking === []) {
                $scripts = $this->scriptsRequesting((int) $route['id']);
                if ($scripts !== []) {
                    $limits['scripts:'.$route['key']] = ['kind' => 'script_screen_unknown', 'route' => (string) $route['key'], 'files' => $scripts];
                }
            }
        }

        return $found;
    }

    /**
     * @param  array{id: int, key: string, name: string}  $screen
     * @return array{screen: string, route: string, name: string, handler: string, views: string[]}
     */
    private function screenRow(array $screen, string $routeKey, ?string $handler = null): array
    {
        $node = $this->node($screen['key']);
        $meta = json_decode((string) ($node['meta'] ?? '{}'), true) ?? [];
        $views = array_values(array_unique(array_filter([$meta['view'] ?? null, ...array_column((array) ($meta['views'] ?? []), 'name')])));

        return [
            'screen' => $screen['key'],
            'route' => $routeKey,
            'name' => (string) ($meta['route_name'] ?? substr($routeKey, 6)),
            'handler' => (string) ($handler ?? $meta['handler'] ?? ''),
            'views' => $views,
        ];
    }

    /** @return list<array{id: int, key: string, name: string}> */
    private function screensServing(int $routeId): array
    {
        if (! isset($this->screensOf[$routeId])) {
            $q = $this->pdo->prepare("SELECT s.id, s.key, s.name FROM edges e JOIN nodes s ON s.id = e.from_id WHERE +e.type = 'served_by' AND e.to_id = ? AND s.type = 'screen' ORDER BY s.key");
            $q->execute([$routeId]);
            $this->screensOf[$routeId] = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'key' => (string) $r['key'], 'name' => (string) $r['name']], $q->fetchAll(\PDO::FETCH_ASSOC));
        }

        return $this->screensOf[$routeId];
    }

    /**
     * The screens that ask for a route: a button, link or form of theirs sends it, or a view they are
     * drawn from names it.
     *
     * @return array<int, array{screen: string, route: string, name: string, handler: string, views: string[]}>
     */
    private function screensAsking(int $routeId): array
    {
        if (isset($this->asking[$routeId])) {
            return $this->asking[$routeId];
        }
        $screens = [];
        $q = $this->pdo->prepare(
            "SELECT DISTINCT s.id, s.key, s.name FROM edges sub JOIN edges h ON h.to_id = sub.from_id AND h.type = 'has_action'
             JOIN nodes s ON s.id = h.from_id WHERE sub.type = 'submits_to' AND sub.to_id = ? AND s.type = 'screen' ORDER BY s.key",
        );
        $q->execute([$routeId]);
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $screens[(string) $row['key']] = ['id' => (int) $row['id'], 'key' => (string) $row['key'], 'name' => (string) $row['name']];
        }
        $files = $this->pdo->prepare("SELECT DISTINCT e.from_id FROM edges e JOIN nodes f ON f.id = e.from_id WHERE +e.type = 'links_route' AND e.to_id = ? AND f.type = 'file' ORDER BY f.key");
        $files->execute([$routeId]);
        foreach ($files->fetchAll(\PDO::FETCH_COLUMN) as $fileId) {
            foreach ($this->screensDrawingFile((int) $fileId) as $screen) {
                $screens[$screen['screen']] ??= ['id' => 0, 'key' => $screen['screen'], 'name' => ''];
            }
        }
        $rows = [];
        foreach ($screens as $screen) {
            $served = $this->pdo->prepare("SELECT r.key FROM edges e JOIN nodes r ON r.id = e.to_id WHERE e.type = 'served_by' AND e.from_id = (SELECT id FROM nodes WHERE key = ?) ORDER BY r.key LIMIT 1");
            $served->execute([$screen['key']]);
            $routeKey = $served->fetchColumn();
            if (is_string($routeKey)) {
                $rows[] = $this->screenRow($screen, $routeKey);
            }
        }

        return $this->asking[$routeId] = $rows;
    }

    /**
     * The screens drawn from a Blade file: those that display a view it declares, or a view that
     * includes it (not as a layout), however deep.
     *
     * @return array<int, array{screen: string, route: string, name: string, handler: string, views: string[]}>
     */
    private function screensDrawingFile(int $fileId): array
    {
        $views = $this->pdo->prepare("SELECT e.to_id FROM edges e JOIN nodes v ON v.id = e.to_id WHERE e.type = 'declares' AND e.from_id = ? AND v.type = 'view'");
        $views->execute([$fileId]);
        $frontier = array_map('intval', $views->fetchAll(\PDO::FETCH_COLUMN));
        $all = array_fill_keys($frontier, true);
        $parents = $this->pdo->prepare("SELECT from_id FROM edges WHERE type = 'includes' AND to_id = ? AND COALESCE(json_extract(meta, '$.directive'), '') != 'extends'");
        for ($i = 0; $frontier !== [] && $i < 12; $i++) {
            $next = [];
            foreach ($frontier as $view) {
                $parents->execute([$view]);
                foreach ($parents->fetchAll(\PDO::FETCH_COLUMN) as $parent) {
                    if (! isset($all[(int) $parent])) {
                        $all[(int) $parent] = true;
                        $next[] = (int) $parent;
                    }
                }
            }
            $frontier = $next;
        }
        $rows = [];
        $screens = $this->pdo->prepare(
            "SELECT s.id, s.key, s.name, r.key AS route FROM edges d JOIN nodes s ON s.id = d.from_id
             JOIN edges sb ON sb.from_id = s.id AND sb.type = 'served_by' JOIN nodes r ON r.id = sb.to_id
             WHERE d.type = 'displays' AND d.to_id = ? AND s.type = 'screen' ORDER BY s.key",
        );
        foreach (array_keys($all) as $view) {
            $screens->execute([$view]);
            foreach ($screens->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $rows[(string) $row['key']] = $this->screenRow(['id' => (int) $row['id'], 'key' => (string) $row['key'], 'name' => (string) $row['name']], (string) $row['route']);
            }
        }
        ksort($rows);

        return array_values($rows);
    }

    /** @return string[] the script files that request a route */
    private function scriptsRequesting(int $routeId): array
    {
        $q = $this->pdo->prepare("SELECT DISTINCT substr(f.key, 6) FROM edges e JOIN nodes f ON f.id = e.from_id WHERE +e.type = 'requests' AND e.to_id = ? ORDER BY 1");
        $q->execute([$routeId]);

        return array_map('strval', $q->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The way from a node down to the read: each method on it, and the read last.
     *
     * @param  array<int, array{0: int, 1: ?int, 2: ?string, 3: string, 4: string}>  $seen
     * @return string[]
     */
    private function pathFrom(int $id, array $seen): array
    {
        $path = [];
        for ($i = 0, $at = $id; $at !== null && $i <= $this->readDepth + 1; $i++) {
            [, $closer, $how, $key, $type] = $seen[$at];
            if ($type !== 'file') {
                $path[] = self::short($key);
            }
            if ($closer === null) {
                $path[] = (string) $how;
            }
            $at = $closer;
        }

        return $path;
    }

    /**
     * What reads a model without reaching a screen in `readDepth` calls, by what it reaches: a
     * command, a job, a listener, another route (one that writes, or a GET no screen asks for), or
     * nothing (`service`). A read that reaches a screen is not here, even if it reaches more.
     *
     * @param  array<int, array{id: int, key: string, type: string, line: ?int, how: string}>  $readers
     * @return array<string, int>
     */
    private function notScreens(array $readers): array
    {
        $counts = [];
        $done = [];
        foreach ($readers as $reader) {
            if (isset($done[$reader['id']])) {
                continue;
            }
            $done[$reader['id']] = true;
            $bits = $this->reaches($reader['id'], $reader['type'], $this->readDepth);
            if ($bits & 1) {
                continue;
            }
            $kind = match (true) {
                (bool) ($bits & 2) => 'command',
                (bool) ($bits & 4) => 'job',
                (bool) ($bits & 8) => 'listener',
                (bool) ($bits & 16) => 'route',
                default => 'service',
            };
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        }
        if ($counts !== []) {
            $counts = ['reads' => array_sum($counts), ...$counts];
        }

        return $counts;
    }

    /**
     * What a node reaches going up its callers, `budget` calls at most, as bits: 1 a screen, 2 a
     * command, 4 a job, 8 a listener, 16 another route.
     */
    private function reaches(int $id, string $type, int $budget): int
    {
        $memo = $id.':'.$budget;
        if (isset($this->reach[$memo])) {
            return $this->reach[$memo];
        }
        $this->reach[$memo] = 0;
        $bits = 0;
        if ($type === 'file') {
            $bits |= $this->screensDrawingFile($id) !== [] ? 1 : 0;
        } elseif ($type === 'method') {
            $node = $this->nodeById($id);
            $this->routesOf->execute([$id]);
            foreach ($this->routesOf->fetchAll(\PDO::FETCH_ASSOC) as $route) {
                $screen = $this->verbOf($route) === 'GET' && ($this->screensServing((int) $route['id']) !== [] || $this->screensAsking((int) $route['id']) !== []);
                $bits |= $screen ? 1 : 16;
            }
            $class = $node !== null && preg_match('/^method:(.+)::([^:]+)$/', (string) $node['key'], $m) === 1 ? $m[1] : null;
            if ($class !== null) {
                if ($this->extendsClass($class, self::COMMAND)) {
                    $bits |= 2;
                } elseif ($this->implementsInterface($class, self::SHOULD_QUEUE) || $this->usesTrait($class, 'Illuminate\Foundation\Bus\Dispatchable')) {
                    $bits |= 4;
                } elseif ($this->listens($class)) {
                    $bits |= 8;
                }
            }
        }
        if ($budget > 0 && $type !== 'file' && ! ($bits & 1)) {
            $this->callers->execute([$id, RouteEffects::MIN_CONFIDENCE]);
            foreach ($this->callers->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $bits |= $this->reaches((int) $row['from_id'], (string) $row['type'], $budget - 1);
                if ($bits & 1) {
                    break;
                }
            }
        }

        return $this->reach[$memo] = $bits;
    }

    /**
     * The written columns a screen names: in a view it is drawn from (and what they include), in the
     * handler of its route, or in the handler of the JSON it asks for, read as a property or an array
     * key, or named to a call that takes values out (`->sum('stock_level')`, `->get(['name',
     * 'gross_weight'])`).
     *
     * @param  array<string,mixed>  $candidate
     * @param  string[]  $columns
     * @return string[]
     */
    private function columnsShown(array $candidate, array $columns): array
    {
        $text = $this->screenText($candidate);
        $taken = [];
        if (preg_match_all('/->(?:sum|avg|average|max|min|pluck|value|select|addSelect|get|only|implode)\(([^()]*)\)/', $text, $calls) > 0) {
            foreach ($calls[1] as $arguments) {
                preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]/', $arguments, $names);
                $taken += array_fill_keys($names[1], true);
            }
        }
        $shown = [];
        foreach ($columns as $column) {
            // Read off an object or an array (`$bin->check_date`, `$row['check_date']`, `data.check_date`),
            // not the name of a form field the user fills in (`name="check_note"`, `old('check_note')`).
            if (isset($taken[$column]) || preg_match('/(?:->|\.|\[\s*[\'"])'.preg_quote($column, '/').'(?![A-Za-z0-9_])/', $text) === 1) {
                $shown[] = $column;
            }
        }

        return $shown;
    }

    /**
     * The text a screen shows from: the views it is drawn from and what they include, the handler of
     * its route and the handler of the JSON it asks for.
     *
     * @param  array<string,mixed>  $candidate
     */
    private function screenText(array $candidate): string
    {
        $key = json_encode([$candidate['views'], $candidate['handler'], $candidate['answers'] ?? null]);
        if (! isset($this->texts[$key])) {
            $text = '';
            foreach ($this->viewClosure($candidate['views']) as $path) {
                $text .= $this->read($path)."\n";
            }
            $text .= $this->methodText($candidate['handler']);
            if (isset($candidate['answers'])) {
                $text .= "\n".$this->methodText((string) $candidate['answers']);
            }
            $this->texts[$key] = $text;
        }

        return $this->texts[$key];
    }

    /**
     * The screens that read a model through a relation of another one: a screen that reads the other
     * model (`Bin`) and names the relation (`moves`, which returns the model) off an object
     * (`$bin->moves`) or to a call that loads it (`with('moves')`, `load('moves')`, `withCount(...)`),
     * in its views, its handler or the method that reads the other model. One relation, not a chain
     * of them (`$move->shelf` off a move read through `$bin->moves`).
     *
     * @param  array<string, array<string,mixed>>  $candidates
     * @return array<string, array<string,mixed>>
     */
    private function throughRelations(string $model, array $candidates): array
    {
        foreach (array_column($this->relationsTo($model), 'key') as $relationKey) {
            [$owner, $name] = array_pad(explode('::', substr((string) $relationKey, 7), 2), 2, '');
            if ($owner === $model || $name === '') {
                continue;
            }
            foreach ($this->ownerScreens($owner) as $screen => $candidate) {
                $current = $candidates[$screen] ?? null;
                if (($current !== null && $current['hops'] <= $candidate['hops']) || ! $this->namesRelation($candidate, $name)) {
                    continue;
                }
                $candidates[$screen] = [...$candidate, 'path' => [...$candidate['path'], 'relation '.self::short((string) $relationKey)], 'relation' => (string) $relationKey];
            }
        }

        return $candidates;
    }

    /**
     * The relation methods that return a model (`relation<many,hasMany,Model>`), read from the graph
     * once for every model.
     *
     * @return list<array{id: int, key: string}>
     */
    private function relationsTo(string $model): array
    {
        if ($this->relations === null) {
            $this->relations = [];
            $q = $this->pdo->query("SELECT id, key, json_extract(meta, '$.return') AS r FROM nodes WHERE type = 'method' AND json_extract(meta, '$.return') LIKE 'relation<%' ORDER BY key");
            foreach ($q !== false ? $q->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
                if (preg_match('/,([^,<>]+)>$/', (string) $row['r'], $m) === 1) {
                    $this->relations[$m[1]][] = ['id' => (int) $row['id'], 'key' => (string) $row['key']];
                }
            }
        }

        return $this->relations[$model] ?? [];
    }

    /**
     * The screens that read a model themselves, once per model.
     *
     * @return array<string, array<string,mixed>>
     */
    private function ownerScreens(string $owner): array
    {
        if (! isset($this->owners[$owner])) {
            $limits = [];
            $this->owners[$owner] = $this->screensReading($this->modelReaders($owner), $limits, min($this->readDepth, self::RELATION_DEPTH));
        }

        return $this->owners[$owner];
    }

    /**
     * Whether a screen names a relation: off an object (`$bin->moves`, not the call `$bin->moves()`)
     * or as the first part of a name a loading call takes (`with('moves')`, `with('moves.shelf')`,
     * `load(['moves' => ...])`, `withCount('moves')`).
     *
     * @param  array<string,mixed>  $candidate
     */
    private function namesRelation(array $candidate, string $relation): bool
    {
        $reader = (string) ($candidate['reader'] ?? '');
        foreach ([[json_encode([$candidate['views'], $candidate['handler'], $candidate['answers'] ?? null]), fn (): string => $this->screenText($candidate)], [$reader, fn (): string => $this->methodText($reader)]] as [$key, $text]) {
            if (! isset($this->named[$key])) {
                $body = $text();
                // Most texts do not have the name at all: look for it before reading the names.
                if (! str_contains($body, $relation)) {
                    continue;
                }
                $this->named[$key] = self::namesIn($body);
            }
            if (isset($this->named[$key][$relation])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names a text reads off an object (`->moves`, not `->moves()`) and the first part of the
     * names it gives a loading call (`with('moves.shelf')`, `load(['moves' => ...])`), read up to the
     * parenthesis that closes the call, not what the chain does after it. A `->with()` on a view or
     * a redirect (`view(...)->with('moves', ...)`, `redirect()->with('error', ...)`) gives a name to
     * the data of a view or to a flash message, not to a relation: it is not read.
     *
     * @return array<string, true>
     */
    private static function namesIn(string $text): array
    {
        preg_match_all('/->([A-Za-z_][A-Za-z0-9_]*)(?![A-Za-z0-9_(])/', $text, $properties);
        $names = array_fill_keys($properties[1], true);
        if (preg_match_all('/\b(with|load|loadMissing|withCount|withSum|withAvg|withMin|withMax|withExists|loadCount|loadSum)\s*\(/', $text, $calls, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($calls[0] as $i => [$call, $at]) {
                if ($calls[1][$i][0] === 'with' && self::onResponse($text, $at)) {
                    continue;
                }
                preg_match_all('/[\'"]([A-Za-z_][A-Za-z0-9_]*)(?:[.:][^\'"]*)?[\'"]/', self::arguments($text, $at + strlen($call)), $loaded);
                $names += array_fill_keys($loaded[1], true);
            }
        }

        return $names;
    }

    /**
     * What a call takes, at its own level: from just after its opening parenthesis to the one that
     * closes it, without what goes inside a call or a closure among its arguments (`'moves' => fn ($q)
     * => $q->where('kind', ...)` gives `'moves'`), nor the parentheses inside strings. At most 2,000
     * bytes, for a call that never closes.
     */
    private static function arguments(string $text, int $from): string
    {
        $depth = 1;
        $braces = 0;
        $quote = null;
        $own = '';
        $end = min(strlen($text), $from + 2000);
        for ($i = $from; $i < $end; $i++) {
            $char = $text[$i];
            $keep = $depth === 1 && $braces === 0;
            if ($quote !== null) {
                if ($char === '\\') {
                    $char .= $text[++$i] ?? '';
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && --$depth === 0) {
                return $own;
            } elseif ($char === '{') {
                $braces++;
            } elseif ($char === '}') {
                $braces = max(0, $braces - 1);
            }
            if ($keep) {
                $own .= $char;
            }
        }

        return $own;
    }

    /**
     * Whether the call at an offset is chained on a view or a redirect (`view('x')->with(`,
     * `redirect()->route('y')->with(`, `back()->with(`), read in the statement it is in, with what
     * every call before it takes left out.
     */
    private static function onResponse(string $text, int $at): bool
    {
        $before = substr($text, max(0, $at - 2000), min($at, 2000));
        $start = max((int) strrpos($before, ';'), (int) strrpos($before, '{'), (int) strrpos($before, '}'));
        $chain = rtrim(substr($before, $start));
        if (! str_ends_with($chain, '->')) {
            return false;
        }
        $chain = (string) preg_replace('/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/s', "''", $chain);
        do {
            $chain = (string) preg_replace('/\((?:[^()]|\(\))+\)/', '()', $chain, -1, $count);
        } while ($count > 0);

        return preg_match('/(?<![A-Za-z0-9_$>:\\\\])(?:view|redirect|back|to_route|response\(\)\s*->\s*view|View::[A-Za-z_]+|Redirect::[A-Za-z_]+)\(\)(?:\s*->\s*[A-Za-z_][A-Za-z0-9_]*\(\))*\s*->$/', $chain) === 1;
    }

    /**
     * The read a walk up the callers started at, for a node it reached.
     *
     * @param  array<int, array{0: int, 1: ?int, 2: ?string, 3: string, 4: string}>  $seen
     */
    private function readAt(int $id, array $seen): string
    {
        for ($i = 0, $at = $id; $i <= $this->readDepth + 1; $i++) {
            [, $closer, , $key] = $seen[$at];
            if ($closer === null) {
                return $key;
            }
            $at = $closer;
        }

        return '';
    }

    /**
     * The files of these views and of every view they include, not their layouts.
     *
     * @param  string[]  $views
     * @return string[]
     */
    private function viewClosure(array $views): array
    {
        $paths = [];
        $frontier = [];
        foreach ($views as $view) {
            $node = $this->node('view:'.$view);
            if ($node !== null) {
                $frontier[] = (int) $node['id'];
            }
        }
        $seen = array_fill_keys($frontier, true);
        $includes = $this->pdo->prepare("SELECT to_id FROM edges WHERE type = 'includes' AND from_id = ? AND COALESCE(json_extract(meta, '$.directive'), '') != 'extends'");
        $file = $this->pdo->prepare("SELECT f.path FROM edges e JOIN nodes n ON n.id = e.from_id JOIN files f ON f.id = n.file_id WHERE +e.type = 'declares' AND e.to_id = ? ORDER BY e.from_id LIMIT 1");
        for ($i = 0; $frontier !== [] && $i < 12; $i++) {
            $next = [];
            foreach ($frontier as $view) {
                $file->execute([$view]);
                $path = $file->fetchColumn();
                if (is_string($path)) {
                    $paths[] = $path;
                }
                $includes->execute([$view]);
                foreach ($includes->fetchAll(\PDO::FETCH_COLUMN) as $child) {
                    if (! isset($seen[(int) $child])) {
                        $seen[(int) $child] = true;
                        $next[] = (int) $child;
                    }
                }
            }
            $frontier = $next;
        }

        return $paths;
    }

    /** The lines of a method: from its own line to the line before the next one of its file. */
    private function methodText(string $key): string
    {
        return $this->methodTexts[$key] ??= $this->readMethod($key);
    }

    private function readMethod(string $key): string
    {
        $node = $key !== '' ? $this->node($key) : null;
        if ($node === null || $node['file_id'] === null || $node['line'] === null) {
            return '';
        }
        $path = $this->pdo->prepare('SELECT path FROM files WHERE id = ?');
        $path->execute([(int) $node['file_id']]);
        $file = $path->fetchColumn();
        if (! is_string($file)) {
            return '';
        }
        $next = $this->pdo->prepare("SELECT MIN(line) FROM nodes WHERE file_id = ? AND type IN ('method', 'function') AND line > ?");
        $next->execute([(int) $node['file_id'], (int) $node['line']]);
        $end = $next->fetchColumn();
        $lines = explode("\n", $this->read($file));
        $from = (int) $node['line'] - 1;

        return implode("\n", array_slice($lines, $from, $end !== null && $end !== false ? (int) $end - 1 - $from : null));
    }

    private function read(string $path): string
    {
        if (! array_key_exists($path, $this->files)) {
            $full = rtrim($this->projectRoot, '/').'/'.$path;
            $this->files[$path] = is_file($full) ? (string) file_get_contents($full) : '';
        }

        return $this->files[$path];
    }

    /**
     * The module the start is in, for the order: the folder of its controller under `Controllers`
     * (`Admin\Orders`), or the route name without its last part when the controllers are not in
     * folders.
     */
    private function moduleOf(string $handler, string $routeName): string
    {
        if (preg_match('/^method:(.+)::[^:]+$/', $handler, $m) === 1) {
            $class = $m[1];
            $at = strrpos($class, '\Controllers\\');
            if ($at !== false) {
                $inside = substr($class, $at + strlen('\Controllers\\'));
                $folder = strrpos($inside, '\\');
                if ($folder !== false) {
                    return substr($inside, 0, $folder);
                }
            }
        }
        $dot = strrpos($routeName, '.');

        return $dot === false ? '' : substr($routeName, 0, $dot);
    }

    /**
     * The module a screen is counted under: the module it belongs to, or its controller's folder.
     *
     * @param  array<string,mixed>  $candidate
     */
    private function screenModule(array $candidate): string
    {
        $q = $this->pdo->prepare("SELECT m.name FROM edges e JOIN nodes m ON m.id = e.to_id WHERE e.type = 'belongs_to_module' AND e.from_id = (SELECT id FROM nodes WHERE key = ?) ORDER BY m.name LIMIT 1");
        $q->execute([$candidate['screen']]);
        $module = $q->fetchColumn();
        if (is_string($module) && $module !== '') {
            return $module;
        }
        $folder = $this->moduleOf($candidate['handler'], $candidate['name']);

        return $folder !== '' ? $folder : '(none)';
    }

    /**
     * The buttons, links and forms that send a route, with their screens.
     *
     * @return array<int, array{action: string, label: ?string, screen: ?string, via: ?string}>
     */
    private function actionsSending(int $routeId): array
    {
        $q = $this->pdo->prepare(
            "SELECT a.id, a.key, a.meta, e.meta AS edge_meta FROM edges e JOIN nodes a ON a.id = e.from_id
             WHERE e.type = 'submits_to' AND e.to_id = ? AND a.type = 'action' ORDER BY a.key",
        );
        $q->execute([$routeId]);
        $out = [];
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $edge = json_decode((string) ($row['edge_meta'] ?? '{}'), true) ?? [];
            $out[] = ['action' => (string) $row['key'], 'label' => $meta['label'] ?? $meta['id'] ?? null, 'screen' => $this->screenOfAction((int) $row['id']), 'via' => $edge['via'] ?? null];
        }

        return $out;
    }

    private function screenOfAction(int $actionId): ?string
    {
        $q = $this->pdo->prepare("SELECT s.key FROM edges e JOIN nodes s ON s.id = e.from_id WHERE +e.type = 'has_action' AND e.to_id = ? ORDER BY s.key LIMIT 1");
        $q->execute([$actionId]);
        $key = $q->fetchColumn();

        return is_string($key) ? $key : null;
    }

    /** @param array<string,mixed> $route */
    private function verbOf(array $route): string
    {
        $methods = (array) ((json_decode((string) ($route['meta'] ?? '{}'), true) ?? [])['methods'] ?? []);

        return in_array('GET', $methods, true) ? 'GET' : (string) ($methods[0] ?? 'GET');
    }

    /**
     * The verb a button, link or form sends to a route: the one it says (a form's `method`, a
     * call's), when the route takes it; else the route's (GET when it takes GET).
     *
     * @param  array<string,mixed>  $edge  the submits_to edge's meta
     */
    private function verbSent(string $routeMeta, array $edge): string
    {
        $methods = (array) ((json_decode($routeMeta !== '' ? $routeMeta : '{}', true) ?? [])['methods'] ?? []);
        $said = strtoupper((string) ($edge['method'] ?? ''));

        return $said !== '' && in_array($said, $methods, true) ? $said : $this->verbOf(['meta' => $routeMeta]);
    }

    /** @param array<string,mixed> $route */
    private function routeName(array $route): ?string
    {
        $name = (json_decode((string) ($route['meta'] ?? '{}'), true) ?? [])['name'] ?? null;

        return is_string($name) ? $name : null;
    }

    private function listens(string $class): bool
    {
        $q = $this->pdo->prepare("SELECT 1 FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'listens' AND f.key = ? LIMIT 1");
        $q->execute(['class:'.$class]);

        return $q->fetchColumn() !== false;
    }

    /**
     * How many models have each column, and up to how many a distinctive one has: the
     * DISTINCTIVE_PERCENTILE of the column names, by how many models have each. A name every model
     * has (the timestamps, in a small application) is left out of that count and is never
     * distinctive. Only the application's own models count, each with the columns modelColumns()
     * finds.
     *
     * @return array{models: array<string, int>, count: int, at_most: int, without_fillable: int, from_graph: int}
     */
    private function distinctive(): array
    {
        if ($this->distinctive === null) {
            $models = [];
            $count = 0;
            $withoutFillable = 0;
            $fromGraph = 0;
            $q = $this->pdo->query("SELECT DISTINCT n.key FROM edges e JOIN nodes n ON n.id = e.from_id WHERE e.type = 'maps_table' AND n.type = 'class' ORDER BY n.key");
            foreach ($q !== false ? $q->fetchAll(\PDO::FETCH_COLUMN) : [] as $key) {
                $class = substr((string) $key, 6);
                if (($this->metaOf($class)['project'] ?? false) !== true) {
                    continue;
                }
                $declared = $this->modelColumns($class);
                $count++;
                $withoutFillable += $declared['from'] === 'casts' ? 1 : 0;
                $fromGraph += in_array($declared['from'], ['changed', 'missing'], true) ? 1 : 0;
                foreach ($declared['columns'] as $column => $_) {
                    $models[$column] = ($models[$column] ?? 0) + 1;
                }
            }
            $shares = array_values(array_filter($models, static fn (int $n): bool => $n < $count));
            sort($shares);
            $at = $shares === [] ? 0 : $shares[intdiv(count($shares) * self::DISTINCTIVE_PERCENTILE + 99, 100) - 1];
            $this->distinctive = ['models' => $models, 'count' => $count, 'at_most' => $at, 'without_fillable' => $withoutFillable, 'from_graph' => $fromGraph];
        }

        return $this->distinctive;
    }

    /**
     * The columns a model declares: its `$fillable`, read from its file now, the casts and docblock
     * properties the graph keeps, the keys of a `casts()` method, `created_at` and `updated_at`
     * unless `$timestamps = false`, and `deleted_at` with SoftDeletes. `from` says where the list
     * came from: `fillable`; `casts` for a model with no `$fillable` (one with `$guarded`, say),
     * whose columns are only its casts and docblock; and `changed` or `missing` when its file
     * changed since the build or is gone, so only what the graph keeps counts, with the timestamps.
     *
     * @return array{columns: array<string, true>, from: string}
     */
    private function modelColumns(string $class): array
    {
        if (! isset($this->modelColumns[$class])) {
            $meta = $this->metaOf($class) ?? [];
            $columns = [];
            foreach (is_array($meta['props'] ?? null) ? $meta['props'] : [] as $name => $prop) {
                if (in_array(is_array($prop) ? ($prop['source'] ?? null) : null, ['cast', 'docblock'], true)) {
                    $columns[(string) $name] = true;
                }
            }
            $node = $this->node('class:'.$class);
            $file = false;
            if ($node !== null && $node['file_id'] !== null) {
                $q = $this->pdo->prepare('SELECT path, hash FROM files WHERE id = ?');
                $q->execute([(int) $node['file_id']]);
                $file = $q->fetch(\PDO::FETCH_ASSOC);
            }
            $full = is_array($file) ? rtrim($this->projectRoot, '/').'/'.$file['path'] : '';
            $text = '';
            if (! is_array($file) || ! is_file($full)) {
                $from = 'missing';
            } else {
                $text = $this->read((string) $file['path']);
                $from = in_array((string) $file['hash'], [hash('xxh128', $text), hash('sha1', $text)], true) ? 'casts' : 'changed';
            }
            if ($from === 'changed') {
                $text = '';
            }
            if (preg_match('/\$fillable\s*=\s*\[(.*?)\]\s*;/s', $text, $m) === 1) {
                preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]/', $m[1], $names);
                $columns += array_fill_keys($names[1], true);
                $from = 'fillable';
            }
            if (preg_match('/function\s+casts\s*\(\s*\)[^{]*\{(.*?)\n\s*\}/s', $text, $m) === 1) {
                preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]\s*=>/', $m[1], $names);
                $columns += array_fill_keys($names[1], true);
            }
            if (preg_match('/\$timestamps\s*=\s*false/', $text) !== 1) {
                $columns += ['created_at' => true, 'updated_at' => true];
            }
            if ($this->usesTrait($class, 'Illuminate\Database\Eloquent\SoftDeletes')) {
                $columns['deleted_at'] = true;
            }
            $this->modelColumns[$class] = ['columns' => $columns, 'from' => $from];
        }

        return $this->modelColumns[$class];
    }

    /** @return array<string,mixed>|null */
    private function metaOf(string $class): ?array
    {
        if (! array_key_exists($class, $this->classMeta)) {
            $node = $this->node('class:'.$class);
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
        if (in_array($trait, array_map('strval', (array) ($meta['traits'] ?? [])), true)) {
            return true;
        }
        $parent = $meta['parent'] ?? null;

        return is_string($parent) && $this->usesTrait($parent, $trait, $depth + 1);
    }

    /** @return array<string,mixed>|null */
    private function node(string $key): ?array
    {
        $this->byKey->execute([$key]);
        $row = $this->byKey->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private function nodeById(int $id): ?array
    {
        $this->byId->execute([$id]);
        $row = $this->byId->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Whether a list of conditions starts with another one.
     *
     * @param  array<int, array<string,mixed>>  $list
     * @param  array<int, array<string,mixed>>  $prefix
     */
    private static function startsWith(array $list, array $prefix): bool
    {
        return array_slice($list, 0, count($prefix)) == $prefix;
    }

    /** `Class::method` without the namespace, from a key or a class. */
    private static function short(string $key): string
    {
        $key = preg_replace(['/^(?:method|class|function|external):/', '/@\d+-\d+/'], '', $key) ?? $key;
        [$class, $member] = array_pad(explode('::', $key, 2), 2, null);
        $at = strrpos($class, '\\');
        $base = $at === false ? $class : substr($class, $at + 1);

        return $member === null ? $base : $base.'::'.$member;
    }
}
