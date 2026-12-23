<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Syntax\Node as N;
use Peast\Traverser;

/**
 * Where a script draws a component: `createRoot(el).render(<App />)` (also through a variable
 * holding the root), `hydrateRoot(el, <App />)` and `ReactDOM.render(<App />, el)`. The element is
 * read when the file names it, `document.getElementById('x')`, `document.querySelector('#x')`, or
 * a variable it gives one of those to. The component is the one the JSX names; when that name is a
 * variable the function gives one of several components to (`let C = A; if (x) C = B;`), each
 * one is a mount of its own, with the condition that picks it written as it is in the code.
 *
 * A mount whose element is computed or whose component cannot be named is not a mount: it is not
 * guessed, and `unread` says how many there were.
 */
final class ScriptMounts
{
    /**
     * @return array{mounts: array<int, array{element: string, line: int, component: string, condition: ?string, props: N\JSX\JSXOpeningElement}>, unread: int}
     */
    public static function find(ScriptModule $module): array
    {
        $mounts = [];
        $unread = 0;
        $functions = [];
        $ifs = [];
        $module->program->traverse(function (N\Node $node) use (&$functions, &$ifs): void {
            if ($node instanceof N\Function_) {
                $functions[] = $node;
            } elseif ($node instanceof N\IfStatement) {
                $ifs[] = $node;
            }
        });

        $module->program->traverse(function (N\Node $node) use ($module, $functions, $ifs, &$mounts, &$unread): void {
            if (! $node instanceof N\CallExpression) {
                return;
            }
            $read = self::mountCall($node);
            if ($read === null) {
                return;
            }
            [$elementExpr, $jsx, $rootVariable] = $read;
            $scope = self::enclosing($node, $functions) ?? $module->program;
            if ($rootVariable !== null) {
                // `root.render(...)`: a mount only when `root` holds what `createRoot(el)` returned.
                $init = self::unwrap(self::initBefore($rootVariable, $scope, $node) ?? self::initOf($rootVariable, $module->program));
                if (! $init instanceof N\CallExpression || ! self::isCreateRoot($init)) {
                    return;
                }
                $elementExpr = $init->getArguments()[0];
            }
            $element = self::elementId($elementExpr, $scope, $module->program);
            $opening = $jsx instanceof N\JSX\JSXElement ? $jsx->getOpeningElement() : null;
            $name = $opening !== null ? self::tagName($opening->getName()) : null;
            if ($element === null || $name === null) {
                $unread++;

                return;
            }
            $around = self::conditionsAround($node, $scope, $ifs, $module, $elementExpr);
            foreach (self::candidates($name, $scope, $module, $node) as [$component, $condition]) {
                $all = array_values(array_filter([...$around, $condition]));
                $mounts[] = ['element' => $element, 'line' => ScriptSource::line($node), 'component' => $component, 'condition' => $all !== [] ? implode(' && ', $all) : null, 'props' => $opening];
            }
        });

        // The same component on the same element from two calls (one waiting for DOMContentLoaded,
        // one for a page that already loaded) is one mount: the one with the fewest conditions.
        $unique = [];
        foreach ($mounts as $mount) {
            $key = $mount['element']."\0".$mount['component'];
            if (! isset($unique[$key]) || strlen((string) $mount['condition']) < strlen((string) $unique[$key]['condition'])) {
                $unique[$key] = $mount;
            }
        }

        return ['mounts' => array_values($unique), 'unread' => $unread];
    }

    /** @return ?array{0: mixed, 1: mixed, 2: ?string} the element expression, the JSX, and the variable holding the root when the call is `root.render()` */
    private static function mountCall(N\CallExpression $call): ?array
    {
        $callee = self::unwrap($call->getCallee());
        $args = $call->getArguments();
        if ($callee instanceof N\Identifier && $callee->getName() === 'hydrateRoot' && count($args) >= 2) {
            return [$args[0], self::unwrap($args[1]), null];
        }
        if (! $callee instanceof N\MemberExpression || $callee->getComputed()) {
            return null;
        }
        $method = self::propertyName($callee->getProperty());
        if ($method === 'render' && count($args) >= 2) {
            // ReactDOM.render(<App />, el)
            $object = self::unwrap($callee->getObject());
            if ($object instanceof N\Identifier && in_array($object->getName(), ['ReactDOM', 'ReactDom', 'reactDom'], true)) {
                return [$args[1], self::unwrap($args[0]), null];
            }
        }
        if ($method !== 'render' || count($args) < 1) {
            return null;
        }
        $root = self::unwrap($callee->getObject());
        if ($root instanceof N\CallExpression && self::isCreateRoot($root)) {
            return [$root->getArguments()[0] ?? null, self::unwrap($args[0]), null];
        }
        if ($root instanceof N\Identifier) {
            // const root = createRoot(el); root.render(<App />)
            return [null, self::unwrap($args[0]), $root->getName()];
        }

        return null;
    }

