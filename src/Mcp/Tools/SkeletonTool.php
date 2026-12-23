<?php

declare(strict_types=1);

namespace Mapin\Mcp\Tools;

use Mapin\Functional\Translation\ContainerTranslations;
use Mapin\Mcp\ToolSpec;
use Mapin\Query\Query;
use Mapin\Query\RouteEffects;

final class SkeletonTool implements ToolSpec
{
    public function __construct(private readonly Query $query) {}

    public function name(): string
    {
        return 'skeleton';
    }

    public function description(): string
    {
        return 'Everything the graph knows about one screen, as one deterministic document with a fingerprint: title, menu path, module, permissions, fields with their labels, help and options, actions and where they go, neighbouring screens, and `on_save`: what each route the screen saves to does. In `on_save`, `when` holds only the branches an effect is on and `when_more_guards` counts the checks before it; an effect with no `when` but `when_more_guards` runs after those checks, not always. Only one with no `when`, `when_more` or `when_more_guards` runs always. What a screen sheet is written from.';
    }

    public function arguments(): array
    {
        return [
            'screen' => ['type' => 'string', 'required' => true, 'description' => 'Route name, URL or path, screen title, screen key, or menu text ("Purchases > Invoices")'],
            'locale' => ['type' => 'string', 'required' => false, 'description' => 'Language for the texts written as translation keys (en, es). Default: the language of the build'],
        ];
    }

    public function handle(array $arguments): array
    {
        $locale = isset($arguments['locale']) && $arguments['locale'] !== '' ? (string) $arguments['locale'] : null;
        $translations = null;
        if ($locale !== null && function_exists('app') && app()->bound('translator')) {
            $translations = new ContainerTranslations(app('translator'), $locale);
        }

        $config = function_exists('config') ? (array) config('mapin.effects', []) : [];

        return $this->query->envelope('skeleton', $arguments, $this->query->skeleton(
            (string) $arguments['screen'],
            $translations,
            (int) ($config['depth'] ?? RouteEffects::DEPTH),
            (int) ($config['listed'] ?? 8),
            $translations === null ? EffectsTool::translations(null) : null,
        ));
    }
}
