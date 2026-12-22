<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Syntax\Node as N;
use Peast\Traverser;

/**
 * Where a name in a component is looked up: the props it was given at this place of the screen,
 * the names its function declares, the function it sits in, and its module's top level and
 * imports. A prop holds the caller's expression and the caller's scope, so a handler or a child
 * passed down three components still resolves where it was written.
 *
 * Nothing is evaluated: a prop is a literal, the caller's expression, or the caller's children.
 */
final class Scope
{
    /**
     * What each function's body declares, kept while the function is: a module the memory budget
     * drops takes its entries with it, and a node parsed later never reads another one's.
     *
     * @var ?\WeakMap<N\Node, array{names: array<string, N\Node>, setters: array<string, string>}>
     */
    private static ?\WeakMap $declared = null;

    /**
     * @param  array<string, Prop>  $props  local name => what the caller gave for it (the destructured props)
     * @param  ?string  $propsName  the parameter that holds all the props (`function C(props)`; `this.props` in a class)
     * @param  array<string, Prop>  $all  every prop the caller gave, by its name, for `props.x`
     */
    public function __construct(
        public readonly ScriptModule $module,
        public readonly ?N\Node $function = null,
        public array $props = [],
        public readonly ?string $propsName = null,
        public readonly ?Scope $outer = null,
        public readonly int $loops = 0,
        public readonly array $all = [],
    ) {}

    /** @var string[] destructured props this place did not give and that have no default: they are undefined */
    public array $absent = [];

    /** Whether `$holder` is the props object of a component around this scope. */
    public function holdsProps(string $holder): bool
    {
        for ($s = $this; $s !== null; $s = $s->outer) {
            if ($s->propsName !== null && $s->propsName === $holder) {
                return true;
            }
        }

        return false;
    }

    /** The prop `props.x` (or `this.props.x`) names, from this scope out. */
    public function propOf(string $holder, string $name): ?Prop
    {
        for ($s = $this; $s !== null; $s = $s->outer) {
            if ($s->propsName !== null && $s->propsName === $holder) {
                return $s->all[$name] ?? null;
            }
        }

        return null;
    }

    public static function reset(): void
    {
        self::$declared = null;
    }

    public function inner(N\Node $function, int $loops): self
    {
        return new self($this->module, $function, [], null, $this, $loops);
    }

    /**
     * What a name stands for here.
     *
     * @return ?array{prop?: Prop, node?: N\Node, scope?: Scope, import?: array{module: string, name: string}, unknown?: true, absent?: true}
     */
    public function lookup(string $name, ScriptModules $modules): ?array
    {
        for ($s = $this; $s !== null; $s = $s->outer) {
            if (isset($s->props[$name])) {
                return ['prop' => $s->props[$name]];
            }
            if (in_array($name, $s->absent, true)) {
                return ['absent' => true];
            }
            if ($s->function !== null) {
                $declared = $s->declared();
                if (isset($declared[$name])) {
                    return ['node' => $declared[$name], 'scope' => $s];
                }
                if (in_array($name, $s->params(), true)) {
                    return ['unknown' => true];
                }
            }
        }
        $module = $this->module;
        if (isset($module->top[$name])) {
            return ['node' => $module->top[$name], 'scope' => new self($module)];
        }
        if (isset($module->imports[$name])) {
            $import = $module->imports[$name];
            $path = $modules->resolve($module->path, $import['spec']);
            if ($path === null) {
                return ['import' => ['module' => $import['spec'], 'name' => $import['imported']], 'unknown' => true];
            }
            if ($import['imported'] === '*') {
                return ['import' => ['module' => $path, 'name' => '*']];
            }
            $found = $modules->export($path, $import['imported']);
            if ($found !== null) {
                return ['node' => $found['node'], 'scope' => new self($found['module'])];
            }

            return ['import' => ['module' => $path, 'name' => $import['imported']], 'unknown' => true];
        }

        return null;
    }

    /** The setter of a state variable declared in this component, and the reverse. */
    public function stateOfSetter(string $setter): ?string
    {
        for ($s = $this; $s !== null; $s = $s->outer) {
            if ($s->function !== null) {
                $state = array_search($setter, $s->body()['setters'], true);
                if ($state !== false) {
                    return (string) $state;
                }
            }
        }

        return null;
    }

