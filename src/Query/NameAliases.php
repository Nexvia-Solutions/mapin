<?php

declare(strict_types=1);

namespace Mapin\Query;

use Mapin\Graph\NodeType;
use Mapin\Store\SqliteStore;

/**
 * The exact ways a developer names a node other than its key or its own `name` (SPEC.md section
 * 1.26), for Query::find(). Real usage showed `found: false` coming back for things the graph held
 * under a different spelling: `CartController::getCatalogSnapshot` (a method node's name is just
 * `getCatalogSnapshot`), `backend.admin.products.edit` (a route node's name is `GET /admin/...`,
 * the route name lives in its meta), `module.access` (the middleware nodes are named
 * `module.access:some_arg`), `Api\V1\AuthController` (a class node's name is the whole FQCN).
 *
 * Every rule is an equality or a segment-aligned suffix test, so a hit is something the search term
 * identifies, not a look-alike. Each row comes back carrying `matched_by`, the name of the rule, so
 * a caller can see why it was returned and a term that fits two rules (a dotted name that is both
 * a route name and a view name) yields both, labelled, instead of one guessed at.
 */
final class NameAliases
{
    public const CLASS_METHOD = 'class_method';

    public const FQCN = 'fqcn';

    public const NAMESPACE_SUFFIX = 'namespace_suffix';

    public const ROUTE_NAME = 'route_name';

    public const ROUTE_URI = 'route_uri';

    public const MIDDLEWARE_ALIAS = 'middleware_alias';

    public const COMMAND_SIGNATURE = 'command_signature';

    public function __construct(private readonly SqliteStore $store) {}

    /**
     * @return array<int, array<string,mixed>> node rows, each with a `matched_by` entry; one row per node
     */
    public function resolve(string $name, ?NodeType $type = null): array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }

        $found = [];
        $add = function (string $rule, NodeType $ofType, array $rows) use (&$found, $type): void {
            if ($type !== null && $type !== $ofType) {
                return;
            }
            foreach ($rows as $row) {
                $found[$row['key']] ??= [...$row, 'matched_by' => $rule];
            }
        };

        // Class::method, Class@method (the route-action spelling), optionally with trailing ().
        if (preg_match('/^\\\\?([A-Za-z_][\w\\\\]*)(?:::|@)([A-Za-z_]\w*)(?:\(\))?$/', $name, $m) === 1) {
            $add(self::CLASS_METHOD, NodeType::Method, $this->store->findMethodsOfClass($m[1], $m[2]));
        }

        if (str_contains($name, '\\')) {
            $bare = ltrim($name, '\\');
            // "\App\Models\Book", the way a leading-backslash FQCN is written in code.
            if ($bare !== $name) {
                $add(self::FQCN, NodeType::ClassLike, array_values(array_filter(
                    $this->store->findNodes($bare, NodeType::ClassLike),
                    static fn (array $r): bool => $r['name'] === $bare,
                )));
            }
            $add(self::NAMESPACE_SUFFIX, NodeType::ClassLike, $this->store->findClassesByNamespaceSuffix($bare));
        }

        $add(self::ROUTE_NAME, NodeType::Route, $this->store->findRoutesNamed($name));

        // A bare word is far more likely a class or method than a one-segment URI, so a URI needs a
        // slash to count as one. A space means it is the "GET /uri" spelling, which is a route's own name.
        if (str_contains($name, '/') && ! str_contains($name, ' ')) {
            $add(self::ROUTE_URI, NodeType::Route, $this->store->findRoutesWithUri($name));
        }

        $add(self::MIDDLEWARE_ALIAS, NodeType::Middleware, $this->store->findMiddlewareByAlias($name));

        if (preg_match('/^[A-Za-z][\w:.-]*$/', $name) === 1) {
            $add(self::COMMAND_SIGNATURE, NodeType::ClassLike, $this->commandsNamed($name));
        }

        return array_values($found);
    }

    /**
     * The command name is the first word of `$signature` ("emails:send {user} {--queue}").
     *
     * @return array<int, array<string,mixed>>
     */
    private function commandsNamed(string $command): array
    {
        $matches = [];
        foreach ($this->store->findClassesDeclaringSignature() as $row) {
            $meta = json_decode((string) ($row['meta'] ?? '{}'), true);
            $signature = is_array($meta) && is_string($meta['signature'] ?? null) ? trim($meta['signature']) : '';
            $first = preg_split('/\s+/', $signature, 2)[0] ?? '';
            if ($first === $command) {
                $matches[] = $row;
            }
        }

        return $matches;
    }
}
