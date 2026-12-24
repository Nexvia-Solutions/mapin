<?php

declare(strict_types=1);

namespace Mapin\Mcp\Tools;

use Mapin\Functional\Translation\ContainerTranslations;
use Mapin\Functional\Translation\Translations;
use Mapin\Mcp\ToolSpec;
use Mapin\Query\Query;
use Mapin\Query\RouteEffects;

final class EffectsTool implements ToolSpec
{
    public function __construct(private readonly Query $query) {}

    public function name(): string
    {
        return 'effects';
    }

    public function description(): string
    {
        return 'What happens when a route runs: the models and tables it writes, the events, jobs, listeners and observers it wakes, the mails, notifications and outbound HTTP calls, where it redirects and the messages the user reads after it. Each effect says the conditions it runs under and where it is written: `when` lists them, outermost first, the checks it passed marked `guard: true`; `when_more` counts branches left out (it may run on a branch not shown) and `when_more_guards` checks left out (it passed more checks). Only an effect with no `when` and neither count runs always. What a "what happens when you save" section is written from.';
    }

    public function arguments(): array
    {
        return [
            'route' => ['type' => 'string', 'required' => true, 'description' => 'Route name, URL or path, or "METHOD /uri"'],
            'depth' => ['type' => 'integer', 'required' => false, 'description' => 'Hops into the methods the handler calls (default: mapin.effects.depth, 5)'],
            'locale' => ['type' => 'string', 'required' => false, 'description' => 'Language for messages written as translation keys (en, es). Default: the application\'s'],
        ];
    }

    public function handle(array $arguments): array
    {
        $depth = isset($arguments['depth']) ? (int) $arguments['depth'] : (int) (function_exists('config') ? config('mapin.effects.depth', RouteEffects::DEPTH) : RouteEffects::DEPTH);
        $locale = isset($arguments['locale']) && $arguments['locale'] !== '' ? (string) $arguments['locale'] : null;

        return $this->query->envelope('effects', $arguments, $this->query->effects((string) $arguments['route'], $depth, self::translations($locale)));
    }

    /** The application's translator in `$locale`, or in its own locale; null outside an application. */
    public static function translations(?string $locale): ?Translations
    {
        if (! function_exists('app') || ! app()->bound('translator')) {
            return null;
        }

        return new ContainerTranslations(app('translator'), $locale ?? (string) app()->getLocale());
    }
}
