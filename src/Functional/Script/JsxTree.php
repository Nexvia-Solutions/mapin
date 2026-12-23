<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Mapin\Functional\Surface\HtmlNode;
use Mapin\Functional\Surface\Text;
use Peast\Syntax\Node as N;
use Peast\Traverser;

/**
 * Draws a React component as the markup tree the surface reader already reads (HtmlNode), so a
 * JSX screen gets its fields, buttons, labels and sections by the same rules as a Blade one.
 *
 * What it does with each piece of JSX:
 * - an HTML element becomes an element (`className` is `class`, `htmlFor` is `for`);
 * - a component of the project is drawn in place with the props it was given here, the way
 *   Blade draws an `@include`: its own components, the ones it imports, `memo()` and `lazy()`;
 * - a component from a package (or one that cannot be found) stays a tag, `x-` and its name in
 *   kebab case, so `functional.components` can say what it is (`'x-date-picker' => 'date'`);
 * - `cond && <X/>`, `a ? <X/> : <Y/>` and an early `return` put their condition, as it is written,
 *   on what they draw (`data-mapin-if`); `.map()` draws its item once, marked as repeated;
 * - an expression in text or in an attribute is not evaluated: it is a marked variable, unless it
 *   is a literal or a prop that was given a literal.
 *
 * React state is not simulated: what the screen shows after a click is the condition on it, never
 * a guess of whether it holds. Each event handler is kept with its scope (`data-mapin-handler`), for
 * ScriptHandlers to follow to the requests it makes.
 */
final class JsxTree
{
    public const IF_ATTR = 'data-mapin-if';

    public const HANDLER_ATTR = 'data-mapin-handler';

    public const CHANGE_ATTR = 'data-mapin-change';

    /** An element whose inline style covers the screen (`position: fixed` with `inset: 0`): a modal's backdrop. */
    public const OVERLAY_ATTR = 'data-mapin-overlay';

    /** An element whose click only closes something (`onClose`, `setOpen(false)`, a click on itself and not its content). */
    public const CLOSES_ATTR = 'data-mapin-closes';

    public const CONTROLLED_ATTR = 'data-mapin-controlled';

    public const CONDITION_SEPARATOR = "\x1f";

    private const ACTION_EVENTS = ['onClick', 'onSubmit', 'onDoubleClick', 'onMouseDown', 'onPointerDown'];

    private const MAX_NODES = 40_000;

    /** @var array<int, array{expr: N\Node, scope: Scope, event: string}> */
    public array $handlers = [];

    /** @var array<string, true> the modules something of the screen was drawn from */
    private array $drawn = [];

    /** @var array<string, array{kind: string, detail: string}> */
    private array $limits = [];

    /** The key a spread this reader cannot read leaves among the props: any prop may have been given. */
    private const OPEN_PROPS = '...';

    /** @var array<int, true> component and helper functions being drawn, to stop a cycle */
    private array $stack = [];

    /** @var array<string, true> names whose assigned values are being drawn (function id|name), to stop a cycle */
    private array $assigning = [];

    private int $nodes = 0;

    /** @var \WeakMap<N\Node, bool> whether a node has JSX in it, kept with the node */
    private \WeakMap $jsxCache;

    public function __construct(
        private readonly ScriptModules $modules,
        private readonly int $maxDepth = 16,
    ) {
        $this->jsxCache = new \WeakMap;
    }

    /** @return array<int, array{kind: string, detail: string}> */
    public function limits(): array
    {
        return array_values($this->limits);
    }

    /** @return string[] the modules something of the screen was drawn from */
    public function drawnModules(): array
    {
        return array_keys($this->drawn);
    }

    /** Draws what `render(<Component ...props />)` mounts, inside the element it mounts on. */
    public function mount(ScriptModule $module, string $component, ?N\JSX\JSXOpeningElement $opening, ?string $condition, HtmlNode $parent): void
    {
        $scope = new Scope($module);
        $props = $opening !== null ? $this->propsOf($opening, [], $scope) : [];
        $this->drawComponent($component, $props, $opening?->getAttributes() ?? [], [], $scope, $parent, $condition !== null ? [$condition] : [], 0, ScriptSource::line($opening ?? $module->program));
    }

    // ------------------------------------------------------------------ expressions