    private static function isCreateRoot(N\CallExpression $call): bool
    {
        $callee = self::unwrap($call->getCallee());
        $name = match (true) {
            $callee instanceof N\Identifier => $callee->getName(),
            $callee instanceof N\MemberExpression && ! $callee->getComputed() => self::propertyName($callee->getProperty()),
            default => null,
        };

        return $name === 'createRoot' && $call->getArguments() !== [];
    }

    /** The id of the element an expression finds, following one variable it was given to. */
    private static function elementId(mixed $expr, N\Node $scope, N\Program $program, int $depth = 0): ?string
    {
        $expr = self::unwrap($expr);
        if ($expr instanceof N\CallExpression) {
            if (self::isCreateRoot($expr)) {
                return self::elementId($expr->getArguments()[0], $scope, $program, $depth);
            }
            $callee = self::unwrap($expr->getCallee());
            if ($callee instanceof N\MemberExpression && ! $callee->getComputed()) {
                $method = self::propertyName($callee->getProperty());
                $arg = self::stringValue($expr->getArguments()[0] ?? null);
                if ($arg !== null && $method === 'getElementById') {
                    return $arg;
                }
                if ($arg !== null && $method === 'querySelector' && preg_match('/^#([\w-]+)$/', $arg, $m) === 1) {
                    return $m[1];
                }
            }

            return null;
        }
        if ($expr instanceof N\Identifier && $depth < 3) {
            // The declaration this use reads: two blocks with their own `const el` mount on their own element.
            $init = self::initBefore($expr->getName(), $scope, $expr) ?? self::initOf($expr->getName(), $program);
            if ($init !== null) {
                return self::elementId($init, $scope, $program, $depth + 1);
            }
        }

        return null;
    }

