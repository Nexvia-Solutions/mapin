<?php

declare(strict_types=1);

namespace Mapin\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\Tool;
use Mapin\Mcp\Adapters\AccessToolAdapter;
use Mapin\Mcp\Adapters\CalleesToolAdapter;
use Mapin\Mcp\Adapters\CallersToolAdapter;
use Mapin\Mcp\Adapters\CommunitiesToolAdapter;
use Mapin\Mcp\Adapters\DocsToolAdapter;
use Mapin\Mcp\Adapters\EffectsToolAdapter;
use Mapin\Mcp\Adapters\FindToolAdapter;
use Mapin\Mcp\Adapters\HubsToolAdapter;
use Mapin\Mcp\Adapters\ImpactToolAdapter;
use Mapin\Mcp\Adapters\JourneyToolAdapter;
use Mapin\Mcp\Adapters\ModelToolAdapter;
use Mapin\Mcp\Adapters\NodeToolAdapter;
use Mapin\Mcp\Adapters\PathToolAdapter;
use Mapin\Mcp\Adapters\RouteToolAdapter;
use Mapin\Mcp\Adapters\ScreenToolAdapter;
use Mapin\Mcp\Adapters\SkeletonToolAdapter;
use Mapin\Mcp\Adapters\StatsToolAdapter;
use Mapin\Mcp\Adapters\UnresolvedToolAdapter;
use Mapin\Mcp\Adapters\ViewToolAdapter;
use Mapin\Support\PackageVersion;

final class MapinServer extends Server
{
    protected string $name = 'Mapin';

    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->version = PackageVersion::current() ?? $this->version;

        // The standalone host (SPEC.md section 9.1) reads a project without booting it, and the
        // project is often not a Laravel application at all.
        if (function_exists('config') && config('mapin.boot') === false) {
            $this->instructions = <<<'MARKDOWN'
                Mapin is a queryable code graph for this project, read from its files without running
                it: the code and the documentation it indexes, and how they connect. Every tool answers
                with `found: false` and ranked `suggestions` rather than a guess when nothing matches
                exactly - do not treat a suggestion as the answer. Every response also carries a `graph`
                block reporting how stale the indexed data is against the current commit; a build runs
                with the host's `build` command (`mapin-docker build`).
                MARKDOWN;
        }
    }

    protected string $instructions = <<<'MARKDOWN'
        Mapin is a queryable code graph for this Laravel application: dependency injection, container
        bindings, routes, views, Eloquent relations, and how they connect. Every tool answers with
        `found: false` and ranked `suggestions` rather than a guess when nothing matches exactly - do
        not treat a suggestion as the answer. Every response also carries a `graph` block reporting how
        stale the indexed data is against the current commit; a build runs with `php artisan mapin:build`.
        MARKDOWN;

    /** @var array<int, class-string<Tool>> */
    protected array $tools = [
        FindToolAdapter::class,
        NodeToolAdapter::class,
        CallersToolAdapter::class,
        CalleesToolAdapter::class,
        ImpactToolAdapter::class,
        PathToolAdapter::class,
        RouteToolAdapter::class,
        ScreenToolAdapter::class,
        AccessToolAdapter::class,
        EffectsToolAdapter::class,
        JourneyToolAdapter::class,
        SkeletonToolAdapter::class,
        ViewToolAdapter::class,
        ModelToolAdapter::class,
        UnresolvedToolAdapter::class,
        StatsToolAdapter::class,
        DocsToolAdapter::class,
        HubsToolAdapter::class,
        CommunitiesToolAdapter::class,
    ];
}
