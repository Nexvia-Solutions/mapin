<?php

declare(strict_types=1);

namespace Mapin\Extract\Contracts;

use Illuminate\Container\Container;
use Illuminate\Routing\Router;
use Mapin\Extract\Blade\ViewRoots;

final class ExtractionContext
{
    /**
     * @param  array<string,string>  $viewRoots  where views live and the prefix each place gives
     *                                           their names (ViewRoots::fromFinder()), longest first
     */
    public function __construct(
        public readonly string $projectRoot,
        public readonly bool $booted,
        public readonly ?Router $router = null,
        public readonly ?Container $container = null,
        public readonly array $viewRoots = ViewRoots::DEFAULT,
    ) {}
}
