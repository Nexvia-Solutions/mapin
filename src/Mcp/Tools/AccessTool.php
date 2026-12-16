<?php

declare(strict_types=1);

namespace Mapin\Mcp\Tools;

use Mapin\Mcp\ToolSpec;
use Mapin\Query\Query;

final class AccessTool implements ToolSpec
{
    public function __construct(private readonly Query $query) {}

    public function name(): string
    {
        return 'access';
    }

    public function description(): string
    {
        return 'What protects each route: the permissions, modules and roles it asks for, and where each check is (middleware, handler, one method away). One route by name, URL or key, or the list filtered to the unprotected ones, the ones that change data, or a URL prefix.';
    }

    public function arguments(): array
    {
        return [
            'route' => ['type' => 'string', 'required' => false, 'description' => 'Route name, URL or path, or route key ("POST /orders"). Omit to list.'],
            'only' => ['type' => 'string', 'required' => false, 'description' => '`unprotected`, `protected` or `all` (default), when listing'],
            'writes' => ['type' => 'boolean', 'required' => false, 'description' => 'Only routes that change data (POST, PUT, PATCH, DELETE)'],
            'prefix' => ['type' => 'string', 'required' => false, 'description' => 'Only routes whose URL starts with this'],
            'limit' => ['type' => 'integer', 'required' => false, 'description' => 'Most routes to return when listing (default 200)'],
        ];
    }

    public function handle(array $arguments): array
    {
        $result = $this->query->access([
            'route' => isset($arguments['route']) ? (string) $arguments['route'] : null,
            'only' => isset($arguments['only']) ? (string) $arguments['only'] : null,
            'writes' => (bool) ($arguments['writes'] ?? false),
            'prefix' => isset($arguments['prefix']) ? (string) $arguments['prefix'] : null,
            'limit' => (int) ($arguments['limit'] ?? 200),
        ]);

        return $this->query->envelope('access', $arguments, $result);
    }
}
