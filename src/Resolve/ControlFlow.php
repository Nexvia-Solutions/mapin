<?php

declare(strict_types=1);

namespace Mapin\Resolve;

use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;

/**
 * Under which conditions a piece of code runs inside its method, read from the nodes above it
 * (SPEC.md section 4.8). It is what lets a write say "always", "only if ..." or "when it fails":
 *
 * - `if` and `else`: the statements of an `if`, an `elseif`, an `else`, a ternary, the right side
 *   of `&&` (`if`) and of `||` (`else`), the right side of `??` (`if` the left one is null), and a
 *   closure given to `->when()` (`if`) or `->unless()` (`else`);
 * - `case`: an arm of a `match` or a `case` of a `switch`;
 * - `catch`: the body of a `catch` (the exception types are the condition);
 * - `loop`: the body of a loop, or of a closure given to a method that calls it once per item
 *   (`each`, `map`, `chunk` ...), with what it goes over as the condition.
 *
 * Anything else is transparent: a `try` body, a `finally`, a closure given to anything else
 * (`DB::transaction()`, a lock) runs where it is written. Code inside the condition of an `if`
 * runs always, so it gets nothing from that `if`.
 *
 * The list goes from the outermost condition to the innermost, at most MAX of them (the innermost
 * ones), each condition printed on one line and cut at MAX_TEXT characters.
 */
final class ControlFlow
{
    public const MAX = 3;

    public const MAX_TEXT = 80;

    /** Methods that call the closure they get once per item. */
    private const PER_ITEM = ['each', 'map', 'filter', 'reject', 'transform', 'flatmap', 'mapwithkeys', 'chunk', 'chunkbyid', 'eachbyid', 'lazy', 'lazybyid', 'cursor', 'sortby', 'groupby', 'keyby', 'partition', 'every', 'some', 'contains', 'sum', 'reduce', 'array_map', 'array_filter', 'array_walk', 'usort'];

    private static ?Standard $printer = null;

    /**
     * @param  Node[]  $stack  the nodes from the file down to the node asked about, which is last
     * @return array<int, array{kind: string, cond: string}>
     */
    public static function conditions(array $stack): array
    {
        $found = [];
        for ($i = count($stack) - 2; $i >= 0; $i--) {
            $node = $stack[$i];
            $child = $stack[$i + 1];
            if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassLike) {
                break;
            }
            $condition = self::condition($node, $child, $stack[$i - 1] ?? null, $stack[$i - 2] ?? null);
            if ($condition !== null) {
                $found[] = $condition;
            }
        }

