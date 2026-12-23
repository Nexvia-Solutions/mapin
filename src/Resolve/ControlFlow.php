<?php

declare(strict_types=1);

namespace Mapin\Resolve;

use Mapin\Extract\Php\Calls;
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
 * - after an `if` that always leaves (its body ends in `return`, `throw`, `exit`, `abort()`,
 *   `continue` or `break`), the rest of the same block runs only when that `if` did not: `else`
 *   with its condition, or `if` with what a `!` negated (`if (! $order) return;` leaves the rest
 *   under `if $order`), whether or not it has an `else`. Each `elseif` that leaves right after it
 *   adds its own. An `if` whose `else` is the one that leaves gives `if` its condition. So does a
 *   call that leaves on its condition: `abort_if($x, 403)` and `throw_if()` give `else $x`,
 *   `abort_unless($x, 403)` and `throw_unless()` give `if $x`;
 * - `quiet`: a closure given to `withoutEvents()`, where Eloquent fires no model event. It is kept
 *   whatever the number of conditions.
 *
 * Anything else is transparent: a `try` body, a `finally`, a closure given to anything else
 * (`DB::transaction()`, a lock) runs where it is written. Code inside the condition of an `if`
 * runs always, so it gets nothing from that `if`.
 *
 * The list goes from the outermost condition to the innermost, at most MAX of them, or up to
 * MAX_BRANCHES when that many are branches (the guards are cut first, then the outermost branch;
 * read() says how many branches and how many guards were cut), each condition printed on one line
 * and cut at MAX_TEXT characters.
 */
final class ControlFlow
{
    public const MAX = 3;

    /**
     * The branches (conditions that are no guard) are cut only when there are more than this many of
     * them, even where MAX is lower: a missing branch says the write may not run where it reads, a
     * missing guard only that it passed one more check.
     */
    public const MAX_BRANCHES = 4;

    public const MAX_TEXT = 80;

    /** Calls that leave on their first argument: `else` when it is true, `if` when it is false. */
    private const LEAVES_ON = ['abort_if' => 'else', 'throw_if' => 'else', 'abort_unless' => 'if', 'throw_unless' => 'if'];

    /** Methods that call the closure they get once per item. */
    private const PER_ITEM = ['each', 'map', 'filter', 'reject', 'transform', 'flatmap', 'mapwithkeys', 'chunk', 'chunkbyid', 'eachbyid', 'lazy', 'lazybyid', 'cursor', 'sortby', 'groupby', 'keyby', 'partition', 'every', 'some', 'contains', 'sum', 'reduce', 'array_map', 'array_filter', 'array_walk', 'usort'];

    private static ?Standard $printer = null;

    /**
     * @param  Node[]  $stack  the nodes from the file down to the node asked about, which is last
     * @return array<int, array{kind: string, cond: string}>
     */
    public static function conditions(array $stack): array
    {
        return self::read($stack)['when'] ?? [];
    }

    /**
     * The conditions as edge or fact meta: `when` (nothing when it always runs), and when some were
     * cut, `when_more` (how many branches) and `when_more_guards` (how many guards), each only when it
     * is not zero, so a reader can tell "it may be on a branch not shown" from "it passed more checks".
     *
     * @param  Node[]  $stack  the nodes from the file down to the node asked about, which is last
     * @return array{when?: list<array{kind: string, cond: string, guard?: true}>, when_more?: int, when_more_guards?: int}
     */
    public static function read(array $stack): array
    {
        [$kept, $branches, $guards] = self::fit(self::all($stack), self::MAX);
        if ($kept === []) {
            return [];
        }

        return array_filter(['when' => $kept, 'when_more' => $branches, 'when_more_guards' => $guards]);
    }

    /**
     * Every condition, outermost first, not cut.
     *
     * @param  Node[]  $stack
     * @return list<array{kind: string, cond: string, guard?: true}>
     */
    private static function all(array $stack): array
    {
        $found = [];
        $quiet = [];
        for ($i = count($stack) - 2; $i >= 0; $i--) {
            $node = $stack[$i];
            $child = $stack[$i + 1];
            if ($node instanceof Node\Stmt\ClassLike) {
                break;
            }
            foreach (self::leftBefore($node, $child) as $condition) {
                $found[] = $condition;
            }
            if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
                break;
            }
            $condition = self::condition($node, $child, $stack[$i - 1] ?? null, $stack[$i - 2] ?? null);
            if ($condition !== null && $condition['kind'] === 'quiet') {
                $quiet = [$condition];
            } elseif ($condition !== null) {
                $found[] = $condition;
            }
        }

