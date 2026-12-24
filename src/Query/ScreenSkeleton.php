<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Functional\Surface\Text;
use Mapin\Functional\Translation\Translations;
use Mapin\Store\SqliteStore;

/**
 * The skeleton of a screen's sheet (SPEC.md section 4.5): everything the graph knows about what
 * the screen shows and where it leads, in one document that never changes unless the screen does.
 *
 * It is what a model (or a person) writes the sheet from, and it carries a fingerprint so a sheet
 * written from it can be told apart from a stale one. Two rules make that work:
 *
 * - It is deterministic: the same graph gives the same bytes. Every list has a fixed order (the
 *   order on the page for fields and actions, the key for everything else) and no time, id, file
 *   path or line number is in it.
 * - It holds only what a user of the screen can see or reach. Where in the code a field was found
 *   (which partial, which line) is in the graph for whoever asks, and is left out here, so moving
 *   a field between partials does not make a sheet stale.
 */
final class ScreenSkeleton
{
    public const SCHEMA_VERSION = 2;

    /** A list of neighbours longer than this is cut; the total is always reported. */
    private const MAX_NEIGHBOURS = 50;

    /** Effect kinds `on_save` lists, in this order. */
    private const EFFECT_KINDS = ['writes', 'tables', 'events', 'jobs', 'observers', 'hooks', 'mails', 'notifications', 'http', 'redirects', 'messages'];

    /**
     * @param  int  $effectsDepth  how far `on_save` walks from a route's handler (mapin.effects.depth)
     * @param  int  $effectsListed  how many effects of each kind `on_save` lists (mapin.effects.listed)
     * @param  ?Translations  $messages  the language of the messages `on_save` shows, when no other was asked for
     */
    public function __construct(
        private readonly SqliteStore $store,
        private readonly ?Translations $translations = null,
        private readonly int $effectsDepth = RouteEffects::DEPTH,
        private readonly int $effectsListed = 8,
        private readonly ?Translations $messages = null,
    ) {}

    /**
     * @param  array<string,mixed>  $sheet  the answer of ScreenLookup for the screen
     * @return array<string,mixed>
     */
    public function build(array $sheet): array
    {
        $pdo = $this->store->pdo();
        $screenKey = (string) $sheet['key'];
        $node = $this->store->findNodeByKey($screenKey);
        $meta = json_decode((string) ($node['meta'] ?? '{}'), true) ?? [];
        $screenId = (int) ($node['id'] ?? 0);

        $limits = [];
        foreach ((array) ($meta['limits'] ?? []) as $limit) {
            $limits[] = ['kind' => (string) $limit['kind'], 'detail' => (string) $limit['detail']];
        }
        usort($limits, static fn (array $a, array $b): int => [$a['kind'], $a['detail']] <=> [$b['kind'], $b['detail']]);

        $builtLocale = is_string($meta['surface_locale'] ?? null) ? $meta['surface_locale'] : null;
        $locale = $builtLocale;
        if ($this->translations !== null) {
            $locale = $this->translations->locale();
            if ($builtLocale !== null && $locale !== $builtLocale) {
                // Only text written as a translation key can change language; the rest was written in one.
                $limits[] = ['kind' => 'locale', 'detail' => "texts written as literal words in the views stay as written; only translation keys are shown in {$locale}"];
            }
        }

        $forms = [];
        foreach ((array) ($meta['forms'] ?? []) as $form) {
            $forms[] = array_filter([
                'index' => $form['index'],
                'id' => $form['id'] ?? null,
                'method' => $form['method'],
                'route' => $form['target_route'] ?? null,
                'route_name' => $form['target_name'] ?? null,
                'path' => $form['target_path'] ?? null,
                'fields' => $form['fields'],
            ], static fn ($v): bool => $v !== null);
        }

        $fields = [];
        foreach ($this->children($screenId, 'has_field') as $row) {
            $fields[] = $this->field($row['key'], $row['meta']);
        }
        $actions = [];
        foreach ($this->children($screenId, 'has_action') as $row) {
            $actions[] = $this->action($row['key'], (int) $row['id'], $row['meta']);
        }

        $identity = [
            'key' => $screenKey,
            'title' => $sheet['title'] ?? null,
            'uri' => $sheet['uri'] ?? null,
            'route_name' => $sheet['route_name'] ?? null,
            'view' => $sheet['view'] ?? null,
            'layout' => $sheet['layout'] ?? null,
            'controller' => $sheet['handler']['controller'] ?? null,
            'method' => $sheet['handler']['method'] ?? null,
            'source' => $sheet['source'] ?? null,
            'menu_paths' => array_map(static fn (array $m): array => array_map('strval', (array) $m['path']), (array) ($sheet['menu_paths'] ?? [])),
        ];
        $access = [
            'modules' => array_values($sheet['modules'] ?? []),
            'permissions' => array_map(static fn (array $p): array => array_filter(['name' => $p['name'], 'source' => $p['source'] ?? null], static fn ($v): bool => $v !== null), (array) ($sheet['permissions'] ?? [])),
        ];
        $connections = $this->connections($screenKey, $screenId, $meta);
        $onSave = $this->onSave($actions);

        $skeleton = [
            'schema_version' => self::SCHEMA_VERSION,
            'locale' => $locale,
            'screen' => $this->nonNull($identity),
            'access' => $access,
            'forms' => $forms,
            'fields' => $fields,
            'actions' => $actions,
            'connections' => $connections,
            'on_save' => $onSave,
            'limits' => $limits,
        ];

        $sections = [
            'screen' => $skeleton['screen'],
            'access' => $access,
            'fields' => ['forms' => $forms, 'fields' => $fields, 'limits' => $limits],
            'actions' => $actions,
            'connections' => $connections,
            'on_save' => $onSave,
        ];
        $skeleton['fingerprint'] = [
            'algorithm' => 'sha256, first 16 hex digits, of the skeleton without this block and with keys sorted',
            'skeleton' => $this->hash([...$skeleton, 'fingerprint' => null]),
            'sections' => array_map(fn (array $s): string => $this->hash($s), $sections),
        ];

        return $skeleton;
    }

