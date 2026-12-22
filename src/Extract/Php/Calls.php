<?php

declare(strict_types=1);

namespace Mapin\Extract\Php;

use PhpParser\Node;

/**
 * The arguments a call passes, read the same way by every visitor.
 *
 * `$this->present(...)` (first-class callable syntax) and `present(?, 1)` (partial application)
 * are not calls: they make a Closure and call nothing yet, and what sits in their argument list is
 * a placeholder, not an argument. nikic/php-parser's getArgs() asserts on both, which stopped the
 * whole build, and reading `->value` off a placeholder fails the same way. The checks here only use
 * getRawArgs() and Node\Arg, so they work with every 5.x version of the parser, including the ones
 * that do not know partial application yet.
 */
final class Calls
{
    /** Whether the node makes a Closure out of a call (`f(...)`, `f(?, 1)`) instead of calling it. */
    public static function makesClosure(Node $node): bool
    {
        if (! $node instanceof Node\Expr\CallLike) {
            return false;
        }
        foreach ($node->getRawArgs() as $arg) {
            if (! $arg instanceof Node\Arg) {
                return true;
            }
        }

        return false;
    }

    /**
     * The arguments of a call, in order. None for a call that makes a Closure: it passes nothing
     * yet.
     *
     * @return list<Node\Arg>
     */
    public static function args(Node\Expr\CallLike $call): array
    {
        $args = [];
        foreach ($call->getRawArgs() as $arg) {
            if (! $arg instanceof Node\Arg) {
                return [];
            }
            $args[] = $arg;
        }

        return $args;
    }
}