        return array_slice(array_reverse($found), -self::MAX);
    }

    /** @return array{kind: string, cond: string}|null */
    private static function condition(Node $node, Node $child, ?Node $parent, ?Node $grandParent): ?array
    {
        return match (true) {
            $node instanceof Node\Stmt\If_ => $child instanceof Node\Stmt\Else_
                ? self::make('else', $node->cond)
                : (in_array($child, $node->stmts, true) ? self::make('if', $node->cond) : null),
            $node instanceof Node\Stmt\ElseIf_ => in_array($child, $node->stmts, true) ? self::make('if', $node->cond) : null,
            $node instanceof Node\Expr\Ternary => match (true) {
                $child === $node->if => self::make('if', $node->cond),
                $child === $node->else => self::make('else', $node->cond),
                default => null,
            },
            $node instanceof Node\Expr\BinaryOp\BooleanAnd, $node instanceof Node\Expr\BinaryOp\LogicalAnd => $child === $node->right ? self::make('if', $node->left) : null,
            $node instanceof Node\Expr\BinaryOp\BooleanOr, $node instanceof Node\Expr\BinaryOp\LogicalOr => $child === $node->right ? self::make('else', $node->left) : null,
            $node instanceof Node\Expr\BinaryOp\Coalesce => $child === $node->right ? ['kind' => 'if', 'cond' => self::text(self::print($node->left).' === null')] : null,
            $node instanceof Node\MatchArm => $child === $node->body
                ? ['kind' => 'case', 'cond' => $node->conds === null ? 'default' : self::text(implode(', ', array_map(self::print(...), $node->conds)))]
                : null,
            $node instanceof Node\Stmt\Case_ => in_array($child, $node->stmts, true)
                ? ['kind' => 'case', 'cond' => $node->cond === null ? 'default' : self::text(self::print($node->cond))]
                : null,
            $node instanceof Node\Stmt\Catch_ => in_array($child, $node->stmts, true)
                ? ['kind' => 'catch', 'cond' => self::text(implode('|', array_map(static fn (Node\Name $t): string => $t->toString(), $node->types)))]
                : null,
            $node instanceof Node\Stmt\Foreach_ => in_array($child, $node->stmts, true) ? self::make('loop', $node->expr) : null,
            $node instanceof Node\Stmt\For_ => in_array($child, $node->stmts, true) ? ['kind' => 'loop', 'cond' => self::text(implode('; ', array_map(self::print(...), $node->cond)))] : null,
            $node instanceof Node\Stmt\While_ => in_array($child, $node->stmts, true) ? self::make('loop', $node->cond) : null,
            $node instanceof Node\Stmt\Do_ => in_array($child, $node->stmts, true) ? self::make('loop', $node->cond) : null,
            $node instanceof Node\Expr\Closure, $node instanceof Node\Expr\ArrowFunction => self::closure($node, $parent, $grandParent),
            default => null,
        };
    }

    /**
     * A closure is read as the call it is given to: once per item (`$items->each(fn ...)`), only if
     * (`->when($cond, fn ...)`) or, for anything else, where it is written.
     *
     * @return array{kind: string, cond: string}|null
     */
    private static function closure(Node\Expr\Closure|Node\Expr\ArrowFunction $closure, ?Node $parent, ?Node $grandParent): ?array
    {
        if (! $parent instanceof Node\Arg || $grandParent === null) {
            return null;
        }
        $name = match (true) {
            $grandParent instanceof Node\Expr\MethodCall, $grandParent instanceof Node\Expr\NullsafeMethodCall, $grandParent instanceof Node\Expr\StaticCall => $grandParent->name instanceof Node\Identifier ? strtolower($grandParent->name->toString()) : null,
            $grandParent instanceof Node\Expr\FuncCall => $grandParent->name instanceof Node\Name ? strtolower($grandParent->name->toString()) : null,
            default => null,
        };
        if ($name === null) {
            return null;
        }
        $args = $grandParent instanceof Node\Expr\CallLike && ! $grandParent->isFirstClassCallable() ? $grandParent->getArgs() : [];
        if (($name === 'when' || $name === 'unless') && isset($args[0]) && $args[0] !== $parent) {
            return self::make($name === 'when' ? 'if' : 'else', $args[0]->value);
        }
        if (in_array($name, self::PER_ITEM, true)) {
            $over = match (true) {
                $grandParent instanceof Node\Expr\MethodCall, $grandParent instanceof Node\Expr\NullsafeMethodCall => $grandParent->var,
                $grandParent instanceof Node\Expr\StaticCall => $grandParent->class instanceof Node\Name ? null : $grandParent->class,
                default => null,
            };
            if ($over === null && $grandParent instanceof Node\Expr\FuncCall) {
                foreach ($args as $arg) {
                    if ($arg !== $parent) {
                        $over = $arg->value;
                        break;
                    }
                }
            }

            return ['kind' => 'loop', 'cond' => $over instanceof Node\Expr ? self::text(self::print($over)) : $name];
        }

        return null;
    }

    /** @return array{kind: string, cond: string} */
    private static function make(string $kind, Node\Expr $expr): array
    {
        return ['kind' => $kind, 'cond' => self::text(self::print($expr))];
    }

    private static function print(Node\Expr $expr): string
    {
        self::$printer ??= new Standard;

        return self::$printer->prettyPrintExpr($expr);
    }

    private static function text(string $code): string
    {
        $line = trim((string) preg_replace('/\s+/', ' ', $code));

        return mb_strlen($line) > self::MAX_TEXT ? mb_substr($line, 0, self::MAX_TEXT - 1).'…' : $line;
    }
}
