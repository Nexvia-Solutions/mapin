<?php

declare(strict_types=1);

namespace Mapin\Mcp\Tools;

use Mapin\Mcp\ToolSpec;
use Mapin\Query\Query;

final class ScreenTool implements ToolSpec
{
    public function __construct(private readonly Query $query) {}

    public function name(): string
    {
        return 'screen';
    }

    public function description(): string
    {
        return 'A screen of the application, by route name, URL, title or menu text: its menu path, module, permissions, view, controller and method.';
    }

    public function arguments(): array
    {
        return [
            'screen' => ['type' => 'string', 'required' => true, 'description' => 'Route name, URL or path, screen title, screen key, or menu text ("Purchases > Invoices")'],
        ];
    }

    public function handle(array $arguments): array
    {
        $result = $this->query->screen((string) $arguments['screen']);

        return $this->query->envelope('screen', $arguments, $result);
    }
}