        return [...$quiet, ...array_reverse($found)];
    }

    /**
     * Conditions cut to `$max`, outermost first. A guard (what an earlier `if` that leaves says) is
     * cut first, the outermost one before the others: the branch, case, catch or loop a call is on
     * says more about when it runs than a check it passed on the way. A branch is cut only when the
     * branches alone are more than MAX_BRANCHES, and then `$keep` says which end stays, the innermost
     * or the outermost. `quiet` is never cut.
     *
     * @param  array<int, array{kind: string, cond: string, guard?: true}>  $conditions  outermost first
     * @return array{0: list<array{kind: string, cond: string, guard?: true}>, 1: int, 2: int} what is kept, how many branches and how many guards were cut
     */
    public static function fit(array $conditions, int $max, string $keep = 'inner'): array
    {
        $quiet = array_values(array_filter($conditions, static fn (array $c): bool => $c['kind'] === 'quiet'));
        $rest = array_values(array_filter($conditions, static fn (array $c): bool => $c['kind'] !== 'quiet'));
        $branches = count(array_filter($rest, static fn (array $c): bool => ! ($c['guard'] ?? false)));
        $max = max($max, min($branches, self::MAX_BRANCHES));
        $cutBranches = $cutGuards = 0;
        while (count($rest) > $max) {
            $at = null;
            foreach ($rest as $i => $condition) {
                if ($condition['guard'] ?? false) {
                    $at = $i;
                    break;
                }
            }
            $at === null ? $cutBranches++ : $cutGuards++;
            array_splice($rest, $at ?? ($keep === 'inner' ? 0 : count($rest) - 1), 1);
        }

        return [[...$quiet, ...$rest], $cutBranches, $cutGuards];
    }

    /**
     * What the `if`s and the calls that leave before `$child` in the same block say about it: the
     * rest of the block only runs when they did not leave. Innermost first, like all() collects: the
     * last one before the child comes first. Each is marked `guard`.
     *
     * @return array<int, array{kind: string, cond: string, guard: true}>
     */
    private static function leftBefore(Node $node, Node $child): array
    {
        $block = property_exists($node, 'stmts') && is_array($node->stmts) ? $node->stmts : null;
        $at = $block === null ? false : array_search($child, $block, true);
        if ($at === false) {
            return [];
        }
        $found = [];
        for ($j = (int) $at - 1; $j >= 0; $j--) {
            $before = $block[$j];
            if ($before instanceof Node\Stmt\Expression && ($left = self::leavesOn($before->expr)) !== null) {
                $found[] = [...$left, 'guard' => true];

                continue;
            }
            if (! $before instanceof Node\Stmt\If_) {
                continue;
            }
            // The `if`, then each `elseif` while they leave: past them, each one's condition was false,
            // whatever the branches after it do (an `else` that does not leave, an `elseif` that does not).
            $leaving = [];
            foreach ([[$before->cond, $before->stmts], ...array_map(static fn (Node\Stmt\ElseIf_ $e): array => [$e->cond, $e->stmts], $before->elseifs)] as [$cond, $stmts]) {
                if (! self::leaves($stmts)) {
                    break;
                }
                $leaving[] = $cond;
            }
            if ($leaving !== []) {
                foreach (array_reverse($leaving) as $cond) {
                    $found[] = [...self::negated($cond), 'guard' => true];
                }
            } elseif ($before->else !== null && $before->elseifs === [] && self::leaves($before->else->stmts)) {
                $found[] = [...self::make('if', $before->cond), 'guard' => true];
            }
        }

        return $found;
    }

    /**
     * The condition the code after a call that leaves on its first argument runs under
     * (`abort_if($x, 403)` gives `else $x`), or null when the expression is no such call.
     *
     * @return array{kind: string, cond: string}|null
     */
    private static function leavesOn(Node\Expr $expr): ?array
    {
        if (! $expr instanceof Node\Expr\FuncCall || ! $expr->name instanceof Node\Name) {
            return null;
        }
        $kind = self::LEAVES_ON[strtolower($expr->name->getLast())] ?? null;
        $args = Calls::args($expr);
        if ($kind === null || ! isset($args[0])) {
            return null;
        }

        return $kind === 'else' ? self::negated($args[0]->value) : self::affirmed($args[0]->value);
    }

    /**
     * Whether a block always leaves the code that follows it: its last statement returns, throws,
     * exits, aborts, continues or breaks, or is an `if` with an `else` whose every branch does.
     *
     * @param  Node\Stmt[]  $stmts
     */
    private static function leaves(array $stmts): bool
    {
        $last = null;
        foreach (array_reverse($stmts) as $stmt) {
            if (! $stmt instanceof Node\Stmt\Nop) {
                $last = $stmt;
                break;
            }
        }

        return match (true) {
            $last instanceof Node\Stmt\Return_, $last instanceof Node\Stmt\Continue_, $last instanceof Node\Stmt\Break_ => true,
            $last instanceof Node\Stmt\Expression => $last->expr instanceof Node\Expr\Throw_ || $last->expr instanceof Node\Expr\Exit_
                || ($last->expr instanceof Node\Expr\FuncCall && $last->expr->name instanceof Node\Name && strtolower($last->expr->name->toString()) === 'abort'),
            $last instanceof Node\Stmt\Block => self::leaves($last->stmts),
            $last instanceof Node\Stmt\If_ => $last->else !== null && self::leaves($last->stmts) && self::leaves($last->else->stmts)
                && array_reduce($last->elseifs, static fn (bool $carry, Node\Stmt\ElseIf_ $e): bool => $carry && self::leaves($e->stmts), true),
            default => false,
        };
    }

    /** @return array{kind: string, cond: string} the condition under which an `if` on `$cond` did not run */
    private static function negated(Node\Expr $cond): array
    {
        return $cond instanceof Node\Expr\BooleanNot ? self::make('if', $cond->expr) : self::make('else', $cond);
    }

    /** @return array{kind: string, cond: string} the condition under which `$cond` was true */
    private static function affirmed(Node\Expr $cond): array
    {
        return $cond instanceof Node\Expr\BooleanNot ? self::make('else', $cond->expr) : self::make('if', $cond);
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
        if ($name === 'withoutevents') {
            return ['kind' => 'quiet', 'cond' => 'withoutEvents'];
        }
        $args = $grandParent instanceof Node\Expr\CallLike ? Calls::args($grandParent) : [];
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
