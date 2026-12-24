<?php

declare(strict_types=1);

namespace Mapin\Mcp\Adapters;

use Mapin\Mcp\Tools\JourneyTool;
use Mapin\Mcp\ToolSpec;

final class JourneyToolAdapter extends AbstractToolAdapter
{
    public function __construct(private readonly JourneyTool $tool) {}

    protected function toolSpec(): ToolSpec
    {
        return $this->tool;
    }
}
