<?php

declare(strict_types=1);

namespace Mapin\Mcp\Tools;

use Mapin\Mcp\ToolSpec;
use Mapin\Query\Journey;
use Mapin\Query\Query;
use Mapin\Query\RouteEffects;

final class JourneyTool implements ToolSpec
{
    public function __construct(private readonly Query $query) {}

    public function name(): string
    {
        return 'journey';
    }

    public function description(): string
    {
        return 'A journey from a click to where what it saved is seen. `start` is the screen and button it starts at (or the route); `requests` what the click sends; `outcomes` one row per way out and its conditions: where the user lands and the messages they read; `writes` each place it writes, with its columns, conditions and what ran it (`by`: handler, hook, observer or listener); a service the handler reaches by more than one way is one row per way (`from`, the calls on it), with only the conditions of that way, and what a hook or observer writes under the same conditions inside it is one row whatever way woke it (`ways`), under the conditions every way has (`when_per_way`: each way has more of its own, not listed); `triggers` the hooks, observers, events, jobs, mails and notifications it wakes, each with what it writes and the trigger it runs inside (`inside`); `seen_in` one group per model written: the screens that read it, in order (where the journey lands, those that show a column it writes, fewer calls between handler and read, same module), each with the way it reads it (`path`), the rest by name and by module, and what reads it without being a screen (`not_screens`). No screen in a group means none found within `read_depth` calls, not that it is never seen. A screen key lists the actions that write; ask again with one action key for its journey.';
    }

    public function arguments(): array
    {
        return [
            'start' => ['type' => 'string', 'required' => true, 'description' => 'Route name, URL or "METHOD /uri"; an action key (action:...); or a screen key (screen:...)'],
            'depth' => ['type' => 'integer', 'required' => false, 'description' => 'Hops into the methods the handler calls (default: mapin.effects.depth, 5)'],
            'limit' => ['type' => 'integer', 'required' => false, 'description' => 'Screens shown per model the journey writes (default: mapin.journey.limit, 5)'],
            'read_depth' => ['type' => 'integer', 'required' => false, 'description' => 'Calls between a GET handler and a read of the model that still count as the screen seeing it (default: mapin.journey.read_depth, 3)'],
            'locale' => ['type' => 'string', 'required' => false, 'description' => 'Language for messages written as translation keys (en, es). Default: the application\'s'],
        ];
    }

    public function handle(array $arguments): array
    {
        $config = static fn (string $key, int $default): int => (int) (function_exists('config') ? config($key, $default) : $default);
        $depth = isset($arguments['depth']) ? (int) $arguments['depth'] : $config('mapin.effects.depth', RouteEffects::DEPTH);
        $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : $config('mapin.journey.limit', Journey::LIMIT);
        $readDepth = isset($arguments['read_depth']) ? (int) $arguments['read_depth'] : $config('mapin.journey.read_depth', Journey::READ_DEPTH);
        $locale = isset($arguments['locale']) && $arguments['locale'] !== '' ? (string) $arguments['locale'] : null;

        return $this->query->envelope('journey', $arguments, $this->query->journey(
            (string) $arguments['start'],
            $depth,
            EffectsTool::translations($locale),
            $limit,
            $config('mapin.journey.hook_limit', Journey::HOOK_LIMIT),
            $readDepth,
            $config('mapin.journey.column_limit', Journey::COLUMN_LIMIT),
            $config('mapin.journey.more_names', Journey::MORE_NAMES),
        ));
    }
}