    /** The component scope this one sits in (itself, or the nearest outer one with a function). */
    public function component(): self
    {
        $last = $this;
        for ($s = $this; $s !== null; $s = $s->outer) {
            if ($s->function !== null) {
                $last = $s;
            }
        }

        return $last;
    }

    /** @return string[] the names the function's own parameters bind (other than destructured props) */
    private function params(): array
    {
        $names = [];
        $fn = $this->function;
        if ($fn instanceof N\Function_) {
            foreach ($fn->getParams() as $param) {
                foreach (self::patternNames($param) as $n) {
                    $names[] = $n;
                }
            }
        }

        return $names;
    }

    /** @return array<string, N\Node> */
    private function declared(): array
    {
        return $this->body()['names'];
    }

    /** @return array{names: array<string, N\Node>, setters: array<string, string>} */
    private function body(): array
    {
        $fn = $this->function;
        if ($fn === null) {
            return ['names' => [], 'setters' => []];
        }
        self::$declared ??= new \WeakMap;
        if (isset(self::$declared[$fn])) {
            return self::$declared[$fn];
        }
        $names = [];
        $setters = [];
        $body = $fn instanceof N\Function_ ? $fn->getBody() : null;
        if ($body instanceof N\BlockStatement) {
            $body->traverse(function (N\Node $node) use ($body, &$names, &$setters) {
                if ($node !== $body && ($node instanceof N\Function_ || $node instanceof N\Class_)) {
                    if ($node instanceof N\FunctionDeclaration && $node->getId() !== null) {
                        $names[$node->getId()->getName()] ??= $node;
                    }

                    return Traverser::DONT_TRAVERSE_CHILD_NODES;
                }
                if ($node instanceof N\VariableDeclarator) {
                    $target = $node->getId();
                    $init = $node->getInit();
                    if ($target instanceof N\Identifier && $init !== null) {
                        $names[$target->getName()] ??= $init;
                    } elseif ($target instanceof N\ArrayPattern && $init !== null && self::isHook($init, 'useState', 'useReducer')) {
                        $elements = $target->getElements();
                        $state = isset($elements[0]) && $elements[0] instanceof N\Identifier ? $elements[0]->getName() : null;
                        $setter = isset($elements[1]) && $elements[1] instanceof N\Identifier ? $elements[1]->getName() : null;
                        if ($state !== null && $setter !== null) {
                            $setters[$state] = $setter;
                        }
                    } elseif ($target instanceof N\ObjectPattern && $init !== null) {
                        // const { a, b } = useSomething() / = props: each name stands for the whole
                        // value it was taken from; what it is inside that value is not followed.
                        foreach (self::patternNames($target) as $n) {
                            $names[$n] ??= $init;
                        }
                    }
                }

                return null;
            });
        }

        return self::$declared[$fn] = ['names' => $names, 'setters' => $setters];
    }

    /** `useState(...)`, `React.useState(...)`. */
    public static function isHook(mixed $call, string ...$hooks): bool
    {
        $call = ScriptMounts::unwrap($call);
        if (! $call instanceof N\CallExpression) {
            return false;
        }
        $callee = ScriptMounts::unwrap($call->getCallee());
        $name = match (true) {
            $callee instanceof N\Identifier => $callee->getName(),
            $callee instanceof N\MemberExpression && ! $callee->getComputed() => ScriptMounts::propertyName($callee->getProperty()),
            default => null,
        };

        return $name !== null && in_array($name, $hooks, true);
    }

    /** @return string[] */
    public static function patternNames(mixed $pattern): array
    {
        return match (true) {
            $pattern instanceof N\Identifier => [$pattern->getName()],
            $pattern instanceof N\AssignmentPattern => self::patternNames($pattern->getLeft()),
            $pattern instanceof N\RestElement => self::patternNames($pattern->getArgument()),
            $pattern instanceof N\ArrayPattern => array_merge([], ...array_map(self::patternNames(...), array_values(array_filter($pattern->getElements())))),
            $pattern instanceof N\ObjectPattern => array_merge([], ...array_map(self::propertyNames(...), $pattern->getProperties())),
            default => [],
        };
    }

    /**
     * The names one entry of an object pattern binds: `{ a }`, `{ a: b }`, and `{ ...rest }`,
     * which the parser's types leave out.
     *
     * @return string[]
     */
    private static function propertyNames(mixed $entry): array
    {
        return self::patternNames($entry instanceof N\Property ? $entry->getValue() : $entry);
    }
}