    /** @return array<int, array{id:int, key:string, meta:array<string,mixed>}> */
    private function children(int $screenId, string $edgeType): array
    {
        $stmt = $this->store->pdo()->prepare(
            'SELECT n.id, n.key, n.meta FROM edges e JOIN nodes n ON n.id = e.to_id
             WHERE e.type = ? AND e.from_id = ?
             ORDER BY COALESCE(json_extract(n.meta, \'$.order\'), 0), n.key',
        );
        $stmt->execute([$edgeType, $screenId]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'key' => $r['key'], 'meta' => json_decode((string) ($r['meta'] ?? '{}'), true) ?? []], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param  array<string,mixed>  $m
     * @return array<string,mixed>
     */
    private function field(string $key, array $m): array
    {
        $options = [];
        foreach ((array) ($m['options'] ?? []) as $o) {
            $options[] = ['value' => (string) $o['value'], 'label' => $this->text($o, 'label') ?? (string) $o['value']];
        }

        return $this->nonNull([
            'key' => $key,
            'name' => $m['name'] ?? null,
            'type' => $m['type'],
            'label' => $this->text($m, 'label'),
            'label_source' => $m['label_source'] ?? null,
            'label_candidate' => $this->text($m, 'label_candidate'),
            'required' => (bool) ($m['required'] ?? false),
            'required_source' => $m['required_source'] ?? null,
            'placeholder' => $this->text($m, 'placeholder'),
            'help' => $this->text($m, 'help'),
            'options' => $options === [] ? null : $options,
            'options_dynamic' => ($m['options_dynamic'] ?? false) ? true : null,
            'multiple' => ($m['multiple'] ?? false) ? true : null,
            'section' => $this->text($m, 'section'),
            'form' => $m['form'] ?? null,
            'repeated' => ($m['in_loop'] ?? false) ? true : null,
            // A field a script draws only under a condition: the condition, as written in the code.
            'shown_when' => ($m['conditions'] ?? []) !== [] ? array_values((array) $m['conditions']) : null,
        ]);
    }

    /**
     * @param  array<string,mixed>  $m
     * @return array<string,mixed>
     */
    private function action(string $key, int $id, array $m): array
    {
        $stmt = $this->store->pdo()->prepare("SELECT t.key, e.meta FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = 'submits_to' AND e.from_id = ? ORDER BY e.id");
        $stmt->execute([$id]);
        $routes = [];
        $possible = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            // What a script's handler only may reach (after a state change, through a hook, one
            // value of several) is listed apart, never as where the action goes.
            if (($meta['possible'] ?? false) === true) {
                $possible[] = (string) $row['key'];
            } else {
                $routes[] = (string) $row['key'];
            }
        }
        $declared = $m['data_targets'][0] ?? [];
        $script = (array) ($m['script'] ?? []);

        return $this->nonNull([
            'key' => $key,
            'kind' => $m['kind'],
            'label' => $this->text($m, 'label'),
            'route' => $routes[0] ?? null,
            // A control a script sends to several routes (`data-url` and `data-url-prices`) goes to each.
            'routes' => count($routes) > 1 ? $routes : null,
            'route_name' => $m['target_name'] ?? $declared['route'] ?? null,
            'path' => $m['target_path'] ?? $declared['path'] ?? null,
            'method' => $m['method'] ?? null,
            'form' => $m['form'] ?? null,
            'section' => $this->text($m, 'section'),
            'implicit' => ($m['implicit'] ?? false) ? true : null,
            'by_script' => ($m['js'] ?? false) || $script !== [] ? true : null,
            'possible_routes' => $possible !== [] ? $possible : null,
            'navigates_to' => ($script['navigates'] ?? []) !== [] ? $script['navigates'] : null,
            'shown_when' => ($m['conditions'] ?? []) !== [] ? array_values((array) $m['conditions']) : null,
            'limits' => ($limits = self::actionLimits($script)) !== [] ? $limits : null,
        ]);
    }

    /**
     * What a script's handler leaves unknown, said on the action so the screen never reads as
     * complete when it is not: a handler this reader cannot find, a request whose URL starts with
     * a value it does not know, a call it did not follow.
     *
     * @param  array<string,mixed>  $script  the action's `script` meta
     * @return string[]
     */
    private static function actionLimits(array $script): array
    {
        $out = [];
        if (is_string($script['unresolved'] ?? null)) {
            $out[] = $script['unresolved'];
        }
        foreach ((array) ($script['unbound'] ?? []) as $unbound) {
            $out[] = "a request's URL starts with a value this reader does not know: {$unbound}";
        }

        return [...$out, ...array_values((array) ($script['limits'] ?? []))];
    }

    /**
     * What happens when the screen's buttons and forms send their request (SPEC.md section 4.8):
     * one entry per route that changes data, in the order its first action is on the page, with
     * the actions that send it and what it does. Where in the code each effect is written is left
     * out, like everything else in the skeleton; `mapin:effects` has it.
     *
     * @param  array<int, array<string,mixed>>  $actions
     * @return array<int, array<string,mixed>>
     */
    private function onSave(array $actions): array
    {
        $byRoute = [];
        $certain = [];
        foreach ($actions as $action) {
            $sure = $action['routes'] ?? [$action['route'] ?? null];
            foreach ([...$sure, ...($action['possible_routes'] ?? [])] as $i => $route) {
                if (! is_string($route) || preg_match('/^route:([A-Z|]+) /', $route, $m) !== 1 || array_diff(explode('|', $m[1]), ['GET', 'HEAD']) === []) {
                    continue;
                }
                $byRoute[$route][] = $action['key'];
                if ($i < count($sure)) {
                    $certain[$route] = true;
                }
            }
        }
        if ($byRoute === []) {
            return [];
        }

        $effects = new RouteEffects($this->store, $this->effectsDepth, $this->translations ?? $this->messages);
        $screens = $this->screensByRoute();
        $entries = [];
        foreach ($byRoute as $route => $actionKeys) {
            $found = $effects->forRoute($route);
            $entry = ['route' => $route, 'actions' => array_values(array_unique($actionKeys))];
            if (! isset($certain[$route])) {
                $entry['possible'] = true;
            }
            foreach (self::EFFECT_KINDS as $kind) {
                $list = array_map(fn (array $e): array => $this->effect($kind, $e, $screens), $found[$kind] ?? []);
                $list = array_values(array_unique($list, SORT_REGULAR));
                $entry[$kind] = array_slice($list, 0, $this->effectsListed);
                if (count($list) > $this->effectsListed) {
                    $entry[$kind.'_total'] = count($list);
                }
            }
            $limits = self::limitCounts($found['limits'] ?? []);
            if ($limits !== []) {
                $entry['limits'] = $limits;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * One effect as the skeleton shows it: what it is and when, without where it is written.
     *
     * @param  array<string,mixed>  $effect
     * @param  array<string, array{key: string, title: ?string}>  $screens
     * @return array<string,mixed>
     */
    private function effect(string $kind, array $effect, array $screens): array
    {
        // A hook is which event of which model it runs on: where it is written and the conditions
        // of the write that fires it are in `mapin:effects`.
        if ($kind === 'hooks') {
            return ['model' => $effect['model'], 'event' => $effect['event']];
        }
        unset($effect['in'], $effect['line'], $effect['places'], $effect['depth']);
        if ($kind === 'redirects' && isset($screens[$effect['to']])) {
            $effect['screen'] = $screens[$effect['to']]['key'];
            $effect['screen_title'] = $screens[$effect['to']]['title'];
        }
        // Here `when` keeps only the branches; the guards before the effect are counted with the
        // ones a cut left out. An effect with no `when` but a count runs after those checks, not
        // always (RouteEffects::describeWhen() says it so).
        $when = $effect['when'] ?? [];
        $branches = array_values(array_filter($when, static fn (array $c): bool => ! ($c['guard'] ?? false)));
        $effect['when'] = $branches;
        $effect['when_more_guards'] = count($when) - count($branches) + (int) ($effect['when_more_guards'] ?? 0);
        if ($branches === []) {
            unset($effect['when']);
        }
        if ($effect['when_more_guards'] === 0) {
            unset($effect['when_more_guards']);
        }

        return $this->nonNull($effect);
    }

    /**
     * What the walk of a route did not follow: `true` when there are calls past the depth (their
     * count moves with any new call down there, and `mapin:effects` has it), and counts of the
     * hooks, observers and listeners the depth left out and of the cycles it read once. Nothing
     * when it followed everything.
     *
     * @param  array<int, array<string,mixed>>  $limits  RouteEffects' `limits`
     * @return array{calls_not_followed?: true, not_followed?: int, cycles?: int}
     */
    private static function limitCounts(array $limits): array
    {
        $depth = [];
        $cycles = 0;
        foreach ($limits as $limit) {
            if ($limit['kind'] === 'depth') {
                $depth = $limit;
            } elseif ($limit['kind'] === 'cycle') {
                $cycles++;
            }
        }

        return array_filter([
            'calls_not_followed' => ((int) ($depth['calls_not_followed'] ?? 0)) > 0 ? true : null,
            'not_followed' => count((array) ($depth['not_followed'] ?? [])),
            'cycles' => $cycles,
        ]);
    }

    /** @return array<string, array{key: string, title: ?string}> route key => the screen it serves */
    private function screensByRoute(): array
    {
        $screens = [];
        foreach ($this->store->pdo()->query("SELECT r.key AS route, s.key, s.meta FROM edges e JOIN nodes s ON s.id = e.from_id JOIN nodes r ON r.id = e.to_id WHERE e.type = 'served_by' ORDER BY s.key") ?: [] as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $screens[$row['route']] ??= ['key' => (string) $row['key'], 'title' => $meta['title'] ?? null];
        }

        return $screens;
    }

    /**
     * A text of a node, in the language the skeleton was asked for when the text was written as a
     * translation key, and as it was built otherwise.
     *
     * @param  array<string,mixed>  $meta
     */
    private function text(array $meta, string $field): ?string
    {
        $template = $meta["{$field}_i18n"] ?? null;
        if ($this->translations !== null && is_string($template)) {
            $translations = $this->translations;

            return Text::renderTemplate($template, static fn (string $key): ?string => $translations->get($key));
        }
        $value = $meta[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Screens this one links to, and screens that link to it, by the links the views write.
     *
     * @param  array<string,mixed>  $meta
     * @return array<string,mixed>
     */
    private function connections(string $screenKey, int $screenId, array $meta): array
    {
        $pdo = $this->store->pdo();

        // The views a screen is made of: its main view and every view it includes (not its layout).
        $includes = [];
        foreach ($pdo->query("SELECT e.from_id, e.to_id FROM edges e WHERE e.type = 'includes' AND COALESCE(json_extract(e.meta, '\$.directive'), '') != 'extends'") ?: [] as $row) {
            $includes[(int) $row['from_id']][] = (int) $row['to_id'];
        }
        $displays = [];
        $screens = [];
        foreach ($pdo->query("SELECT e.from_id AS screen_id, s.key AS screen_key, s.name AS title, s.meta, e.to_id AS view_id FROM edges e JOIN nodes s ON s.id = e.from_id WHERE e.type = 'displays'") ?: [] as $row) {
            $displays[(int) $row['screen_id']] = (int) $row['view_id'];
            $m = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $screens[(int) $row['screen_id']] = ['key' => $row['screen_key'], 'title' => $m['title'] ?? null, 'uri' => $m['uri'] ?? null];
        }
        $closure = static function (int $viewId) use ($includes): array {
            $seen = [$viewId => true];
            $queue = [$viewId];
            while ($queue !== []) {
                $next = array_pop($queue);
                foreach ($includes[$next] ?? [] as $child) {
                    if (! isset($seen[$child])) {
                        $seen[$child] = true;
                        $queue[] = $child;
                    }
                }
            }

            return array_keys($seen);
        };

        $routeOf = $pdo->prepare("SELECT to_id FROM edges WHERE type = 'served_by' AND from_id = ?");
        $routeOf->execute([$screenId]);
        $ownRoute = $routeOf->fetchColumn();

        // Screens by the route that serves them.
        $byRoute = [];
        foreach ($pdo->query("SELECT e.from_id AS screen_id, e.to_id AS route_id FROM edges e WHERE e.type = 'served_by'") ?: [] as $row) {
            $byRoute[(int) $row['route_id']][] = (int) $row['screen_id'];
        }

        // A link a Blade view writes (`route('...')`) starts at the view's file node, which
        // shares the view's file: the views of a screen are read through their files.
        $fileOfView = [];
        foreach ($pdo->query("SELECT v.id AS view_id, f.id AS file_node FROM nodes v JOIN nodes f ON f.file_id = v.file_id AND f.type = 'file' WHERE v.type = 'view'") ?: [] as $row) {
            $fileOfView[(int) $row['view_id']] = (int) $row['file_node'];
        }

        $linksTo = [];
        if (isset($displays[$screenId])) {
            $views = $closure($displays[$screenId]);
            $ids = implode(',', array_map('intval', [...$views, ...array_values(array_intersect_key($fileOfView, array_flip($views)))]));
            foreach ($pdo->query("SELECT DISTINCT e.to_id FROM edges e WHERE e.type = 'links_route' AND e.from_id IN ({$ids})") ?: [] as $row) {
                foreach ($byRoute[(int) $row['to_id']] ?? [] as $target) {
                    $linksTo[$target] = true;
                }
            }
        }
        // A button or form of this screen that goes to another screen.
        $actionTargets = $pdo->prepare("SELECT st.to_id FROM edges ha JOIN edges st ON st.from_id = ha.to_id AND st.type = 'submits_to' WHERE ha.type = 'has_action' AND ha.from_id = ?");
        $actionTargets->execute([$screenId]);
        foreach ($actionTargets->fetchAll(\PDO::FETCH_COLUMN) as $routeId) {
            foreach ($byRoute[(int) $routeId] ?? [] as $target) {
                $linksTo[$target] = true;
            }
        }
        unset($linksTo[$screenId]);

        $reachedFrom = [];
        if ($ownRoute !== false) {
            $linking = [];
            $viewOfFile = array_flip($fileOfView);
            foreach ($pdo->query("SELECT e.from_id FROM edges e JOIN nodes f ON f.id = e.from_id WHERE e.type = 'links_route' AND f.type IN ('view', 'file') AND e.to_id = ".(int) $ownRoute) ?: [] as $row) {
                $from = (int) $row['from_id'];
                $linking[$viewOfFile[$from] ?? $from] = true;
            }
            foreach ($displays as $otherScreen => $viewId) {
                if ($otherScreen === $screenId) {
                    continue;
                }
                foreach ($closure($viewId) as $inside) {
                    if (isset($linking[$inside])) {
                        $reachedFrom[$otherScreen] = true;

                        break;
                    }
                }
            }
            foreach ($pdo->query("SELECT DISTINCT ha.from_id FROM edges st JOIN edges ha ON ha.to_id = st.from_id AND ha.type = 'has_action' WHERE st.type = 'submits_to' AND st.to_id = ".(int) $ownRoute) ?: [] as $row) {
                if ((int) $row['from_id'] !== $screenId) {
                    $reachedFrom[(int) $row['from_id']] = true;
                }
            }
        }

        $list = function (array $ids) use ($screens): array {
            $rows = [];
            foreach (array_keys($ids) as $id) {
                if (isset($screens[$id])) {
                    $rows[] = $this->nonNull($screens[$id]);
                }
            }
            usort($rows, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

            return $rows;
        };
        $to = $list($linksTo);
        $from = $list($reachedFrom);

        return [
            'links_to' => array_slice($to, 0, self::MAX_NEIGHBOURS),
            'links_to_total' => count($to),
            'reached_from' => array_slice($from, 0, self::MAX_NEIGHBOURS),
            'reached_from_total' => count($from),
        ];
    }

    /**
     * @param  array<string,mixed>  $values
     * @return array<string,mixed>
     */
    private function nonNull(array $values): array
    {
        return array_filter($values, static fn ($v): bool => $v !== null);
    }

    /** @param array<string,mixed> $value */
    private function hash(array $value): string
    {
        return substr(hash('sha256', (string) json_encode($this->sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
    }

    /** Keys sorted at every level; lists keep their order, because order is part of what a screen is. */
    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($v) => $this->sorted($v), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
