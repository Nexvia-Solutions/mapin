<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

use Mapin\Graph\RouteShape;
use Mapin\Store\SqliteStore;

/** The stored routes, indexed by name and by URI shape, to work out where a form or a link goes. */
final class RouteIndex
{
    /** @var array<string,string> */
    private array $byName = [];

    /** @var array<string, array<int, array{key:string, methods:string[]}>> */
    private array $byShape = [];

    public function __construct(SqliteStore $store)
    {
        $rows = $store->pdo()->query("SELECT key, meta FROM nodes WHERE type = 'route' ORDER BY key");
        foreach ($rows !== false ? $rows->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true) ?? [];
            $name = $meta['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $this->byName[$name] ??= $row['key'];
            }
            $uri = (string) preg_replace('/^\S+\s+\//', '', $row['key'], 1);
            $this->byShape[self::shape($uri)][] = ['key' => $row['key'], 'methods' => array_map('strval', (array) ($meta['methods'] ?? []))];
        }
    }

    /**
     * @param  array{route: ?string, path: ?string}|null  $target
     * @param  bool  $anyVerb  the verb is not known: a path matches when one route of that shape exists, whatever its verb
     * @return array{key: string, via: string}|null the route node and how it was found; null when nothing matches or two routes do
     */
    public function resolve(?array $target, ?string $method, bool $anyVerb = false): ?array
    {
        if ($target === null) {
            return null;
        }
        if ($target['route'] !== null) {
            $key = $this->byName[$target['route']] ?? null;

            return $key !== null ? ['key' => $key, 'via' => 'route_name'] : null;
        }
        $candidates = $this->byShape[self::shape((string) $target['path'])] ?? [];
        $method = strtoupper($method ?? 'GET');
        $matching = $anyVerb ? $candidates : array_values(array_filter($candidates, static fn (array $c): bool => in_array($method, $c['methods'], true)));
        if (count($matching) === 1) {
            return ['key' => $matching[0]['key'], 'via' => 'uri'];
        }

        return null;
    }

    private static function shape(string $uri): string
    {
        return RouteShape::of($uri);
    }
}