    /** @param string[] $conds */
    private function draw(mixed $node, Scope $scope, HtmlNode $parent, array $conds, int $depth): void
    {
        $node = ScriptMounts::unwrap($node);
        if ($node === null || $this->nodes > self::MAX_NODES) {
            if ($this->nodes > self::MAX_NODES) {
                $this->limit('size', 'the screen draws more than '.self::MAX_NODES.' elements: the rest is not read');
            }

            return;
        }

        switch (true) {
            case $node instanceof N\JSX\JSXText:
                $this->text($parent, html_entity_decode((string) $node->getValue(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return;
            case $node instanceof N\JSX\JSXExpressionContainer:
                $this->draw($node->getExpression(), $scope, $parent, $conds, $depth);

                return;
            case $node instanceof N\JSX\JSXEmptyExpression:
                return;
            case $node instanceof N\JSX\JSXElement:
                $this->element($node, $scope, $parent, $conds, $depth);

                return;
            case $node instanceof N\JSX\JSXFragment:
                foreach ($node->getChildren() as $child) {
                    $this->draw($child, $scope, $parent, $conds, $depth);
                }

                return;
            case $node instanceof N\LogicalExpression:
                if ($node->getOperator() === '&&') {
                    [$known, $text] = $this->evaluate($node->getLeft(), $scope);
                    if ($known !== false) {
                        $this->draw($node->getRight(), $scope, $parent, $known === true ? $conds : [...$conds, $text], $depth);
                    }

                    return;
                }
                $this->draw($node->getLeft(), $scope, $parent, $conds, $depth);
                [$known, $text] = $this->evaluate($node->getLeft(), $scope);
                if ($known !== true) {
                    $this->draw($node->getRight(), $scope, $parent, $known === false ? $conds : [...$conds, '!('.$text.')'], $depth);
                }

                return;
            case $node instanceof N\ConditionalExpression:
                if (self::isTexty($node)) {
                    // {saving ? 'Saving...' : 'Save'}: both texts, the way the Blade reader writes a ternary.
                    $this->text($parent, $this->textOf($node, $scope));

                    return;
                }
                [$known, $test] = $this->evaluate($node->getTest(), $scope);
                if ($known !== false) {
                    $this->draw($node->getConsequent(), $scope, $parent, $known === true ? $conds : [...$conds, $test], $depth);
                }
                if ($known !== true) {
                    $this->draw($node->getAlternate(), $scope, $parent, $known === false ? $conds : [...$conds, '!('.$test.')'], $depth);
                }

                return;
            case $node instanceof N\ArrayExpression:
                foreach ($node->getElements() as $element) {
                    $this->draw($element, $scope, $parent, $conds, $depth);
                }

                return;
            case $node instanceof N\SequenceExpression:
                $expressions = $node->getExpressions();
                $this->draw(end($expressions), $scope, $parent, $conds, $depth);

                return;
            case $node instanceof N\CallExpression:
                $this->call($node, $scope, $parent, $conds, $depth);

                return;
            case $node instanceof N\Identifier:
                $this->identifier($node->getName(), $node, $scope, $parent, $conds, $depth);

                return;
            case $node instanceof N\MemberExpression:
                $prop = $this->memberProp($node, $scope);
                if ($prop !== null) {
                    $this->drawProp($prop, $parent, $conds, $depth);

                    return;
                }
                $drawn = false;
                foreach ($this->memberValues($node, $scope) as [$value, $valueScope]) {
                    if (($value instanceof N\Identifier || $this->hasJsx($value)) && ! isset($this->stack[spl_object_id($value)])) {
                        $this->stack[spl_object_id($value)] = true;
                        $this->draw($value, $valueScope, $parent, $conds, $depth + 1);
                        unset($this->stack[spl_object_id($value)]);
                        $drawn = true;
                    }
                }
                if (! $drawn) {
                    $this->text($parent, Text::variable($scope->module->text->text($node, 40)));
                }

                return;
            case $node instanceof N\StringLiteral:
                $this->text($parent, (string) $node->getValue());

                return;
            case $node instanceof N\TemplateLiteral:
                $this->text($parent, $this->template($node, $scope));

                return;
            case $node instanceof N\NumericLiteral:
                $this->text($parent, (string) $node->getRaw());

                return;
            case $node instanceof N\BooleanLiteral || $node instanceof N\NullLiteral:
                return;
            default:
                $this->text($parent, Text::variable($scope->module->text->text($node, 40)));
        }
    }

    /** @param string[] $conds */
    private function call(N\CallExpression $call, Scope $scope, HtmlNode $parent, array $conds, int $depth): void
    {
        $callee = ScriptMounts::unwrap($call->getCallee());
        $args = $call->getArguments();
        $method = $callee instanceof N\MemberExpression && ! $callee->getComputed() ? ScriptMounts::propertyName($callee->getProperty()) : null;

        // list.map(item => <Row/>): one row, repeated.
        if (in_array($method, ['map', 'flatMap'], true) && isset($args[0])) {
            $this->drawFunction($args[0], $scope, $parent, $conds, $depth, 1);

            return;
        }
        // Array.from(x, (_, i) => <Row/>)
        if ($method === 'from' && isset($args[1])) {
            $this->drawFunction($args[1], $scope, $parent, $conds, $depth, 1);

            return;
        }
        // useMemo(() => <Rows/>, [deps]): what the function returns is the value.
        if (Scope::isHook($call, 'useMemo') && isset($args[0]) && $this->isFunction($args[0])) {
            $this->drawFunction($args[0], $scope, $parent, $conds, $depth, 0);

            return;
        }
        // createPortal(<Modal/>, document.body)
        if (($callee instanceof N\Identifier && $callee->getName() === 'createPortal' || $method === 'createPortal') && isset($args[0])) {
            $this->draw($args[0], $scope, $parent, $conds, $depth);

            return;
        }
        // {(() => { const row = <div/>; return row; })()}: a function called where it is written.
        if ($this->isFunction($callee)) {
            $this->drawFunction($callee, $scope, $parent, $conds, $depth, 0);

            return;
        }
        // A helper that returns JSX: renderRow(x), or a render prop the caller gave.
        if ($callee instanceof N\Identifier) {
            $found = $scope->lookup($callee->getName(), $this->modules);
            if (isset($found['prop']) && $found['prop']->expr !== null && $found['prop']->scope !== null) {
                $this->drawFunction($found['prop']->expr, $found['prop']->scope, $parent, $conds, $depth, 0);

                return;
            }
            $helper = isset($found['node']) ? $this->callbackOf($found['node']) : null;
            if ($helper !== null && isset($found['scope']) && $this->hasJsx($helper)) {
                $this->drawFunction($helper, $found['scope'], $parent, $conds, $depth, 0);

                return;
            }
        }
        $this->text($parent, Text::variable($scope->module->text->text($call, 40)));
    }

    /**
     * Draws what a function returns (a `.map()` callback, a helper, a render prop), in a scope of
     * its own inside `$scope`.
     *
     * @param  string[]  $conds
     */
    private function drawFunction(mixed $fn, Scope $scope, HtmlNode $parent, array $conds, int $depth, int $loops): void
    {
        $fn = ScriptMounts::unwrap($fn);
        if ($fn instanceof N\Identifier) {
            $found = $scope->lookup($fn->getName(), $this->modules);
            $helper = isset($found['node']) ? $this->callbackOf($found['node']) : null;
            if ($helper !== null && isset($found['scope'])) {
                [$fn, $scope] = [$helper, $found['scope']];
            } else {
                return;
            }
        }
        if (! $this->isFunction($fn) || isset($this->stack[spl_object_id($fn)]) || $depth >= $this->maxDepth) {
            return;
        }
        $this->stack[spl_object_id($fn)] = true;
        $inner = $scope->inner($fn, $scope->loops + $loops);
        foreach ($this->returnsOf($fn, $inner) as [$expr, $returnConds]) {
            $this->draw($expr, $inner, $parent, [...$conds, ...$returnConds], $depth + 1);
        }
        unset($this->stack[spl_object_id($fn)]);
    }

    /** @param string[] $conds */
    private function identifier(string $name, N\Node $node, Scope $scope, HtmlNode $parent, array $conds, int $depth): void
    {
        $found = $scope->lookup($name, $this->modules);
        if (isset($found['prop'])) {
            $this->drawProp($found['prop'], $parent, $conds, $depth);

            return;
        }
        if (isset($found['reassigned'], $found['scope']) && $this->drawAssigned($name, $found['scope'], $parent, $conds, $depth)) {
            return;
        }
        if (isset($found['node'], $found['scope']) && ! $this->isFunction($found['node']) && $this->hasJsx($found['node']) && ! isset($this->stack[spl_object_id($found['node'])])) {
            // const content = <div/>; ... {content}
            $this->stack[spl_object_id($found['node'])] = true;
            $this->draw($found['node'], $found['scope'], $parent, $conds, $depth + 1);
            unset($this->stack[spl_object_id($found['node'])]);

            return;
        }
        $this->text($parent, Text::variable($name));
    }

    /**
     * `let content; if (a) content = <A/>; else content = <B/>;`: each value the name can hold
     * where it is drawn, with the conditions that give it that value. False when none of them
     * has JSX, for the caller to write the name as text.
     *
     * @param  string[]  $conds
     */
    private function drawAssigned(string $name, Scope $declared, HtmlNode $parent, array $conds, int $depth): bool
    {
        $where = $declared->function ?? $declared->module->program;
        $key = spl_object_id($where).'|'.$name;
        if (isset($this->assigning[$key]) || $depth >= $this->maxDepth) {
            return false;
        }
        $body = $where instanceof N\Function_ ? $where->getBody() : $where;
        $statements = $body instanceof N\BlockStatement || $body instanceof N\Program ? $body->getBody() : [];
        $values = array_values(array_filter($this->assignedFlow($name, $statements, [], [], $declared), fn (array $v): bool => $this->hasJsx($v[0])));
        if ($values === []) {
            return false;
        }
        $this->assigning[$key] = true;
        foreach ($values as [$value, $valueConds]) {
            $this->draw($value, $declared, $parent, [...$conds, ...$valueConds], $depth + 1);
        }
        unset($this->assigning[$key]);

        return true;
    }

    /**
     * The values `$name` may hold after `$statements`, each with the conditions it holds it
     * under: an `if` gives the value its branch assigns its test, and a value an `if` leaves in
     * one branch only the test of that branch. An assignment this reader does not follow step by
     * step (in a loop, a `switch`, a callback) is one more value it may hold.
     *
     * @param  array<int, mixed>  $statements
     * @param  array<int, array{0: N\Node, 1: string[]}>  $values
     * @param  string[]  $conds
     * @return array<int, array{0: N\Node, 1: string[]}>
     */
    private function assignedFlow(string $name, array $statements, array $values, array $conds, Scope $scope): array
    {
        foreach ($statements as $st) {
            if ($st instanceof N\VariableDeclaration) {
                foreach ($st->getDeclarations() as $d) {
                    if ($d->getId() instanceof N\Identifier && $d->getId()->getName() === $name) {
                        $init = ScriptMounts::valueOf($d);
                        $values = $init !== null ? [[$init, $conds]] : [];
                    }
                }

                continue;
            }
            $expr = $st instanceof N\ExpressionStatement ? ScriptMounts::unwrap($st->getExpression()) : null;
            if ($expr instanceof N\AssignmentExpression && $expr->getOperator() === '='
                && $expr->getLeft() instanceof N\Identifier && $expr->getLeft()->getName() === $name) {
                $values = [[$expr->getRight(), $conds]];

                continue;
            }
            if ($st instanceof N\IfStatement) {
                [$known, $test] = $this->evaluate($st->getTest(), $scope);
                $then = $known === false ? null : $this->assignedFlow($name, self::statementsOf($st->getConsequent()), $values, $known === true ? $conds : [...$conds, $test], $scope);
                /** @var ?N\Statement $alternate Peast types it as always there; an `if` without `else` has none. */
                $alternate = $st->getAlternate();
                $else = $known === true ? null : $this->assignedFlow($name, $alternate !== null ? self::statementsOf($alternate) : [], $values, $known === false ? $conds : [...$conds, '!('.$test.')'], $scope);
                $values = self::joinBranches($values, $then, $else, $test);

                continue;
            }
            if ($st instanceof N\BlockStatement) {
                $values = $this->assignedFlow($name, $st->getBody(), $values, $conds, $scope);

                continue;
            }
            if ($st instanceof N\Node) {
                $st->traverse(function (N\Node $node) use ($name, $conds, &$values) {
                    if ($node instanceof N\AssignmentExpression && $node->getOperator() === '='
                        && $node->getLeft() instanceof N\Identifier && $node->getLeft()->getName() === $name) {
                        $values[] = [$node->getRight(), $conds];
                    }

                    return null;
                });
            }
        }

        return $values;
    }

    /**
     * The values after an `if`: one both branches keep stays as it was; one a branch replaced is
     * held only under the other branch's test, plus whatever that branch added to it (a nested
     * `if` that left it in place only when its own test failed). A value both keep loses what
     * either branch added: it holds when neither nested test replaced it, which a list of
     * conditions that must all hold cannot say (SPEC.md section 4.4.1).
     *
     * @param  array<int, array{0: N\Node, 1: string[]}>  $before
     * @param  ?array<int, array{0: N\Node, 1: string[]}>  $then  null when the test is known false
     * @param  ?array<int, array{0: N\Node, 1: string[]}>  $else  null when the test is known true
     * @return array<int, array{0: N\Node, 1: string[]}>
     */
    private static function joinBranches(array $before, ?array $then, ?array $else, string $test): array
    {
        if ($then === null || $else === null) {
            return $then ?? $else ?? $before;
        }
        // The conditions each value left a branch with, the first time it is listed there.
        $condsIn = static function (array $list): array {
            $out = [];
            foreach ($list as [$value, $valueConds]) {
                $out[spl_object_id($value)] ??= $valueConds;
            }

            return $out;
        };
        $inThen = $condsIn($then);
        $inElse = $condsIn($else);
        $old = $condsIn($before);
        $out = [];
        foreach ($before as [$value, $valueConds]) {
            $id = spl_object_id($value);
            if (isset($inThen[$id], $inElse[$id])) {
                $out[] = [$value, $valueConds];
            } elseif (isset($inThen[$id])) {
                $out[] = [$value, [...$valueConds, $test, ...array_slice($inThen[$id], count($valueConds))]];
            } elseif (isset($inElse[$id])) {
                $out[] = [$value, [...$valueConds, '!('.$test.')', ...array_slice($inElse[$id], count($valueConds))]];
            }
        }
        foreach ([...$then, ...$else] as $entry) {
            if (! isset($old[spl_object_id($entry[0])])) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * The function a helper name stands for: the function itself, or the one `useCallback()` (or
     * a `useMemo()` that returns a function) wraps.
     */
    private function callbackOf(N\Node $node): ?N\Node
    {
        $node = ScriptMounts::unwrap($node);
        if ($this->isFunction($node)) {
            return $node;
        }
        if ($node instanceof N\CallExpression && Scope::isHook($node, 'useCallback', 'useMemo')) {
            $fn = ScriptMounts::unwrap($node->getArguments()[0] ?? null);
            if (! $this->isFunction($fn)) {
                return null;
            }
            if (Scope::isHook($node, 'useCallback')) {
                return $fn;
            }
            // useMemo(() => (row) => <Row/>): the function the memo returns.
            $inner = $fn instanceof N\ArrowFunctionExpression && $fn->getExpression() ? ScriptMounts::unwrap($fn->getBody()) : null;

            return $this->isFunction($inner) ? $inner : null;
        }

        return null;
    }

    /** @param string[] $conds */
    private function drawProp(Prop $prop, HtmlNode $parent, array $conds, int $depth): void
    {
        if ($prop->isChildren) {
            foreach ($prop->children as $child) {
                $this->draw($child, $prop->scope ?? throw new \LogicException('children without scope'), $parent, $conds, $depth);
            }

            return;
        }
        if ($prop->expr !== null && $prop->scope !== null) {
            $this->draw($prop->expr, $prop->scope, $parent, $conds, $depth);

            return;
        }
        if ($prop->text !== null) {
            $this->text($parent, $prop->text);
        }
    }

    // ------------------------------------------------------------------ elements and components

    /** @param string[] $conds */
    private function element(N\JSX\JSXElement $el, Scope $scope, HtmlNode $parent, array $conds, int $depth): void
    {
        $opening = $el->getOpeningElement();
        $name = ScriptMounts::tagName($opening->getName());
        if ($name === null) {
            return;
        }
        $line = ScriptSource::line($el);
        $intrinsic = ! str_contains($name, '.') && ctype_lower($name[0]);
        if (! $intrinsic) {
            $props = $this->propsOf($opening, $el->getChildren(), $scope);
            $this->drawComponent($name, $props, $opening->getAttributes(), $el->getChildren(), $scope, $parent, $conds, $depth, $line);

            return;
        }

        $attrs = $this->attributes($opening->getAttributes(), $scope, $name);
        $node = $this->node($parent, strtolower($name), $attrs, $line, $scope, $conds);
        foreach ($el->getChildren() as $child) {
            $this->draw($child, $scope, $node, [], $depth);
        }
    }

    /**
     * @param  array<string, Prop>  $props
     * @param  array<int, mixed>  $attributes  the JSX attributes, to write a package component's tag
     * @param  array<int, mixed>  $children
     * @param  string[]  $conds
     */
    private function drawComponent(string $name, array $props, array $attributes, array $children, Scope $scope, HtmlNode $parent, array $conds, int $depth, int $line): void
    {
        $resolved = $this->resolveComponent($name, $scope);
        if ($resolved !== null && $depth < $this->maxDepth && ! isset($this->stack[spl_object_id($resolved['fn'])])) {
            $this->renderComponent($resolved['fn'], $resolved['scope'], $resolved['class'], $props, $parent, $conds, $depth + 1);

            return;
        }
        if ($resolved !== null && $depth >= $this->maxDepth) {
            $this->limit('depth:'.$name, "the component {$name} is nested more than {$this->maxDepth} components deep: it is not drawn");
        }
        if ($resolved === null) {
            $this->notFound($name, $scope);
        }
        // A component this reader does not draw stays a tag, with its literal props as attributes.
        $attrs = $this->attributes($attributes, $scope, $name);
        foreach (['value', 'onchange', 'selected', 'checked', 'defaultvalue'] as $controlled) {
            if (array_key_exists($controlled, $attrs)) {
                $attrs[self::CONTROLLED_ATTR] = '';
                break;
            }
        }
        if (! isset($attrs['id']) && isset($attrs['inputid'])) {
            $attrs['id'] = $attrs['inputid'];
        }
        $node = $this->node($parent, 'x-'.self::kebab($name), $attrs, $line, $scope, $conds);
        foreach ($children as $child) {
            $this->draw($child, $scope, $node, [], $depth);
        }
    }

    /**
     * @param  array<string, Prop>  $props
     * @param  string[]  $conds
     */
    private function renderComponent(N\Node $fn, Scope $defined, bool $isClass, array $props, HtmlNode $parent, array $conds, int $depth): void
    {
        $id = spl_object_id($fn);
        $this->stack[$id] = true;
        $bound = [];
        $absent = [];
        $propsName = $isClass ? 'this.props' : null;
        $params = $fn instanceof N\Function_ ? $fn->getParams() : [];
        $first = $params[0] ?? null;
        if ($first instanceof N\AssignmentPattern) {
            $first = $first->getLeft();
        }
        // Props a spread may have given without this reader seeing them are unknown, not absent.
        $open = isset($props[self::OPEN_PROPS]);
        $rest = [];
        if ($first instanceof N\ObjectPattern) {
            $taken = [];
            foreach (ScriptMounts::entriesOf($first) as $property) {
                if ($property instanceof N\RestElement && $property->getArgument() instanceof N\Identifier) {
                    $rest[] = $property->getArgument()->getName();

                    continue;
                }
                if (! $property instanceof N\Property) {
                    continue;
                }
                $taken[] = ScriptMounts::propertyName($property->getKey());
                $key = ScriptMounts::propertyName($property->getKey());
                $value = $property->getValue();
                $default = null;
                if ($value instanceof N\AssignmentPattern) {
                    $default = $value->getRight();
                    $value = $value->getLeft();
                }
                if ($key === null || ! $value instanceof N\Identifier) {
                    continue;
                }
                if (isset($props[$key])) {
                    $bound[$value->getName()] = $props[$key];
                } elseif ($default !== null && ! $open) {
                    $literal = ScriptMounts::stringValue($default);
                    $bound[$value->getName()] = $literal !== null ? Prop::literal($literal) : new Prop(null, $default instanceof N\Node ? $default : null, $defined);
                } elseif (! $open) {
                    $absent[] = $value->getName();
                }
            }
            if ($rest !== []) {
                $rest = array_fill_keys($rest, array_diff_key($props, array_flip(array_filter($taken, 'is_string'))));
            }
        } elseif ($first instanceof N\Identifier) {
            $propsName = $first->getName();
        }
        $outer = $defined->function !== null ? $defined : null;
        $scope = new Scope($defined->module, $fn, $bound, $propsName, $outer, $defined->loops, $props);
        $scope->absent = $absent;
        $scope->rest = $rest;
        foreach ($this->returnsOf($fn, $scope) as [$expr, $returnConds]) {
            $this->draw($expr, $scope, $parent, [...$conds, ...$returnConds], $depth);
        }
        unset($this->stack[$id]);
    }

    /**
     * The function a component name stands for here: a function, an arrow, `memo()`/`forwardRef()`
     * around one, `lazy(() => import('./X'))`, or the `render()` of a class.
     *
     * @return ?array{fn: N\Node, scope: Scope, class: bool}
     */
    private function resolveComponent(string $name, Scope $scope, int $hops = 0): ?array
    {
        if (str_contains($name, '.')) {
            [$object, $member] = explode('.', $name, 2);
            $found = $scope->lookup($object, $this->modules);
            if (isset($found['import']) && $found['import']['name'] === '*' && ! str_contains($member, '.')) {
                $export = $this->modules->export($found['import']['module'], $member);

                return $export !== null ? $this->componentOf($export['node'], new Scope($export['module']), $hops) : null;
            }

            return null;
        }
        $found = $scope->lookup($name, $this->modules);
        if (isset($found['import']['module']) && ($error = $this->modules->error($found['import']['module'])) !== null) {
            $this->limit('module:'.$found['import']['module'], "{$found['import']['module']} could not be read ({$error}): its components are not drawn");
        }
        if (! isset($found['node'], $found['scope'])) {
            return null;
        }

        return $this->componentOf($found['node'], $found['scope'], $hops);
    }

    /**
     * Why a component name of the project is not drawn: imported from a file that is not there or
     * does not export it, through an alias this reader does not follow, or declared nowhere. A
     * component a package exports stays a tag without a limit: the screen reads it by its kind
     * (`functional.components`), as a Blade component.
     */
    private function notFound(string $name, Scope $scope): void
    {
        $local = explode('.', $name, 2)[0];
        $found = $scope->lookup($local, $this->modules);
        $import = $scope->module->imports[$local] ?? null;
        $where = $scope->module->path;
        if (isset($found['import']) && $import !== null) {
            $spec = $import['spec'];
            $relative = str_starts_with($spec, '.') || str_starts_with($spec, '/');
            if ($relative && $found['import']['module'] === $spec) {
                $this->limit('missing:'.$where.':'.$local, "{$name} is imported from {$spec} in {$where}, which is not found: it is not drawn");
            } elseif ($relative && $found['import']['name'] !== '*') {
                $this->limit('missing:'.$where.':'.$local, "{$found['import']['module']} does not export {$import['imported']}, which {$where} imports as {$local}: it is not drawn");
            } elseif ($relative) {
                $this->limit('missing:'.$where.':'.$name, "{$found['import']['module']} does not export ".explode('.', $name, 2)[1].", which {$where} uses as {$name}: it is not drawn");
            } elseif (preg_match('#^[@~\#]/#', $spec) === 1) {
                $this->limit('missing:'.$where.':'.$local, "{$name} is imported from {$spec} in {$where}, through an alias this reader does not follow: it is not drawn");
            }

            return;
        }
        if ($found === null) {
            $this->limit('missing:'.$where.':'.$local, "{$name} is not declared or imported in {$where}: it is not drawn");
        } elseif (isset($found['node']) && ! isset($found['prop'])) {
            $this->limit('missing:'.$where.':'.$local, "{$name} stands for {$scope->module->text->text($found['node'], 60)} in {$where}, which this reader does not follow to a component: it is not drawn");
        }
    }

    /** @return ?array{fn: N\Node, scope: Scope, class: bool} */
    private function componentOf(N\Node $node, Scope $scope, int $hops): ?array
    {
        $node = ScriptMounts::unwrap($node);
        if ($hops > 4) {
            return null;
        }
        // A declaration, an expression or an arrow: Peast's arrow is no FunctionExpression.
        if ($node instanceof N\Function_) {
            return ['fn' => $node, 'scope' => $scope, 'class' => false];
        }
        if ($node instanceof N\ClassDeclaration || $node instanceof N\ClassExpression) {
            foreach ($node->getBody()->getBody() as $member) {
                if ($member instanceof N\MethodDefinition && ScriptMounts::propertyName($member->getKey()) === 'render') {
                    return ['fn' => $member->getValue(), 'scope' => $scope, 'class' => true];
                }
            }

            return null;
        }
        if ($node instanceof N\Identifier) {
            $found = $scope->lookup($node->getName(), $this->modules);

            return isset($found['node'], $found['scope']) ? $this->componentOf($found['node'], $found['scope'], $hops + 1) : null;
        }
        if ($node instanceof N\CallExpression) {
            $callee = ScriptMounts::unwrap($node->getCallee());
            $fn = $callee instanceof N\Identifier ? $callee->getName() : ($callee instanceof N\MemberExpression ? ScriptMounts::propertyName($callee->getProperty()) : null);
            $arg = $node->getArguments()[0] ?? null;
            if (in_array($fn, ['memo', 'forwardRef', 'observer', 'withRouter'], true) && $arg !== null) {
                return $this->componentOf($arg, $scope, $hops + 1);
            }
            if ($fn === 'lazy' && $arg !== null) {
                // lazy(() => import('./X')): the default export of ./X.
                $import = null;
                ScriptMounts::unwrap($arg)->traverse(function (N\Node $n) use (&$import) {
                    if ($n instanceof N\ImportExpression && $import === null) {
                        $import = ScriptMounts::stringValue($n->getSource());
                    }
                });
                $path = is_string($import) ? $this->modules->resolve($scope->module->path, $import) : null;
                $export = $path !== null ? $this->modules->export($path, 'default') : null;

                return $export !== null ? $this->componentOf($export['node'], new Scope($export['module']), $hops + 1) : null;
            }
        }

        return null;
    }

    /**
     * The props a component is given at this place: literals as text, everything else as the
     * caller's expression with the caller's scope, the children as `children`.
     *
     * @param  array<int, mixed>  $children
     * @return array<string, Prop>
     */
    private function propsOf(N\JSX\JSXOpeningElement $opening, array $children, Scope $scope): array
    {
        $props = [];
        foreach ($opening->getAttributes() as $attribute) {
            if ($attribute instanceof N\JSX\JSXSpreadAttribute) {
                // <Box {...props} />: the props of an object this reader can read; any prop at
                // all when it cannot.
                $spread = $this->spreadProps($attribute->getArgument(), $scope);
                foreach ($spread ?? [self::OPEN_PROPS => Prop::literal('...')] as $key => $prop) {
                    $props[$key] = $prop;
                }

                continue;
            }
            if (! $attribute instanceof N\JSX\JSXAttribute) {
                continue;
            }
            $name = self::attributeName($attribute);
            $value = $attribute->getValue();
            if ($value === null) {
                $props[$name] = Prop::literal('true');
            } elseif ($value instanceof N\StringLiteral) {
                $props[$name] = Prop::literal(html_entity_decode((string) $value->getValue(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            } elseif ($value instanceof N\JSX\JSXExpressionContainer) {
                $expr = ScriptMounts::unwrap($value->getExpression());
                $literal = ScriptMounts::stringValue($expr);
                $props[$name] = $literal !== null ? Prop::literal($literal) : new Prop(null, $expr, $scope);
            } else {
                $props[$name] = new Prop(null, $value, $scope);
            }
        }
        $meaningful = array_values(array_filter($children, static fn ($c): bool => ! ($c instanceof N\JSX\JSXText && trim((string) $c->getValue()) === '')));
        if ($meaningful !== []) {
            $props['children'] = new Prop(null, null, $scope, $meaningful, true);
        }

        return $props;
    }

    /**
     * The props a spread gives: the properties of an object literal (written there, or held by a
     * name that is never given another one), the props of the component the spread sits in
     * (`{...props}`), or the rest of its destructured props (`{...rest}`). Null when it is none of
     * those.
     *
     * @return ?array<string, Prop>
     */
    private function spreadProps(mixed $arg, Scope $scope, int $hops = 0): ?array
    {
        $arg = ScriptMounts::unwrap($arg);
        if ($hops > 4) {
            return null;
        }
        if ($arg instanceof N\Identifier) {
            $name = $arg->getName();
            $own = $scope->allProps($name) ?? $scope->restProps($name);
            if ($own !== null) {
                return $own;
            }
            $found = $scope->lookup($name, $this->modules);
            if (isset($found['node'], $found['scope']) && ! isset($found['reassigned'])) {
                return $this->spreadProps($found['node'], $found['scope'], $hops + 1);
            }

            return null;
        }
        if (! $arg instanceof N\ObjectExpression) {
            return null;
        }
        $props = [];
        foreach (ScriptMounts::entriesOf($arg) as $property) {
            if ($property instanceof N\SpreadElement) {
                $inner = $this->spreadProps($property->getArgument(), $scope, $hops + 1);
                if ($inner === null) {
                    return null;
                }
                $props = [...$props, ...$inner];

                continue;
            }
            $key = $property instanceof N\Property && ! $property->getComputed() ? ScriptMounts::propertyName($property->getKey()) : null;
            if ($key === null) {
                return null;
            }
            $value = ScriptMounts::unwrap($property->getValue());
            $literal = ScriptMounts::stringValue($value);
            $props[$key] = $literal !== null ? Prop::literal($literal) : new Prop(null, $value instanceof N\Node ? $value : null, $scope);
        }

        return $props;
    }

    /**
     * What a function returns, each with the conditions on the way to it: the `if` around it, the
     * `case` it is in, and every earlier `if (...) return` it got past.
     *
     * @return array<int, array{0: N\Node, 1: string[]}>
     */
    private function returnsOf(N\Node $fn, Scope $scope): array
    {
        if ($fn instanceof N\ArrowFunctionExpression && $fn->getExpression()) {
            return [[$fn->getBody(), []]];
        }
        $body = $fn instanceof N\Function_ ? $fn->getBody() : null;
        if (! $body instanceof N\BlockStatement) {
            return [];
        }
        $out = [];
        $this->collectReturns($body->getBody(), [], $scope, $out);

        return $out;
    }

    /**
     * @param  array<int, mixed>  $statements
     * @param  string[]  $conds
     * @param  array<int, array{0: N\Node, 1: string[]}>  $out
     * @return bool whether the list always returns
     */
    private function collectReturns(array $statements, array $conds, Scope $scope, array &$out): bool
    {
        foreach ($statements as $st) {
            if ($st instanceof N\ReturnStatement) {
                $arg = ScriptMounts::unwrap($st->getArgument());
                if ($arg !== null && ! $arg instanceof N\NullLiteral && ! $arg instanceof N\BooleanLiteral) {
                    $out[] = [$arg, $conds];
                }

                return true;
            }
            if ($st instanceof N\ThrowStatement) {
                return true;
            }
            if ($st instanceof N\IfStatement) {
                [$known, $test] = $this->evaluate($st->getTest(), $scope);
                if ($known === true) {
                    if ($this->collectReturns(self::statementsOf($st->getConsequent()), $conds, $scope, $out)) {
                        return true;
                    }

                    continue;
                }
                if ($known === false) {
                    if ($st->getAlternate() !== null && $this->collectReturns(self::statementsOf($st->getAlternate()), $conds, $scope, $out)) {
                        return true;
                    }

                    continue;
                }
                $then = $this->collectReturns(self::statementsOf($st->getConsequent()), [...$conds, $test], $scope, $out);
                $else = $st->getAlternate() !== null && $this->collectReturns(self::statementsOf($st->getAlternate()), [...$conds, '!('.$test.')'], $scope, $out);
                if ($then && $else) {
                    return true;
                }
                if ($then) {
                    $conds[] = '!('.$test.')';
                } elseif ($else) {
                    $conds[] = $test;
                }

                continue;
            }
            if ($st instanceof N\BlockStatement) {
                if ($this->collectReturns($st->getBody(), $conds, $scope, $out)) {
                    return true;
                }

                continue;
            }
            if ($st instanceof N\SwitchStatement) {
                $discriminant = $scope->module->text->text($st->getDiscriminant(), 60);
                foreach ($st->getCases() as $case) {
                    $caseCond = $case->getTest() instanceof N\Node ? $discriminant.' === '.$scope->module->text->text($case->getTest(), 60) : 'default';
                    $this->collectReturns($case->getConsequent(), [...$conds, $caseCond], $scope, $out);
                }

                continue;
            }
            if ($st instanceof N\TryStatement) {
                $this->collectReturns($st->getBlock()->getBody(), $conds, $scope, $out);
            }
        }

        return false;
    }

    /** @return array<int, mixed> */
    private static function statementsOf(mixed $statement): array
    {
        return $statement instanceof N\BlockStatement ? $statement->getBody() : [$statement];
    }

    // ------------------------------------------------------------------ attributes

    /**
     * @param  array<int, mixed>  $attributes
     * @return array<string, string|true>
     */
    private function attributes(array $attributes, Scope $scope, string $tag): array
    {
        $attrs = [];
        foreach ($attributes as $attribute) {
            if (! $attribute instanceof N\JSX\JSXAttribute) {
                continue;
            }
            $jsxName = self::attributeName($attribute);
            $value = $attribute->getValue();
            $expr = $value instanceof N\JSX\JSXExpressionContainer ? ScriptMounts::unwrap($value->getExpression()) : $value;

            if (preg_match('/^on[A-Z]/', $jsxName) === 1) {
                $attrs[strtolower($jsxName)] = '';
                if ($expr instanceof N\Node && ! $expr instanceof N\JSX\JSXEmptyExpression) {
                    if (in_array($jsxName, self::ACTION_EVENTS, true) && ! self::onlyStopsTheEvent($expr)) {
                        // Every action event of the element, space separated: `onMouseDown` that
                        // only keeps the focus and `onClick` that does the work are both kept.
                        $attrs[self::HANDLER_ATTR] = trim(($attrs[self::HANDLER_ATTR] ?? '').' '.$this->handler($expr, $scope, $jsxName));
                        if (self::closes($scope->module->text->text($expr, 200))) {
                            $attrs[self::CLOSES_ATTR] = '';
                        }
                    } elseif ($jsxName === 'onChange' && ! isset($attrs[self::CHANGE_ATTR])) {
                        $attrs[self::CHANGE_ATTR] = (string) $this->handler($expr, $scope, $jsxName);
                    }
                }

                continue;
            }
            if ($jsxName === 'style' && $this->coversScreen($value)) {
                $attrs[self::OVERLAY_ATTR] = 'true';
            }
            $name = match ($jsxName) {
                'className' => 'class',
                'htmlFor' => 'for',
                'key', 'ref', 'style', 'dangerouslySetInnerHTML' => null,
                default => strtolower($jsxName),
            };
            if ($name === null) {
                continue;
            }
            if ($value === null) {
                $attrs[$name] = true;

                continue;
            }
            if ($name === 'class') {
                $attrs[$name] = $this->classValue($expr, $scope);

                continue;
            }
            $resolved = $value instanceof N\StringLiteral
                ? html_entity_decode((string) $value->getValue(), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : $this->attributeValue($expr, $scope);
            if ($resolved === null) {
                continue;
            }
            if ($name === 'required' && is_string($resolved) && str_contains($resolved, Text::OPEN)) {
                // required={isOpen}: required only when something holds.
                $attrs['data-mapin-dyn-required'] = true;

                continue;
            }
            $attrs[$name] = $resolved;
        }

        return $attrs;
    }

    /** A literal, a prop that was given one, a route() or a translation; otherwise a marked variable. null means the attribute is not there (`disabled={false}`). */
    private function attributeValue(mixed $expr, Scope $scope, int $hops = 0): string|true|null
    {
        $expr = ScriptMounts::unwrap($expr);
        if ($expr === null) {
            return null;
        }
        if ($expr instanceof N\StringLiteral) {
            return (string) $expr->getValue();
        }
        if ($expr instanceof N\TemplateLiteral) {
            return $this->template($expr, $scope);
        }
        if ($expr instanceof N\BooleanLiteral) {
            return $expr->getValue() ? true : null;
        }
        if ($expr instanceof N\NumericLiteral) {
            return (string) $expr->getRaw();
        }
        if ($expr instanceof N\NullLiteral) {
            return null;
        }
        if ($hops < 4 && ($expr instanceof N\Identifier || $expr instanceof N\MemberExpression)) {
            $prop = $expr instanceof N\Identifier ? ($scope->lookup($expr->getName(), $this->modules)['prop'] ?? null) : $this->memberProp($expr, $scope);
            if ($prop !== null && $prop->text !== null) {
                return $prop->text;
            }
            if ($prop !== null && $prop->expr !== null && $prop->scope !== null) {
                return $this->attributeValue($prop->expr, $prop->scope, $hops + 1);
            }
            if ($expr instanceof N\Identifier) {
                $found = $scope->lookup($expr->getName(), $this->modules);
                $literal = isset($found['node']) ? ScriptMounts::stringValue($found['node']) : null;
                if ($literal !== null) {
                    return $literal;
                }
            }
        }
        if ($expr instanceof N\CallExpression) {
            $callee = ScriptMounts::unwrap($expr->getCallee());
            $fn = $callee instanceof N\Identifier ? $callee->getName() : null;
            $arg = ScriptMounts::stringValue($expr->getArguments()[0] ?? null);
            if ($arg !== null && $fn === 'route') {
                return Text::route($arg);
            }
            if ($arg !== null && in_array($fn, ['__', 'trans'], true)) {
                return Text::translation($arg);
            }
        }

        return Text::variable($scope->module->text->text($expr, 40));
    }

    /** A template literal: its text, with each `${...}` a marked variable. */
    private function template(N\TemplateLiteral $node, Scope $scope): string
    {
        $out = '';
        $expressions = $node->getExpressions();
        foreach ($node->getQuasis() as $i => $quasi) {
            $out .= (string) $quasi->getValue();
            if (isset($expressions[$i])) {
                $value = $this->attributeValue($expressions[$i], $scope);
                $out .= is_string($value) ? $value : Text::variable($scope->module->text->text($expressions[$i], 40));
            }
        }

        return $out;
    }

    /** Every class a `className` may hold: the literal strings anywhere in its expression. */
    private function classValue(mixed $expr, Scope $scope): string
    {
        $expr = ScriptMounts::unwrap($expr);
        if ($expr instanceof N\StringLiteral) {
            return (string) $expr->getValue();
        }
        if (! $expr instanceof N\Node) {
            return '';
        }
        $parts = [];
        $expr->traverse(function (N\Node $n) use (&$parts, $scope) {
            if ($n instanceof N\Function_) {
                return Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($n instanceof N\StringLiteral) {
                $parts[] = (string) $n->getValue();
            } elseif ($n instanceof N\TemplateElement) {
                $parts[] = (string) $n->getValue();
            } elseif ($n instanceof N\Identifier) {
                $prop = $scope->lookup($n->getName(), $this->modules)['prop'] ?? null;
                if ($prop?->text !== null) {
                    $parts[] = $prop->text;
                }
            }

            return null;
        });

        return trim((string) preg_replace('/\s+/', ' ', implode(' ', $parts)));
    }

    /**
     * Whether a condition holds where it is drawn, when that can be known without running
     * anything: a prop this place gave (a function, children, a literal) holds; a destructured prop
     * it did not give is undefined and does not. Otherwise null, with the condition as written.
     *
     * @return array{0: ?bool, 1: string}
     */
    private function evaluate(mixed $test, Scope $scope, int $hops = 0): array
    {
        $test = ScriptMounts::unwrap($test);
        if ($test instanceof N\UnaryExpression && $test->getOperator() === '!') {
            [$known, $text] = $this->evaluate($test->getArgument(), $scope, $hops);

            return [$known === null ? null : ! $known, $known === null ? $this->condition($test, $scope) : ''];
        }
        if ($test instanceof N\LogicalExpression && in_array($test->getOperator(), ['&&', '||'], true)) {
            [$lk, $lt] = $this->evaluate($test->getLeft(), $scope, $hops);
            [$rk, $rt] = $this->evaluate($test->getRight(), $scope, $hops);
            $and = $test->getOperator() === '&&';
            if ($lk === ! $and || $rk === ! $and) {
                return [! $and, ''];
            }
            if ($lk === $and && $rk === $and) {
                return [$and, ''];
            }
            if ($lk === $and) {
                return [null, $rt];
            }
            if ($rk === $and) {
                return [null, $lt];
            }

            return [null, $this->condition($test, $scope)];
        }
        if ($test instanceof N\BooleanLiteral) {
            return [(bool) $test->getValue(), ''];
        }
        if ($test instanceof N\NullLiteral) {
            return [false, ''];
        }
        if ($test instanceof N\StringLiteral) {
            return [(string) $test->getValue() !== '', ''];
        }
        $prop = null;
        if ($test instanceof N\Identifier) {
            $found = $scope->lookup($test->getName(), $this->modules);
            if (isset($found['absent'])) {
                return [false, ''];
            }
            $prop = $found['prop'] ?? null;
        } elseif ($test instanceof N\MemberExpression) {
            $prop = $this->memberProp($test, $scope);
            $object = ScriptMounts::unwrap($test->getObject());
            if ($prop === null && $object instanceof N\Identifier && ! $test->getComputed() && $scope->holdsProps($object->getName())) {
                return [false, ''];
            }
        }
        if ($prop !== null) {
            if ($prop->isChildren) {
                return [true, ''];
            }
            if ($prop->text !== null) {
                // Text is a string in the browser: "false" and "0" are true, only "" is false.
                return [$prop->text !== '', ''];
            }
            if ($prop->expr !== null && $prop->scope !== null && $hops < 4) {
                if ($this->isFunction($prop->expr)) {
                    return [true, ''];
                }
                $expr = ScriptMounts::unwrap($prop->expr);
                if ($expr instanceof N\Identifier) {
                    $found = $prop->scope->lookup($expr->getName(), $this->modules);
                    if (isset($found['node']) && ($this->isFunction($found['node']) || Scope::isHook($found['node'], 'useCallback'))) {
                        return [true, ''];
                    }
                }

                return $this->evaluate($prop->expr, $prop->scope, $hops + 1);
            }
        }

        return [null, $this->condition($test, $scope)];
    }

    /** Only literal text in it: strings, templates, numbers, and ternaries of those (a name may hold JSX). */
    private static function isTexty(mixed $expr): bool
    {
        $expr = ScriptMounts::unwrap($expr);

        return match (true) {
            $expr instanceof N\StringLiteral, $expr instanceof N\TemplateLiteral, $expr instanceof N\NumericLiteral,
            $expr instanceof N\NullLiteral, $expr instanceof N\BooleanLiteral => true,
            $expr instanceof N\ConditionalExpression => self::isTexty($expr->getConsequent()) && self::isTexty($expr->getAlternate()),
            $expr instanceof N\LogicalExpression => $expr->getOperator() === '&&' && self::isTexty($expr->getRight()),
            default => false,
        };
    }

    /** The text an expression with no JSX in it shows: literals as they are, each branch of a ternary joined with " / ". */
    private function textOf(mixed $expr, Scope $scope): string
    {
        $expr = ScriptMounts::unwrap($expr);

        return match (true) {
            $expr instanceof N\StringLiteral => (string) $expr->getValue(),
            $expr instanceof N\TemplateLiteral => $this->template($expr, $scope),
            $expr instanceof N\NumericLiteral => (string) $expr->getRaw(),
            $expr instanceof N\ConditionalExpression => implode(' / ', array_filter([$this->textOf($expr->getConsequent(), $scope), $this->textOf($expr->getAlternate(), $scope)], static fn (string $t): bool => trim($t) !== '')),
            $expr instanceof N\NullLiteral, $expr instanceof N\BooleanLiteral => '',
            $expr instanceof N\LogicalExpression && $expr->getOperator() === '&&' => $this->textOf($expr->getRight(), $scope),
            $expr instanceof N\Identifier && ($prop = $scope->lookup($expr->getName(), $this->modules)['prop'] ?? null) !== null && $prop->text !== null => $prop->text,
            $expr instanceof N\Node => Text::variable($scope->module->text->text($expr, 40)),
            default => '',
        };
    }

    /**
     * A condition as it is written. A prop the condition reads is written as the caller's
     * expression (`open` inside a modal is `modal === 'edit'` where the screen uses it).
     */
    private function condition(mixed $test, Scope $scope): string
    {
        $test = ScriptMounts::unwrap($test);
        $negated = false;
        if ($test instanceof N\UnaryExpression && $test->getOperator() === '!') {
            $negated = true;
            $test = ScriptMounts::unwrap($test->getArgument());
        }
        $prop = null;
        if ($test instanceof N\Identifier) {
            $prop = $scope->lookup($test->getName(), $this->modules)['prop'] ?? null;
        } elseif ($test instanceof N\MemberExpression) {
            $prop = $this->memberProp($test, $scope);
        }
        if ($prop !== null && $prop->expr !== null && $prop->scope !== null && ! $prop->isChildren) {
            $text = $this->condition($prop->expr, $prop->scope);
        } else {
            $text = $test instanceof N\Node ? $scope->module->text->text($test, 120) : '';
        }

        return $negated ? '!('.$text.')' : $text;
    }

    /**
     * `parts.header` where `parts` is an object written in the component, or what a function
     * written there returns (`const parts = (() => { ...; return { header }; })()`): the value of
     * that property, in the scope it was written in. One property deep.
     *
     * @return array<int, array{0: N\Node, 1: Scope}>
     */
    private function memberValues(N\MemberExpression $member, Scope $scope): array
    {
        $object = ScriptMounts::unwrap($member->getObject());
        $name = $member->getComputed() ? null : ScriptMounts::propertyName($member->getProperty());
        if (! $object instanceof N\Identifier || $name === null) {
            return [];
        }
        $found = $scope->lookup($object->getName(), $this->modules);
        if (! isset($found['node'], $found['scope'])) {
            return [];
        }
        $value = ScriptMounts::unwrap($found['node']);
        $objects = [];
        if ($value instanceof N\ObjectExpression) {
            $objects[] = [$value, $found['scope']];
        } elseif ($value instanceof N\CallExpression) {
            $callee = ScriptMounts::unwrap($value->getCallee());
            $fnScope = $found['scope'];
            if ($callee instanceof N\Identifier) {
                $target = $found['scope']->lookup($callee->getName(), $this->modules);
                [$callee, $fnScope] = isset($target['node'], $target['scope']) ? [ScriptMounts::unwrap($target['node']), $target['scope']] : [null, $fnScope];
            }
            if ($this->isFunction($callee)) {
                $inner = $fnScope->inner($callee, $fnScope->loops);
                foreach ($this->returnsOf($callee, $inner) as [$returned]) {
                    if ($returned instanceof N\ObjectExpression) {
                        $objects[] = [$returned, $inner];
                    }
                }
            }
        }
        $out = [];
        foreach ($objects as [$literal, $where]) {
            foreach ($literal->getProperties() as $property) {
                if ($property instanceof N\Property && ! $property->getComputed() && ScriptMounts::propertyName($property->getKey()) === $name) {
                    $v = ScriptMounts::unwrap($property->getValue());
                    if ($v instanceof N\Node && ! $v instanceof N\NullLiteral) {
                        $out[] = [$v, $where];
                    }
                }
            }
        }

        return $out;
    }

    /** `props.label`, `this.props.label`: the prop it names, when the scope has the props object. */
    private function memberProp(N\MemberExpression $member, Scope $scope): ?Prop
    {
        if ($member->getComputed()) {
            return null;
        }
        $name = ScriptMounts::propertyName($member->getProperty());
        $object = ScriptMounts::unwrap($member->getObject());
        $holder = match (true) {
            $object instanceof N\Identifier => $object->getName(),
            $object instanceof N\MemberExpression && ScriptMounts::unwrap($object->getObject()) instanceof N\ThisExpression && ScriptMounts::propertyName($object->getProperty()) === 'props' => 'this.props',
            default => null,
        };

        return $name !== null && $holder !== null ? $scope->propOf($holder, $name) : null;
    }

    private function handler(N\Node $expr, Scope $scope, string $event): int
    {
        $this->handlers[] = ['expr' => $expr, 'scope' => $scope, 'event' => $event];

        return count($this->handlers) - 1;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param  array<string, string|true>  $attrs
     * @param  string[]  $conds
     */
    private function node(HtmlNode $parent, string $tag, array $attrs, int $line, Scope $scope, array $conds): HtmlNode
    {
        if ($conds !== []) {
            $attrs[self::IF_ATTR] = implode(self::CONDITION_SEPARATOR, array_values(array_unique($conds)));
        }
        $node = new HtmlNode($tag, $attrs, '', $line, $scope->module->path, $scope->loops);
        $node->parent = $parent;
        $parent->children[] = $node;
        $this->nodes++;
        $this->drawn[$scope->module->path] = true;

        return $node;
    }

    private function text(HtmlNode $parent, string $text): void
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        if (trim($text) === '') {
            return;
        }
        $node = new HtmlNode(HtmlNode::TEXT, [], $text);
        $node->parent = $parent;
        $parent->children[] = $node;
    }

    private function isFunction(mixed $node): bool
    {
        $node = ScriptMounts::unwrap($node);
        if ($node instanceof N\CallExpression && Scope::isHook($node, 'useCallback', 'useMemo')) {
            return false;
        }

        return $node instanceof N\Function_;
    }

    /** Whether there is JSX in a node (not counting functions nested in it, when it is not one). */
    private function hasJsx(N\Node $node): bool
    {
        if (isset($this->jsxCache[$node])) {
            return $this->jsxCache[$node];
        }
        $found = false;
        $node->traverse(function (N\Node $n) use (&$found) {
            if ($n instanceof N\JSX\JSXElement || $n instanceof N\JSX\JSXFragment) {
                $found = true;

                return Traverser::STOP_TRAVERSING;
            }

            return null;
        });

        return $this->jsxCache[$node] = $found;
    }

    private function limit(string $key, string $detail): void
    {
        $this->limits[$key] ??= ['kind' => 'script', 'detail' => $detail];
    }

    private static function attributeName(N\JSX\JSXAttribute $attribute): string
    {
        $name = $attribute->getName();

        if ($name instanceof N\JSX\JSXNamespacedName) {
            return $name->getNamespace()->getName().':'.$name->getName()->getName();
        }

        return $name instanceof N\JSX\JSXIdentifier ? $name->getName() : '';
    }

    /** Whether a handler, as written, closes something: what a modal's backdrop does when clicked. */
    private static function closes(string $handler): bool
    {
        return preg_match('/currentTarget|\b(?:on)?(?:close|hide|dismiss)\w*|\bset\w*\(\s*(?:false|null)\s*\)/i', $handler) === 1;
    }

    /**
     * `e => e.stopPropagation()`, `(e) => e.preventDefault()`: a handler that only keeps the event
     * from going further does nothing of its own (a modal's box, a button that keeps the focus).
     */
    private static function onlyStopsTheEvent(mixed $expr): bool
    {
        $expr = ScriptMounts::unwrap($expr);
        if (! $expr instanceof N\Function_) {
            return false;
        }
        $body = $expr->getBody();
        // An arrow with an expression body is one statement of its own.
        $statements = $expr instanceof N\ArrowFunctionExpression && $expr->getExpression() ? [$body] : $body->getBody();
        if ($statements === []) {
            return false;
        }
        foreach ($statements as $statement) {
            $call = ScriptMounts::unwrap($statement instanceof N\ExpressionStatement ? $statement->getExpression() : $statement);
            $callee = $call instanceof N\CallExpression ? ScriptMounts::unwrap($call->getCallee()) : null;
            if (! $callee instanceof N\MemberExpression || ! in_array(ScriptMounts::propertyName($callee->getProperty()), ['stopPropagation', 'preventDefault', 'stopImmediatePropagation'], true)) {
                return false;
            }
        }

        return true;
    }

    /** `style={{ position: 'fixed', inset: 0 }}` (or top/left/right/bottom 0): it covers the screen. */
    private function coversScreen(mixed $value): bool
    {
        $value = $value instanceof N\JSX\JSXExpressionContainer ? ScriptMounts::unwrap($value->getExpression()) : null;
        if (! $value instanceof N\ObjectExpression) {
            return false;
        }
        $style = [];
        foreach ($value->getProperties() as $property) {
            if ($property instanceof N\Property && ! $property->getComputed()) {
                $v = ScriptMounts::unwrap($property->getValue());
                $style[(string) ScriptMounts::propertyName($property->getKey())] = $v instanceof N\NumericLiteral ? (string) $v->getValue() : ScriptMounts::stringValue($v);
            }
        }
        $zero = static fn (?string $v): bool => $v !== null && preg_match('/^0(px|%)?$/', trim($v)) === 1;

        return ($style['position'] ?? null) === 'fixed'
            && ($zero($style['inset'] ?? null) || $zero($style['top'] ?? null) && $zero($style['left'] ?? null) && ($zero($style['right'] ?? null) || ($style['width'] ?? null) === '100%'));
    }

    public static function kebab(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])|(?<=[A-Z])([A-Z][a-z])/', '-$1$2', $name));
    }
}
