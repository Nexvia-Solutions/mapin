<?php

declare(strict_types=1);

namespace Mapin\Mcp\Adapters;

use Mapin\Mcp\Tools\SkeletonTool;
use Mapin\Mcp\ToolSpec;

final class SkeletonToolAdapter extends AbstractToolAdapter
{
    public function __construct(private readonly SkeletonTool $tool) {}

    protected function toolSpec(): ToolSpec
    {
        return $this->tool;
    }
}