    /**
     * The value `$name` holds where `$use` reads it: the closest declaration before it in a block
     * that holds the use. Several `try { const root = createRoot(a); root.render(...) }` in one
     * function each read their own `root`.
     */
    private static function initBefore(string $name, N\Node $where, N\Node $use): ?N\Node
    {
        $at = $use->getLocation()->getStart()->getIndex();
        $blocks = [];
        $declarations = [];
        $where->traverse(function (N\Node $node) use ($name, $where, &$blocks, &$declarations) {
            if ($node !== $where && $node instanceof N\Function_) {
                return Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($node instanceof N\BlockStatement || $node instanceof N\Program) {
                $blocks[] = [$node->getLocation()->getStart()->getIndex(), $node->getLocation()->getEnd()->getIndex()];
            }
            if ($node instanceof N\VariableDeclarator && $node->getId() instanceof N\Identifier && $node->getId()->getName() === $name && $node->getInit() instanceof N\Node) {
                $declarations[] = [$node->getLocation()->getStart()->getIndex(), $node->getInit()];
            }

            return null;
        });
        $best = null;
        $bestAt = -1;
        foreach ($declarations as [$start, $init]) {
            if ($start >= $at || $start <= $bestAt) {
                continue;
            }
            $inner = null;
            foreach ($blocks as $block) {
                if ($block[0] <= $start && $start < $block[1] && ($inner === null || $block[1] - $block[0] < $inner[1] - $inner[0])) {
                    $inner = $block;
                }
            }
            if ($inner !== null && ($at < $inner[0] || $at >= $inner[1])) {
                continue;
            }
            $best = $init;
            $bestAt = $start;
        }

        return $best;
    }

    /** The value a `const`/`let`/`var` of this name is first given in `$where`, not inside a nested function. */
    public static function initOf(string $name, N\Node $where): ?N\Node
    {
        $found = null;
        $where->traverse(function (N\Node $node) use ($name, $where, &$found) {
            if ($found !== null) {
                return Traverser::STOP_TRAVERSING;
            }
            if ($node !== $where && ($node instanceof N\Function_)) {
                return Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($node instanceof N\VariableDeclarator && $node->getId() instanceof N\Identifier && $node->getId()->getName() === $name && $node->getInit() instanceof N\Node) {
                $found = $node->getInit();
            }

            return null;
        });

        return $found instanceof N\Node ? $found : null;
    }

    /**
     * The components a name in `render(<Name />)` stands for: itself, or each one the enclosing
     * function gives the variable, with the condition of the `if` that gives it.
     *
     * @return array<int, array{0: string, 1: ?string}>
     */
    private static function candidates(string $name, N\Node $scope, ScriptModule $module, N\Node $use): array
    {
        if (str_contains($name, '.') || isset($module->top[$name]) && ! $module->top[$name] instanceof N\Identifier || isset($module->imports[$name])) {
            return [[$name, null]];
        }
        $init = self::initBefore($name, $scope, $use) ?? self::initOf($name, $scope);
        if (! $init instanceof N\Identifier) {
            return [[$name, null]];
        }
        $alternates = [];
        $heads = [];
        $scope->traverse(function (N\Node $node) use (&$alternates, &$heads): void {
            if ($node instanceof N\IfStatement) {
                $heads[] = $node;
                if ($node->getAlternate() instanceof N\IfStatement) {
                    $alternates[spl_object_id($node->getAlternate())] = true;
                }
            }
        });
        $assigned = [];
        foreach ($heads as $if) {
            if (! isset($alternates[spl_object_id($if)])) {
                array_push($assigned, ...self::assignmentsIn($if, $name, $module));
            }
        }
        if ($assigned === []) {
            return [[$init->getName(), null]];
        }
        $others = array_map(static fn (array $a): string => '!('.$a[2].')', array_filter($assigned, static fn (array $a): bool => $a[2] !== null));

        return [[$init->getName(), $others !== [] ? implode(' && ', $others) : null], ...array_map(static fn (array $a): array => [$a[0], $a[1]], $assigned)];
    }

    /**
     * `if (a) C = X; else if (b) C = Y;`: each component the chain gives `$name`, with the condition
     * that picks it (the earlier tests negated).
     *
     * @param  string[]  $before
     * @return array<int, array{0: string, 1: string, 2: ?string}> the component, the condition that picks it, and the branch's own test
     */
    private static function assignmentsIn(N\IfStatement $if, string $name, ScriptModule $module, array $before = []): array
    {
        $test = $module->text->text($if->getTest());
        $out = [];
        $value = self::assignedIn($if->getConsequent(), $name);
        if ($value !== null) {
            $out[] = [$value, implode(' && ', [...array_map(static fn (string $t): string => '!('.$t.')', $before), $test]), $test];
        }
        $alternate = $if->getAlternate();
        if ($alternate instanceof N\IfStatement) {
            array_push($out, ...self::assignmentsIn($alternate, $name, $module, [...$before, $test]));
        } elseif ($alternate !== null) {
            $value = self::assignedIn($alternate, $name);
            if ($value !== null) {
                $out[] = [$value, implode(' && ', array_map(static fn (string $t): string => '!('.$t.')', [...$before, $test])), null];
            }
        }

        return $out;
    }

    /** The component a branch gives `$name` with a statement of its own (not one inside a nested `if`). */
    private static function assignedIn(mixed $statement, string $name): ?string
    {
        $statements = $statement instanceof N\BlockStatement ? $statement->getBody() : [$statement];
        foreach ($statements as $st) {
            $expr = $st instanceof N\ExpressionStatement ? self::unwrap($st->getExpression()) : null;
            if ($expr instanceof N\AssignmentExpression && $expr->getOperator() === '='
                && $expr->getLeft() instanceof N\Identifier && $expr->getLeft()->getName() === $name
                && self::unwrap($expr->getRight()) instanceof N\Identifier) {
                return self::unwrap($expr->getRight())->getName();
            }
        }

        return null;
    }

    /**
     * The tests of the `if` statements a mount call sits in, inside the function that makes it,
     * outermost first: `!(test)` for an `else` branch. A test that only asks whether the element
     * was found (`if (el)`) says nothing about the screen and is left out.
     *
     * @param  N\IfStatement[]  $ifs
     * @return string[]
     */
    private static function conditionsAround(N\Node $call, N\Node $scope, array $ifs, ScriptModule $module, mixed $elementExpr): array
    {
        $at = $call->getLocation()->getStart()->getIndex();
        $from = $scope->getLocation()->getStart()->getIndex();
        $to = $scope->getLocation()->getEnd()->getIndex();
        $element = self::unwrap($elementExpr);
        $elementName = $element instanceof N\Identifier ? $element->getName() : null;
        $out = [];
        foreach ($ifs as $if) {
            $loc = $if->getLocation();
            if ($loc->getStart()->getIndex() < $from || $loc->getEnd()->getIndex() > $to) {
                continue;
            }
            foreach ([[$if->getConsequent(), false], [$if->getAlternate(), true]] as [$branch, $negated]) {
                if (! $branch instanceof N\Node || $branch instanceof N\IfStatement) {
                    continue;
                }
                $b = $branch->getLocation();
                if ($b->getStart()->getIndex() <= $at && $b->getEnd()->getIndex() >= $at) {
                    $test = self::unwrap($if->getTest());
                    if ($test instanceof N\Identifier && ($test->getName() === $elementName || ! $negated && self::looksLikeElement($test->getName(), $scope))) {
                        continue;
                    }
                    $text = $module->text->text($if->getTest());
                    $out[$loc->getStart()->getIndex()] = $negated ? '!('.$text.')' : $text;
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** A variable given `document.getElementById(...)` or `querySelector(...)`: a null check of it is not a condition of the screen. */
    private static function looksLikeElement(string $name, N\Node $scope): bool
    {
        $init = self::unwrap(self::initOf($name, $scope));
        if (! $init instanceof N\CallExpression) {
            return false;
        }
        $callee = self::unwrap($init->getCallee());

        return $callee instanceof N\MemberExpression && in_array(self::propertyName($callee->getProperty()), ['getElementById', 'querySelector'], true);
    }

    /** @param N\Node[] $functions */
    private static function enclosing(N\Node $node, array $functions): ?N\Node
    {
        $best = null;
        $start = $node->getLocation()->getStart()->getIndex();
        $end = $node->getLocation()->getEnd()->getIndex();
        foreach ($functions as $fn) {
            $loc = $fn->getLocation();
            if ($loc->getStart()->getIndex() <= $start && $loc->getEnd()->getIndex() >= $end
                && ($best === null || $loc->getStart()->getIndex() >= $best->getLocation()->getStart()->getIndex())) {
                $best = $fn;
            }
        }

        return $best;
    }

    public static function tagName(mixed $name): ?string
    {
        return match (true) {
            $name instanceof N\JSX\JSXIdentifier => $name->getName(),
            $name instanceof N\JSX\JSXMemberExpression => (($o = self::tagName($name->getObject())) !== null && ($p = self::tagName($name->getProperty())) !== null) ? $o.'.'.$p : null,
            $name instanceof N\JSX\JSXNamespacedName => $name->getNamespace()->getName().':'.$name->getName()->getName(),
            default => null,
        };
    }

    public static function unwrap(mixed $node): mixed
    {
        while ($node instanceof N\ParenthesizedExpression || $node instanceof N\ChainExpression) {
            $node = $node->getExpression();
        }

        return $node;
    }

    public static function propertyName(mixed $node): ?string
    {
        return match (true) {
            $node instanceof N\Identifier => $node->getName(),
            $node instanceof N\PrivateIdentifier => '#'.$node->getName(),
            $node instanceof N\StringLiteral => (string) $node->getValue(),
            default => null,
        };
    }

    /** The value a declarator gives its name. Peast types it as always there; `let x;` has none. */
    public static function valueOf(N\VariableDeclarator $declarator): ?N\Node
    {
        /** @var ?N\Node $init */
        $init = $declarator->getInit();

        return $init;
    }

    /**
     * The entries of an object literal or pattern. Peast types them as properties only; a spread
     * (`{ ...rest }`) is one too.
     *
     * @return array<int, mixed>
     */
    public static function entriesOf(N\ObjectExpression|N\ObjectPattern $object): array
    {
        /** @var array<int, mixed> $entries */
        $entries = $object->getProperties();

        return $entries;
    }

    /** A string literal, or a template literal with nothing interpolated. */
    public static function stringValue(mixed $node): ?string
    {
        $node = self::unwrap($node);
        if ($node instanceof N\StringLiteral) {
            return (string) $node->getValue();
        }
        if ($node instanceof N\TemplateLiteral && $node->getExpressions() === []) {
            return implode('', array_map(static fn (N\TemplateElement $q): string => (string) $q->getValue(), $node->getQuasis()));
        }

        return null;
    }
}
