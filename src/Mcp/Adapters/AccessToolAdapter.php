<?php

declare(strict_types=1);

namespace Mapin\Mcp\Adapters;

use Mapin\Mcp\Tools\AccessTool;
use Mapin\Mcp\ToolSpec;

final class AccessToolAdapter extends AbstractToolAdapter
{
    public function __construct(private readonly AccessTool $tool) {}

    protected function toolSpec(): ToolSpec
    {
        return $this->tool;
    }
}
