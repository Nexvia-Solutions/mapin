<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Functional\Slug;
use Mapin\Store\SqliteStore;

/**
 * The `screen` tool (SPEC.md section 6.1): what the user sees at one place of the application,
 * reached by whichever name the asker has - a route name, a URL, the screen's title, the text of a
 * menu entry or a menu path - and answered with the technical sheet of that screen.
 *
 * Every rule is an equality test, applied in the order of the list in resolve(). The first rule
 * that matches anything decides; when it matches more than one screen the answer is "not found,
 * here are the candidates", the same way a bare URI with several methods is in `route`. Nothing
 * here guesses: a look-alike only ever comes back as a labelled suggestion.
 */
final class ScreenLookup
{
    public function __construct(private readonly SqliteStore $store) {}

    public function lookup(string $input): QueryResult
    {
        $input = trim($input);
        if ($input === '') {
            return QueryResult::notFound();
        }

        [$rule, $screenKeys] = $this->resolve($input);
        $screenKeys = array_values(array_unique($screenKeys));

        if (count($screenKeys) === 1) {
            return QueryResult::found([...$this->sheet($screenKeys[0]), 'matched_by' => $rule], confidence: 1.0);
        }
        if (count($screenKeys) > 1) {
            return QueryResult::notFound(array_map(static fn (string $key): array => ['key' => $key, 'score' => 1.0], array_slice($screenKeys, 0, 10)));
        }

        return QueryResult::notFound($this->suggestions($input));
    }

    /** @return array{0: string, 1: string[]} the rule that matched, and the screen keys it matched */
    private function resolve(string $input): array
    {
        // 1. A key: `screen:...`, or a `menu:...` key (every screen the item opens).
        if (str_starts_with($input, 'screen:')) {
            $node = $this->store->findNodeByKey($input);

            return ['key', $node !== null ? [$input] : []];
        }
        if (str_starts_with($input, 'menu:')) {
            return ['menu_key', $this->screensOpenedBy([$input])];
        }

        // 2. A route name.
        $byName = array_map(static fn (array $r): string => $r['key'], $this->store->findRoutesNamed($input));
        $screens = $this->screensServedBy($byName);
        if ($screens !== []) {
            return ['route_name', $screens];
        }

        // 3. A URL, a path, or "GET /path".
        $path = $this->pathOf($input);
        if ($path !== null) {
            $screens = $this->screensForPath($path);
            if ($screens !== []) {
                return ['url', $screens];
            }
            $screens = $this->screensForPathPattern($path);
            if ($screens !== []) {
                return ['url_pattern', $screens];
            }
        }

        // 4. The screen's own title.
        $wanted = Slug::normalize($input);
        $titled = [];
        foreach ($this->nodesOfType('screen') as $row) {
            $title = json_decode((string) ($row['meta'] ?? '{}'), true)['title'] ?? null;
            if (is_string($title) && Slug::normalize($title) === $wanted) {
                $titled[] = $row['key'];
            }
        }
        if ($titled !== []) {
            return ['title', $titled];
        }

        // 5. A menu entry: its label, or its path written "Purchases > Invoices".
        $segments = array_values(array_filter(array_map(Slug::normalize(...), preg_split('/\s*(?:>|›|→)\s*/u', $input) ?: [])));
        $items = [];
        foreach ($this->nodesOfType('menu_item') as $row) {
            $path = json_decode((string) ($row['meta'] ?? '{}'), true)['path'] ?? [];
            $normalized = array_map(Slug::normalize(...), (array) $path);
            if ($segments !== [] && array_slice($normalized, -count($segments)) === $segments) {
                $items[] = $row['key'];
            }
        }
        if ($items !== []) {
            $screens = $this->screensOpenedBy($items);
            if ($screens !== []) {
                return ['menu_label', $screens];
            }
        }

        return ['', []];
    }

    /** @return array<string,mixed> */
    private function sheet(string $screenKey): array
    {
        $node = $this->store->findNodeByKey($screenKey);
        $meta = json_decode((string) ($node['meta'] ?? '{}'), true) ?? [];
        $pdo = $this->store->pdo();

        $menu = $pdo->prepare(
            "SELECT m.key, m.meta FROM edges e JOIN nodes m ON m.id = e.from_id
             WHERE e.type = 'opens' AND e.to_id = ? ORDER BY m.key",
        );
        $menu->execute([$node['id']]);
        $menuPaths = [];
        foreach ($menu->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $itemMeta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $menuPaths[] = ['menu_item' => $row['key'], 'path' => $itemMeta['path'] ?? []];
        }

        $related = static function (\PDO $pdo, string $edgeType, int $id): array {
            $stmt = $pdo->prepare('SELECT t.key, t.name, t.meta, e.meta AS edge_meta FROM edges e JOIN nodes t ON t.id = e.to_id WHERE e.type = ? AND e.from_id = ? ORDER BY t.key');
            $stmt->execute([$edgeType, $id]);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        };

        $route = $related($pdo, 'served_by', (int) $node['id'])[0] ?? null;
        $routeMeta = $route !== null ? (json_decode((string) ($route['meta'] ?? '{}'), true) ?? []) : [];

        $handler = null;
        if (is_string($meta['handler'] ?? null)) {
            $stmt = $pdo->prepare('SELECT nodes.key, nodes.name, nodes.line, files.path FROM nodes LEFT JOIN files ON files.id = nodes.file_id WHERE nodes.key = ?');
            $stmt->execute([$meta['handler']]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row !== false) {
                $class = preg_replace('/^method:(.*)::[^:]+$/', '$1', $row['key']);
                $handler = [
                    'controller' => $class,
                    'method' => $row['name'],
                    'file' => $row['path'],
                    'line' => $row['line'] !== null ? (int) $row['line'] : null,
                ];
            }
        }

        return [
            'key' => $screenKey,
            'title' => $meta['title'] ?? null,
            'title_source' => $meta['title_source'] ?? null,
            'uri' => $meta['uri'] ?? null,
            'route_name' => $meta['route_name'] ?? null,
            'route' => $route['key'] ?? null,
            'menu_paths' => $menuPaths,
            'modules' => array_map(static fn (array $r): string => substr($r['key'], strlen('module:')), $related($pdo, 'belongs_to_module', (int) $node['id'])),
            'permissions' => array_map(static fn (array $r): array => [
                'name' => substr($r['key'], strlen('permission:')),
                'source' => (json_decode((string) ($r['edge_meta'] ?? '{}'), true) ?? [])['source'] ?? null,
                'mechanisms' => (json_decode((string) ($r['edge_meta'] ?? '{}'), true) ?? [])['mechanisms'] ?? [],
            ], $related($pdo, 'requires_permission', (int) $node['id'])),
            'roles' => array_map(static fn (array $r): string => substr($r['key'], strlen('role:')), $related($pdo, 'requires_role', (int) $node['id'])),
            'view' => $meta['view'] ?? null,
            'views' => $meta['views'] ?? [],
            'layout' => $meta['layout'] ?? null,
            'handler' => $handler,
            'middleware' => $routeMeta['middleware'] ?? [],
            'source' => $meta['source'] ?? null,
        ];
    }

