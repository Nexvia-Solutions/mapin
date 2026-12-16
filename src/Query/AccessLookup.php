<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Functional\FunctionalLayer;
use Mapin\Store\SqliteStore;

/**
 * The `access` tool (SPEC.md section 6.1): what protects each route, read from the analysis the
 * functional layer stored at the last build (RouteAccessAnalyzer). One route by name, URL or key,
 * or the list, filtered to the routes nothing protects, to the routes that change data, or to a
 * URL prefix. It answers from the stored analysis and never re-reads the code.
 */
final class AccessLookup
{
    private const WRITE_METHODS_EXCLUDED = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private readonly SqliteStore $store) {}

    /**
     * @param  array{route?: ?string, only?: ?string, writes?: bool, prefix?: ?string, limit?: int}  $args
     */
    public function lookup(array $args): QueryResult
    {
        $raw = $this->store->getMeta(FunctionalLayer::ACCESS_META_KEY);
        if ($raw === null) {
            return QueryResult::notFound();
        }
        /** @var array<int, array<string,mixed>> $routes */
        $routes = (json_decode($raw, true) ?? [])['routes'] ?? [];

        $route = isset($args['route']) ? trim((string) $args['route']) : '';
        if ($route !== '') {
            return $this->one($routes, $route);
        }

        $only = (string) ($args['only'] ?? 'all');
        $prefix = isset($args['prefix']) ? '/'.trim((string) $args['prefix'], '/') : null;
        $limit = max(1, (int) ($args['limit'] ?? 200));

        $matching = [];
        foreach ($routes as $record) {
            if ($only === 'unprotected' && $record['protected']) {
                continue;
            }
            if ($only === 'protected' && ! $record['protected']) {
                continue;
            }
            if (($args['writes'] ?? false) && ! $this->isWrite($record)) {
                continue;
            }
            if ($prefix !== null && ! str_starts_with($record['uri'], $prefix)) {
                continue;
            }
            $matching[] = $record;
        }

        return QueryResult::found([
            'summary' => $this->summary($routes),
            'filters' => ['only' => $only, 'writes' => (bool) ($args['writes'] ?? false), 'prefix' => $prefix],
            'matching' => count($matching),
            'truncated' => count($matching) > $limit,
            'routes' => array_slice($matching, 0, $limit),
            'unclassified_middleware' => $this->unclassified($routes),
        ], confidence: 1.0);
    }

    /** @param array<int, array<string,mixed>> $routes */
    private function one(array $routes, string $input): QueryResult
    {
        $path = '/'.trim(preg_replace('/^[A-Z|]+\s+/', '', $input) ?? $input, '/');
        $method = preg_match('/^([A-Z]+)\s+\//', $input, $m) === 1 ? $m[1] : null;

        $hits = [];
        foreach ($routes as $record) {
            $matches = $record['route'] === $input || $record['name'] === $input || $record['uri'] === $path;
            if ($matches && ($method === null || in_array($method, $record['methods'] ?? [$record['method']], true))) {
                $hits[] = $record;
            }
        }
        if (count($hits) === 1) {
            return QueryResult::found(['route' => $hits[0]], confidence: 1.0);
        }
        if (count($hits) > 1) {
            return QueryResult::notFound(array_map(static fn (array $r): array => ['key' => $r['route'], 'score' => 1.0], array_slice($hits, 0, 10)));
        }

        return QueryResult::notFound();
    }

    /** @param array<string,mixed> $record */
    private function isWrite(array $record): bool
    {
        return array_diff($record['methods'] ?? [$record['method']], self::WRITE_METHODS_EXCLUDED) !== [];
    }

    /**
     * @param  array<int, array<string,mixed>>  $routes
     * @return array<string,int>
     */
    private function summary(array $routes): array
    {
        $summary = ['routes' => 0, 'protected' => 0, 'unprotected' => 0, 'write_routes' => 0, 'write_protected' => 0, 'write_unprotected' => 0, 'weak_only' => 0];
        foreach ($routes as $record) {
            $summary['routes']++;
            $summary[$record['protected'] ? 'protected' : 'unprotected']++;
            if ($this->isWrite($record)) {
                $summary['write_routes']++;
                $summary[$record['protected'] ? 'write_protected' : 'write_unprotected']++;
            }
            if (! $record['protected'] && $record['weak'] !== []) {
                $summary['weak_only']++;
            }
        }

        return $summary;
    }

    /**
     * Middleware no provider read and no setting classified, with how many routes carry each:
     * the list that says what Mapin could not read (SPEC.md section 4.4).
     *
     * @param  array<int, array<string,mixed>>  $routes
     * @return array<string,int>
     */
    private function unclassified(array $routes): array
    {
        $counts = [];
        foreach ($routes as $record) {
            foreach ($record['unclassified_middleware'] as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        arsort($counts);

        return $counts;
    }
}
