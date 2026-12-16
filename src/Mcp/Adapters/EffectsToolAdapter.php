<?php

declare(strict_types=1);

namespace Mapin\Mcp\Adapters;

use Mapin\Mcp\Tools\EffectsTool;
use Mapin\Mcp\ToolSpec;

final class EffectsToolAdapter extends AbstractToolAdapter
{
    public function __construct(private readonly EffectsTool $tool) {}

    protected function toolSpec(): ToolSpec
    {
        return $this->tool;
    }
}
