<?php

declare(strict_types=1);

namespace Mapin\Mcp\Adapters;

use Mapin\Mcp\Tools\ScreenTool;
use Mapin\Mcp\ToolSpec;

final class ScreenToolAdapter extends AbstractToolAdapter
{
    public function __construct(private readonly ScreenTool $tool) {}

    protected function toolSpec(): ToolSpec
    {
        return $this->tool;
    }
}
