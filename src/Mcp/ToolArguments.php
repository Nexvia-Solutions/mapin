<?php

declare(strict_types=1);

namespace Mapin\Mcp;

/**
 * The one place that turns what a caller sent into the arguments a ToolSpec::handle() receives,
 * shared by the MCP adapter and mapin:query so the two surfaces fill in the same defaults and turn
 * down the same calls. A tool only runs once every required argument is there: one the caller left
 * out used to reach the tool as a PHP "Undefined array key" warning, which named the key but not
 * what to send or how.
 */
final class ToolArguments
{
    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> the same arguments, with the default of every one the caller omitted
     */
    public static function withDefaults(ToolSpec $tool, array $arguments): array
    {
        foreach ($tool->arguments() as $name => $arg) {
            if (! array_key_exists($name, $arguments) && array_key_exists('default', $arg)) {
                $arguments[$name] = $arg['default'];
            }
        }

        return $arguments;
    }

    /**
     * The required arguments the caller left out, sent as null, or sent as a blank string, in the
     * order the tool declares them.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    public static function missing(ToolSpec $tool, array $arguments): array
    {
        $missing = [];
        foreach ($tool->arguments() as $name => $arg) {
            if (! $arg['required']) {
                continue;
            }
            $value = $arguments[$name] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * What is missing, what each argument is, and how to send it: as JSON arguments to the MCP tool,
     * or as --arg=name=value to mapin:query.
     *
     * @param  list<string>  $missing  from missing(), not empty
     */
    public static function missingMessage(ToolSpec $tool, array $missing, bool $cli = false): string
    {
        $spec = $tool->arguments();
        $what = array_map(
            fn (string $name): string => '"'.$name.'" ('.rtrim($spec[$name]['description'], '.').')',
            $missing,
        );
        $needs = count($what) === 1 ? $what[0] : implode(', ', array_slice($what, 0, -1)).' and '.end($what);

        $how = $cli
            ? 'Run it again with '.implode(' ', array_map(fn (string $name): string => '--arg='.$name.'=<value>', $missing)).'.'
            : 'Call it again with '.(count($missing) === 1 ? 'it' : 'them').' in the arguments, e.g. '
                .json_encode(array_fill_keys($missing, '...'), JSON_UNESCAPED_SLASHES).'.';

        return 'Mapin: the '.$tool->name().' tool needs '.$needs.'. '.$how;
    }
}
