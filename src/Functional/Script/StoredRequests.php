<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Mapin\Extract\Js\JsExtractor;
use Mapin\Graph\Key;
use Mapin\Store\SqliteStore;

/**
 * The requests of each script file as the JavaScript extractor stored them: its `requests` edges
 * (file, line, route) and the requests whose URL starts with a caller's value, kept on the file
 * node (`js.prefixed_requests`).
 */
final class StoredRequests implements ScriptRequests
{
    /** @var array<string, array<int, array{line: int, route: string, verb: ?string, url: ?string}>> */
    private array $in = [];

    /** @var array<string, array<int, array<string,mixed>>> */
    private array $prefixed = [];

    private ?JsExtractor $matcher = null;

    public function __construct(private readonly SqliteStore $store) {}

    public function in(string $path): array
    {
        if (isset($this->in[$path])) {
            return $this->in[$path];
        }
        $stmt = $this->store->pdo()->prepare(
            "SELECT e.line, t.key, e.meta FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
             WHERE f.key = ? AND e.type = 'requests' AND t.type = 'route' ORDER BY e.line, t.key",
        );
        $stmt->execute([Key::file($path)]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $out[] = ['line' => (int) $row['line'], 'route' => (string) $row['key'], 'verb' => $meta['verb'] ?? null, 'url' => $meta['url'] ?? null];
        }

        return $this->in[$path] = $out;
    }

    public function prefixedIn(string $path): array
    {
        if (isset($this->prefixed[$path])) {
            return $this->prefixed[$path];
        }
        $node = $this->store->findNodeByKey(Key::file($path));
        $meta = $node !== null ? (json_decode((string) ($node['meta'] ?? '{}'), true) ?? []) : [];
        $list = $meta['js']['prefixed_requests'] ?? [];

        return $this->prefixed[$path] = is_array($list) ? array_values(array_filter($list, static fn ($r): bool => is_array($r) && isset($r['line'], $r['lead'], $r['url']))) : [];
    }

    public function route(string $url, ?string $verb, int $runtime): ?string
    {
        $found = ($this->matcher ??= new JsExtractor)->routeFor($url, $verb, $runtime, $this->store);

        return is_string($found) ? $found : null;
    }
}