    /** @return array<int, array{key: string, score: float}> */
    private function suggestions(string $input): array
    {
        $found = [];
        foreach ($this->store->findNodes($input) as $row) {
            if (in_array($row['type'], ['screen', 'menu_item'], true)) {
                $found[$row['key']] = ['key' => $row['key'], 'score' => 0.6];
            }
        }
        foreach ($this->store->findNodes($input) as $row) {
            if ($row['type'] === 'route') {
                foreach ($this->screensServedBy([$row['key']]) as $screenKey) {
                    $found[$screenKey] ??= ['key' => $screenKey, 'score' => 0.6];
                }
            }
        }

        return array_slice(array_values($found), 0, 5);
    }

    /** @return array<int, array<string,mixed>> */
    private function nodesOfType(string $type): array
    {
        $stmt = $this->store->pdo()->prepare('SELECT key, name, meta FROM nodes WHERE type = ? ORDER BY key');
        $stmt->execute([$type]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param  string[]  $routeKeys
     * @return string[]
     */
    private function screensServedBy(array $routeKeys): array
    {
        $found = [];
        $stmt = $this->store->pdo()->prepare("SELECT s.key FROM edges e JOIN nodes s ON s.id = e.from_id JOIN nodes r ON r.id = e.to_id WHERE e.type = 'served_by' AND r.key = ?");
        foreach ($routeKeys as $routeKey) {
            $stmt->execute([$routeKey]);
            array_push($found, ...$stmt->fetchAll(\PDO::FETCH_COLUMN));
        }

        return $found;
    }

    /**
     * @param  string[]  $menuKeys
     * @return string[]
     */
    private function screensOpenedBy(array $menuKeys): array
    {
        $found = [];
        $stmt = $this->store->pdo()->prepare("SELECT s.key FROM edges e JOIN nodes s ON s.id = e.to_id JOIN nodes m ON m.id = e.from_id WHERE e.type = 'opens' AND m.key = ?");
        foreach ($menuKeys as $menuKey) {
            $stmt->execute([$menuKey]);
            array_push($found, ...$stmt->fetchAll(\PDO::FETCH_COLUMN));
        }

        return $found;
    }

    /** The path part of a URL, "GET /x", or a bare "/x"; null for something that is not a path at all. */
    private function pathOf(string $input): ?string
    {
        if (preg_match('/^(?:GET|HEAD)\s+(\S+)$/i', $input, $m) === 1) {
            $input = $m[1];
        }
        if (! str_contains($input, '/') && ! preg_match('#^https?://#i', $input)) {
            return null;
        }
        $path = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $input) === 1 ? $input : 'http://host/'.ltrim($input, '/'), PHP_URL_PATH);

        return is_string($path) ? trim($path, '/') : null;
    }

    /** @return string[] */
    private function screensForPath(string $path): array
    {
        $routes = $this->store->findRoutesWithUri($path);
        $keys = [];
        foreach ($routes as $route) {
            if (str_starts_with((string) $route['key'], 'route:GET ')) {
                $keys[] = $route['key'];
            }
        }

        return $this->screensServedBy($keys);
    }

    /**
     * A concrete URL (`admin/orders/15/edit`) against the screens whose URI has parameters
     * (`admin/orders/{order}/edit`). The match with the fewest parameters wins; a tie is ambiguity.
     *
     * @return string[]
     */
    private function screensForPathPattern(string $path): array
    {
        $candidates = [];
        foreach ($this->nodesOfType('screen') as $row) {
            $uri = trim((string) ((json_decode((string) ($row['meta'] ?? '{}'), true) ?? [])['uri'] ?? ''), '/');
            if (! str_contains($uri, '{')) {
                continue;
            }
            $regex = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($uri, '#')).'$#';
            if (preg_match($regex, $path) === 1) {
                $candidates[$row['key']] = substr_count($uri, '{');
            }
        }
        if ($candidates === []) {
            return [];
        }
        asort($candidates);
        $best = reset($candidates);

        return array_keys(array_filter($candidates, static fn (int $params): bool => $params === $best));
    }
}
