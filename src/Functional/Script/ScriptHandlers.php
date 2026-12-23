<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Syntax\Node as N;
use Peast\Traverser;

/**
 * Follows an event handler of a script screen to the requests it makes.
 *
 * The requests themselves are the ones the JavaScript extractor already found, with their routes
 * (`requests` edges, by file and line): this class only answers which of them run when the
 * button is used. It takes the handler's function (inline, a function of the component, a prop
 * the caller gave, `useCallback()`), every request written inside it, and follows the calls it
 * makes, a few levels deep: functions of the same component or module, imported functions, a
 * namespace import's functions, an object of functions.
 *
 * What is not certain is marked `possible`, never left out and never presented as certain:
 * - a state setter (`setPage(2)`) reaches the effects that watch that state (`useEffect(..., [page])`);
 * - a name taken from a custom hook (`const { save } = useSales()`) reaches everything the hook does.
 *
 * React itself is not run: which branch of the handler runs is not known, so every request in it
 * is listed.
 */
final class ScriptHandlers
{
    /** How many steps (a name to its value, a property, a branch) a URL's value may take. */
    private const MAX_VALUE_STEPS = 16;

    /** Calls that run a function they are given, now or once something they wait for is done. */
    private const RUNS_WHAT_IT_IS_GIVEN = ['then', 'catch', 'finally', 'setTimeout', 'requestAnimationFrame', 'queueMicrotask', 'requestIdleCallback', 'forEach', 'map', 'flatMap', 'filter', 'find', 'some', 'every', 'reduce'];

    /** Calls that keep a function for later: a listener, a subscription, a timer that repeats. */
    private const LATER = '/^(?:addEventListener|removeEventListener|setInterval|subscribe|listen|watch|on|once|on[A-Z]\w*)$/';

    /*
     * What is remembered of a node is kept with the node: a module the memory budget drops takes
     * its entries with it, so a node parsed later never reads what another one held.
     */

    /** @var \WeakMap<Scope, array<int, array{0: string[], 1: bool}|null>> scope => argument node id => the strings it holds (the scope keeps its module, and so the node, alive) */
    private \WeakMap $namedValues;

    /** @var \WeakMap<N\Node, array<string, true>> function node => the names in front of its requests' URLs */
    private \WeakMap $leadParams;

    /** @var \WeakMap<N\Node, array<int, array{0: N\Node, 1: string[]}>> component function => its effects and what they watch */
    private \WeakMap $effects;

    public function __construct(
        private readonly ScriptModules $modules,
        private readonly ScriptRequests $requests,
        private readonly int $maxDepth = 4,
    ) {
        $this->namedValues = new \WeakMap;
        $this->leadParams = new \WeakMap;
        $this->effects = new \WeakMap;
    }

    /**
     * Every handler of one element (`onMouseDown` and `onClick`), merged: what any of them reaches.
     *
     * @param  array<int, array{expr: N\Node, scope: Scope, event: string}>  $handlers
     * @return array{handler: string, file: string, line: int, requests: array<int, array<string,mixed>>, navigates: array<int, array<string,mixed>>, unbound: array<int, array<string,mixed>>, unresolved: ?string, limits: string[]}
     */
    public function resolveAll(array $handlers): array
    {
        $merged = null;
        foreach ($handlers as $handler) {
            $one = $this->resolve($handler);
            if ($merged === null) {
                $merged = $one;

                continue;
            }
            $merged['handler'] .= ' + '.$one['handler'];
            foreach (['requests', 'navigates', 'unbound'] as $list) {
                $merged[$list] = [...$merged[$list], ...$one[$list]];
            }
            $merged['limits'] = array_values(array_unique([...$merged['limits'], ...$one['limits']]));
            $merged['unresolved'] = $merged['unresolved'] !== null && $one['unresolved'] !== null ? $merged['unresolved'] : null;
        }
        if ($merged === null) {
            return ['handler' => '', 'file' => '', 'line' => 0, 'requests' => [], 'navigates' => [], 'unbound' => [], 'unresolved' => 'no handler', 'limits' => []];
        }
        $requests = [];
        foreach ($merged['requests'] as $request) {
            $key = $request['route'].'|'.$request['file'].':'.$request['line'];
            if (! isset($requests[$key]) || $requests[$key]['possible'] && ! $request['possible']) {
                $requests[$key] = $request;
            }
        }
        $merged['requests'] = array_values($requests);
        usort($merged['requests'], static fn (array $a, array $b): int => [$a['possible'], self::reads($a['route'])] <=> [$b['possible'], self::reads($b['route'])]);

        return $merged;
    }

    /**
     * @param  array{expr: N\Node, scope: Scope, event: string}  $handler
     * @return array{handler: string, file: string, line: int, requests: array<int, array{route: string, verb: ?string, url: ?string, file: string, line: int, via: string[], possible: bool, how: string}>, navigates: array<int, array{url: string, file: string, line: int}>, unbound: array<int, array{lead: string, url: string, file: string, line: int}>, unresolved: ?string, limits: string[]}
     */
    public function resolve(array $handler): array
    {
        $scope = $handler['scope'];
        $out = [
            'handler' => $scope->module->text->text($handler['expr'], 80),
            'file' => $scope->module->path,
            'line' => ScriptSource::line($handler['expr']),
            'requests' => [],
            'navigates' => [],
            'unbound' => [],
            'unresolved' => null,
            'limits' => [],
            'capped' => [],
        ];
        $callable = $this->callableOf($handler['expr'], $scope);
        if ($callable === null) {
            $out['unresolved'] = 'the handler is not a function this reader can find';
            unset($out['capped']);

            return $out;
        }
        [$fn, $fnScope, $name, $possible, $how] = $callable;
        /** @var \WeakMap<N\Node, array<string, array<int, array{0: bool, 1: int}>>> $visited */
        $visited = new \WeakMap;
        $this->walk($fn, $fnScope, $name !== null ? [$name] : [], $possible, $how, 0, $visited, $out);
        // A function met at the depth cap whose calls no shallower way reached: what it calls is not
        // known. One limit for the handler, naming the first few in the order they were met.
        $left = [];
        foreach ($out['capped'] as [$cappedFn, $fnName, $at]) {
            $reached = false;
            foreach ($visited[$cappedFn] ?? [] as $states) {
                foreach ($states as [, $depth]) {
                    $reached = $reached || $depth < $this->maxDepth;
                }
            }
            if (! $reached) {
                $left[] = "{$fnName} at {$at}";
            }
        }
        if ($left !== []) {
            $named = array_slice($left, 0, 3);
            $more = count($left) - count($named);
            $list = $more > 0 ? implode(', ', $named).' and '.$more.' more' : self::andList($named);
            $out['limits'][] = "the handler is followed {$this->maxDepth} calls deep (handler_depth): what {$list} ".(count($left) === 1 ? 'calls is' : 'call is').' not followed';
        }
        unset($out['capped']);
        $out['limits'] = array_values(array_unique($out['limits']));
        $out['requests'] = array_values($out['requests']);
        $out['navigates'] = array_values($out['navigates']);
        $out['unbound'] = array_values($out['unbound']);
        // Certain before possible, and a request that changes data before the reads the handler
        // makes on the way; otherwise in the order the handler sends them (the sort is stable).
        usort($out['requests'], static fn (array $a, array $b): int => [$a['possible'], self::reads($a['route'])] <=> [$b['possible'], self::reads($b['route'])]);

        return $out;
    }

    /**
     * How a limit names the function last reached: `save()`, or the effect a state change runs.
     *
     * @param  string[]  $via
     */
    private static function calledAs(array $via): string
    {
        $last = $via !== [] ? (string) end($via) : 'the handler';
        if (str_ends_with($last, ' > useEffect')) {
            return 'the effect that '.substr($last, 0, -strlen(' > useEffect')).'() runs';
        }

        return $last.'()';
    }

    /**
     * @param  string[]  $items
     */
    private static function andList(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }

    /** Whether a route key is only read: `route:GET /x`, `route:GET|HEAD /x`. */
    private static function reads(string $route): bool
    {
        return preg_match('/^route:([A-Z|]+) /', $route, $m) === 1 && array_diff(explode('|', $m[1]), ['GET', 'HEAD', 'OPTIONS']) === [];
    }

    /**
     * The function an expression stands for, with the scope it was written in.
     *
     * @return ?array{0: N\Node, 1: Scope, 2: ?string, 3: bool, 4: string}
     */
    private function callableOf(mixed $expr, Scope $scope, int $hops = 0): ?array
    {
        $expr = ScriptMounts::unwrap($expr);
        if ($hops > 5 || ! $expr instanceof N\Node) {
            return null;
        }
        if ($expr instanceof N\Function_) {
            return [$expr, $scope, null, false, 'call'];
        }
        if ($expr instanceof N\CallExpression && Scope::isHook($expr, 'useCallback', 'useMemo')) {
            $arg = $expr->getArguments()[0] ?? null;

            return $arg !== null ? $this->callableOf($arg, $scope, $hops + 1) : null;
        }
        if ($expr instanceof N\Identifier) {
            $found = $scope->lookup($expr->getName(), $this->modules);
            if (isset($found['prop'])) {
                $prop = $found['prop'];

                return $prop->expr !== null && $prop->scope !== null ? $this->named($this->callableOf($prop->expr, $prop->scope, $hops + 1), $expr->getName()) : null;
            }
            if (isset($found['node'], $found['scope'])) {
                $node = ScriptMounts::unwrap($found['node']);
                if ($this->isHookResult($node, $found['scope'])) {
                    $hook = $this->callableOf(ScriptMounts::unwrap($node)->getCallee(), $found['scope'], $hops + 1);

                    return $hook !== null ? [$hook[0], $hook[1], $expr->getName(), true, 'hook'] : null;
                }

                return $this->named($this->callableOf($node, $found['scope'], $hops + 1), $expr->getName());
            }

            return null;
        }
        if ($expr instanceof N\MemberExpression && ! $expr->getComputed()) {
            $method = ScriptMounts::propertyName($expr->getProperty());
            $object = ScriptMounts::unwrap($expr->getObject());
            if ($method === null || ! $object instanceof N\Identifier) {
                return null;
            }
            $prop = $scope->propOf($object->getName(), $method);
            if ($prop !== null) {
                return $prop->expr !== null && $prop->scope !== null ? $this->named($this->callableOf($prop->expr, $prop->scope, $hops + 1), $method) : null;
            }
            $found = $scope->lookup($object->getName(), $this->modules);
            if (isset($found['import']) && $found['import']['name'] === '*') {
                $export = $this->modules->export($found['import']['module'], $method);

                return $export !== null ? $this->named($this->callableOf($export['node'], new Scope($export['module']), $hops + 1), $object->getName().'.'.$method) : null;
            }
            $node = isset($found['node']) ? ScriptMounts::unwrap($found['node']) : null;
            if ($node instanceof N\ObjectExpression) {
                foreach ($node->getProperties() as $property) {
                    if ($property instanceof N\Property && ! $property->getComputed() && ScriptMounts::propertyName($property->getKey()) === $method) {
                        return $this->named($this->callableOf($property->getValue(), $found['scope'], $hops + 1), $object->getName().'.'.$method);
                    }
                }
            }

            return null;
        }
        // onChange={set('name')}: the function a call returns; what it does is in the called function.
        if ($expr instanceof N\CallExpression) {
            $called = $this->callableOf($expr->getCallee(), $scope, $hops + 1);

            return $called !== null ? [$called[0], $called[1], $called[2], true, $called[4]] : null;
        }

        return null;
    }

    /**
     * @param  ?array{0: N\Node, 1: Scope, 2: ?string, 3: bool, 4: string}  $callable
     * @return ?array{0: N\Node, 1: Scope, 2: ?string, 3: bool, 4: string}
     */
    private function named(?array $callable, string $name): ?array
    {
        if ($callable !== null && $callable[2] === null) {
            $callable[2] = $name;
        }

        return $callable;
    }

    /**
     * The state a call sets, when the callee is a `useState` setter: by its own name, or through
     * the props it was passed down as (`onChange={setPage}` then `onChange(2)`).
     *
     * @return ?array{0: string, 1: Scope, 2: string} the state, the scope that declares it, the setter's name
     */
    private function setterOf(mixed $callee, Scope $scope, int $hops = 0): ?array
    {
        $callee = ScriptMounts::unwrap($callee);
        if ($hops > 5) {
            return null;
        }
        $prop = null;
        if ($callee instanceof N\Identifier) {
            $state = $scope->stateOfSetter($callee->getName());
            if ($state !== null) {
                return [$state, $scope, $callee->getName()];
            }
            $prop = $scope->lookup($callee->getName(), $this->modules)['prop'] ?? null;
        } elseif ($callee instanceof N\MemberExpression && ! $callee->getComputed() && ScriptMounts::unwrap($callee->getObject()) instanceof N\Identifier) {
            $prop = $scope->propOf(ScriptMounts::unwrap($callee->getObject())->getName(), (string) ScriptMounts::propertyName($callee->getProperty()));
        }
        if ($prop !== null && $prop->expr !== null && $prop->scope !== null) {
            return $this->setterOf($prop->expr, $prop->scope, $hops + 1);
        }

        return null;
    }

    /** `const { save } = useSales()`: the name stands for something a custom hook of the project returns. */
    private function isHookResult(mixed $node, Scope $scope): bool
    {
        if (! $node instanceof N\CallExpression) {
            return false;
        }
        $callee = ScriptMounts::unwrap($node->getCallee());

        return $callee instanceof N\Identifier && preg_match('/^use[A-Z]/', $callee->getName()) === 1
            && ! in_array($callee->getName(), ['useState', 'useReducer', 'useRef', 'useMemo', 'useCallback', 'useContext', 'useEffect', 'useLayoutEffect', 'useId', 'useTransition', 'useDeferredValue'], true);
    }

    /**
     * A function is walked again when a later way to it is surer or shallower than every earlier
     * one: met first after a state change (possible) and then called by the handler itself, it is
     * certain; met first at the depth cap and then one call away, what it calls is followed.
     *
     * @param  string[]  $via
     * @param  \WeakMap<N\Node, array<string, array<int, array{0: bool, 1: int}>>>  $visited  function => bindings => how it was walked (possible, depth)
     * @param  array<string,mixed>  $out
     * @param  array<string, array{0: string[], 1: bool}>  $bindings  the parameters of `$fn` the call gave one or more strings, and whether those are all it can be
     */
    private function walk(N\Node $fn, Scope $scope, array $via, bool $possible, string $how, int $depth, \WeakMap $visited, array &$out, array $bindings = []): void
    {
        ksort($bindings);
        $id = spl_object_id($fn);
        $bound = (string) json_encode($bindings);
        $walked = $visited[$fn] ?? [];
        foreach ($walked[$bound] ?? [] as [$wasPossible, $wasDepth]) {
            if ((! $wasPossible || $possible) && $wasDepth <= $depth) {
                return;
            }
        }
        $walked[$bound][] = [$possible, $depth];
        $visited[$fn] = $walked;
        $path = $scope->module->path;
        $from = ScriptSource::line($fn);
        $to = ScriptSource::endLine($fn);
        $later = $this->deferred($fn);
        foreach ($this->requests->in($path) as $request) {
            if ($request['line'] < $from || $request['line'] > $to || $this->inside($request['line'], $later)) {
                continue;
            }
            $key = $request['route'].'|'.$path.':'.$request['line'];
            $entry = $request + ['file' => $path, 'via' => $via, 'possible' => $possible, 'how' => $how];
            if (! isset($out['requests'][$key]) || $out['requests'][$key]['possible'] && ! $possible) {
                $out['requests'][$key] = $entry;
            }
        }
        $inner = $scope->inner($fn, $scope->loops);
        foreach ($this->requests->prefixedIn($path) as $request) {
            if ($request['line'] < $from || $request['line'] > $to || $this->inside($request['line'], $later)) {
                continue;
            }
            [$values, $whole] = $this->leadValues($request['lead'], $inner, $bindings);
            $resolved = 0;
            foreach ($values as $value) {
                $url = rtrim($value, '/').$request['url'];
                $route = $this->requests->route($url, $request['verb'] ?? null, ($request['runtime'] ?? 0) + substr_count($value, '{}'));
                if ($route === null) {
                    continue;
                }
                $resolved++;
                // One value the code always uses is certain; one of several, or of a name that may
                // hold something else, is only possible.
                $maybe = $possible || count($values) > 1 || ! $whole;
                $key = $route.'|'.$path.':'.$request['line'];
                $entry = ['line' => $request['line'], 'route' => $route, 'verb' => $request['verb'] ?? null, 'url' => $url, 'file' => $path, 'via' => $via, 'possible' => $maybe, 'how' => $maybe && ! $possible ? 'value' : $how];
                if (! isset($out['requests'][$key]) || $out['requests'][$key]['possible'] && ! $maybe) {
                    $out['requests'][$key] = $entry;
                }
            }
            if ($resolved === 0) {
                $out['unbound'][$request['lead'].'|'.$path.':'.$request['line']] = ['lead' => $request['lead'], 'url' => $request['url'], 'file' => $path, 'line' => $request['line']];
            }
        }
        $skip = array_flip(array_column($later, 2));
        if ($depth >= $this->maxDepth) {
            if ($this->callsOn($fn, $inner, $skip)) {
                $out['capped'][$id] ??= [$fn, self::calledAs($via), $path.':'.$from];
            }

            return;
        }

        $fn->traverse(function (N\Node $node) use ($inner, $via, $possible, $how, $depth, $visited, &$out, $path, $skip, $bindings) {
            if (isset($skip[spl_object_id($node)])) {
                return Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($node instanceof N\CallExpression) {
                $callee = ScriptMounts::unwrap($node->getCallee());
                $setter = $this->setterOf($callee, $inner);
                if ($setter !== null && $how === 'effect') {
                    // One step from a state to the effects that watch it: an effect that sets
                    // more state is not followed into further effects.
                    return null;
                }
                $this->passedOn($node, $inner, $via, $possible, $how, $depth, $visited, $out);
                if ($setter !== null) {
                    $this->toEffects($setter, $via, $depth, $visited, $out);

                    return null;
                }
                if ($callee instanceof N\Identifier || $callee instanceof N\MemberExpression) {
                    $next = $this->callableOf($callee, $inner);
                    if ($next !== null) {
                        [$f, $s, $name, $p, $h] = $next;
                        $this->walk($f, $s, [...$via, $name ?? '(function)'], $possible || $p, $p ? $h : $how, $depth + 1, $visited, $out, $this->bind($f, $node->getArguments(), $inner, $bindings, $s->module->path));
                    }
                }
                $this->navigation($node, $inner, $path, $out);
            } elseif ($node instanceof N\AssignmentExpression) {
                $this->navigation($node, $inner, $path, $out);
            }

            return null;
        });
    }

    /**
     * A state set reaches the effects of its component that watch it, as possible.
     *
     * @param  array{0: string, 1: Scope, 2: string}  $setter
     * @param  string[]  $via
     * @param  \WeakMap<N\Node, array<string, array<int, array{0: bool, 1: int}>>>  $visited
     * @param  array<string,mixed>  $out
     */
    private function toEffects(array $setter, array $via, int $depth, \WeakMap $visited, array &$out): void
    {
        [$state, $owner, $setterName] = $setter;
        $component = $owner->component();
        if ($component->function === null) {
            return;
        }
        foreach ($this->effectsOf($component->function) as [$effect, $deps]) {
            if (in_array($state, $deps, true)) {
                $this->walk($effect, $component, [...$via, $setterName.' > useEffect'], true, 'effect', $depth + 1, $visited, $out);
            }
        }
    }

    /**
     * A function the handler gives by name to a call (`x().then(load)`, `setTimeout(load, 300)`):
     * it runs when one of the calls that run what they are given runs it, so it is followed like
     * a call; given to anything else, it may run or not, so what it reaches is possible. A
     * listener it registers (`addEventListener('x', load)`) does not run with the handler, as an
     * inline one does not.
     *
     * @param  string[]  $via
     * @param  \WeakMap<N\Node, array<string, array<int, array{0: bool, 1: int}>>>  $visited
     * @param  array<string,mixed>  $out
     */
    private function passedOn(N\CallExpression $call, Scope $inner, array $via, bool $possible, string $how, int $depth, \WeakMap $visited, array &$out): void
    {
        $callee = ScriptMounts::unwrap($call->getCallee());
        $runner = match (true) {
            $callee instanceof N\Identifier => $callee->getName(),
            $callee instanceof N\MemberExpression && ! $callee->getComputed() => ScriptMounts::propertyName($callee->getProperty()),
            default => null,
        };
        if ($runner !== null && preg_match(self::LATER, $runner) === 1) {
            return;
        }
        $runs = $runner !== null && in_array($runner, self::RUNS_WHAT_IT_IS_GIVEN, true);
        foreach ($call->getArguments() as $arg) {
            $arg = ScriptMounts::unwrap($arg);
            if (! $arg instanceof N\Identifier && ! ($arg instanceof N\MemberExpression && ! $arg->getComputed())) {
                continue;
            }
            $setter = $this->setterOf($arg, $inner);
            if ($setter !== null) {
                if ($how !== 'effect') {
                    $this->toEffects($setter, $via, $depth, $visited, $out);
                }

                continue;
            }
            $next = $this->callableOf($arg, $inner);
            if ($next === null || ! $next[0] instanceof N\Function_) {
                continue;
            }
            [$f, $s, $name, $p, $h] = $next;
            $maybe = $possible || $p || ! $runs;
            $this->walk($f, $s, [...$via, ($runner ?? 'a call').'('.($name ?? 'function').')'], $maybe, $p ? $h : ($runs ? $how : 'callback'), $depth + 1, $visited, $out);
        }
    }

    /**
     * Whether `$fn` calls something the walk would follow: a function this reader finds, or a
     * state setter.
     *
     * @param  array<int, int>  $skip  the functions inside `$fn` that do not run with it
     */
    private function callsOn(N\Node $fn, Scope $inner, array $skip): bool
    {
        $found = false;
        $fn->traverse(function (N\Node $node) use ($inner, $skip, &$found) {
            if (isset($skip[spl_object_id($node)])) {
                return Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($node instanceof N\CallExpression) {
                $callee = ScriptMounts::unwrap($node->getCallee());
                $named = array_filter([$callee, ...array_map(ScriptMounts::unwrap(...), $node->getArguments())], static fn ($n): bool => $n instanceof N\Identifier || $n instanceof N\MemberExpression);
                if (array_filter($named, fn ($n): bool => $this->setterOf($n, $inner) !== null || $this->callableOf($n, $inner) !== null) !== []) {
                    $found = true;

                    return Traverser::STOP_TRAVERSING;
                }
            }

            return null;
        });

        return $found;
    }

    /** @param  array<int, array{0: int, 1: int, 2: int}>  $ranges */
    private function inside(int $line, array $ranges): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($line >= $from && $line <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names whose value goes in front of a URL in `$fn`'s own requests (`${apiPrefix}/orders`).
     *
     * @return array<string, true>
     */
    private function leadParams(N\Function_ $fn, string $path): array
    {
        if (! isset($this->leadParams[$fn])) {
            $from = ScriptSource::line($fn);
            $to = ScriptSource::endLine($fn);
            $names = [];
            foreach ($this->requests->prefixedIn($path) as $request) {
                if ($request['line'] >= $from && $request['line'] <= $to) {
                    $names[explode('.', $request['lead'])[0]] = true;
                }
            }
            $this->leadParams[$fn] = $names;
        }

        return $this->leadParams[$fn];
    }

    /**
     * The parameters of `$fn` a call gives a string: a literal argument, a name of the caller that
     * holds one, or the parameter's own default when the call leaves it out. A name that may hold
     * several URL prefixes is bound to all of them, but only for a parameter `$fn` puts in front
     * of a URL: following every name argument would cost more than it finds.
     *
     * @param  array<int, mixed>  $arguments
     * @param  array<string, array{0: string[], 1: bool}>  $outer  the caller's own bound parameters
     * @return array<string, array{0: string[], 1: bool}>
     */
    private function bind(N\Node $fn, array $arguments, Scope $scope, array $outer, string $path): array
    {
        if (! $fn instanceof N\Function_) {
            return [];
        }
        $bound = [];
        foreach ($fn->getParams() as $i => $param) {
            $default = null;
            if ($param instanceof N\AssignmentPattern) {
                $default = $param->getRight();
                $param = $param->getLeft();
            }
            if (! $param instanceof N\Identifier) {
                continue;
            }
            $given = $arguments[$i] ?? $default;
            if ($given === null) {
                continue;
            }
            $value = $this->stringOf($given, $scope, $outer);
            $given = ScriptMounts::unwrap($given);
            if ($value !== null) {
                $bound[$param->getName()] = [[$value], true];
            } elseif ($given instanceof N\Identifier && isset($outer[$given->getName()])) {
                $bound[$param->getName()] = $outer[$given->getName()];
            } elseif (($given instanceof N\Identifier || $given instanceof N\MemberExpression && ! $given->getComputed()) && isset($this->leadParams($fn, $path)[$param->getName()])) {
                // A name that holds one of several URL prefixes (`isMobile ? '/m' : '/admin'`):
                // the callee's URL is each of them. Only a name, and only paths: an id, a state or
                // a label passed along is no prefix, and binding it would walk the callee once per
                // value for nothing.
                /** @var array<int, array{0: string[], 1: bool}|null> $known */
                $known = $this->namedValues[$scope] ?? [];
                $memo = spl_object_id($given);
                if (! array_key_exists($memo, $known)) {
                    $whole = true;
                    /** @var string[] $values */
                    $values = array_values(array_unique($this->valuesOf($given, $scope, [], $whole, 0)));
                    $paths = $values !== [] && array_filter($values, static fn (string $v): bool => preg_match('#^(/|https?://)#', $v) !== 1) === [];
                    $known[$memo] = $paths ? [$values, (bool) $whole] : null;
                    $this->namedValues[$scope] = $known;
                }
                if ($known[$memo] !== null) {
                    $bound[$param->getName()] = $known[$memo];
                }
            }
        }

        return $bound;
    }

    /**
     * The strings a URL's leading name can hold: a parameter the call bound, a name of the
     * function or the module, a property path over object literals (`provider.ordersUrl` with
     * `provider = PROVIDERS[code]` gives every provider's `ordersUrl`).
     *
     * @param  array<string, array{0: string[], 1: bool}>  $bindings
     * @return array{0: string[], 1: bool} the values, and whether every branch was known
     */
    private function leadValues(string $lead, Scope $scope, array $bindings): array
    {
        $segments = explode('.', $lead);
        $head = array_shift($segments);
        if ($segments === [] && isset($bindings[$head])) {
            return $bindings[$head];
        }
        $whole = true;
        $values = $this->valuesOfName($head, $scope, $segments, $whole, 0);

        return [array_values(array_unique($values)), $whole];
    }

    /**
     * @param  string[]  $path
     * @return string[]
     */
    private function valuesOfName(string $name, Scope $scope, array $path, bool &$whole, int $depth): array
    {
        $found = $scope->lookup($name, $this->modules);
        if (isset($found['reassigned'], $found['scope'])) {
            // `let base = '/a'; if (x) base = '/b';`: every value it is given, none of them certain
            // when they differ.
            $values = [];
            foreach ($this->assignedValues($name, $found) as $value) {
                $values = [...$values, ...$this->valuesOf($value, $found['scope'], $path, $whole, $depth + 1)];
            }

            return $values;
        }
        if (! isset($found['node'], $found['scope']) || isset($found['prop'])) {
            $whole = false;

            return [];
        }

        return $this->valuesOf($found['node'], $found['scope'], $path, $whole, $depth + 1);
    }

    /**
     * The values a reassigned name is given: the one it is declared with and every `name = x`
     * where it is declared (a function's body or the module). An assignment that is not a plain
     * `=` (`base += '/x'`) gives a value this reader does not know: null.
     *
     * @param  array{node?: N\Node, scope?: Scope}  $found
     * @return array<int, ?N\Node>
     */
    private function assignedValues(string $name, array $found): array
    {
        $scope = $found['scope'] ?? null;
        $where = $scope?->function ?? $scope?->module->program;
        $values = isset($found['node']) ? [$found['node']] : [];
        $where?->traverse(function (N\Node $node) use ($name, &$values) {
            $target = match (true) {
                $node instanceof N\AssignmentExpression => ScriptMounts::unwrap($node->getLeft()),
                $node instanceof N\UpdateExpression => ScriptMounts::unwrap($node->getArgument()),
                default => null,
            };
            if ($target instanceof N\Identifier && $target->getName() === $name) {
                $values[] = $node instanceof N\AssignmentExpression && $node->getOperator() === '=' ? $node->getRight() : null;
            }

            return null;
        });

        return $values;
    }

    /**
     * @param  string[]  $path  the properties still to read
     * @return string[]
     */
    private function valuesOf(mixed $expr, Scope $scope, array $path, bool &$whole, int $depth): array
    {
        $expr = ScriptMounts::unwrap($expr);
        if ($depth > self::MAX_VALUE_STEPS) {
            $whole = false;

            return [];
        }
        if ($expr instanceof N\Identifier) {
            return $this->valuesOfName($expr->getName(), $scope, $path, $whole, $depth);
        }
        if ($expr instanceof N\LogicalExpression && in_array($expr->getOperator(), ['||', '??'], true)
            || $expr instanceof N\ConditionalExpression) {
            $branches = $expr instanceof N\ConditionalExpression ? [$expr->getConsequent(), $expr->getAlternate()] : [$expr->getLeft(), $expr->getRight()];
            $out = [];
            foreach ($branches as $branch) {
                if (ScriptMounts::unwrap($branch) instanceof N\NullLiteral) {
                    continue;
                }
                $out = [...$out, ...$this->valuesOf($branch, $scope, $path, $whole, $depth + 1)];
            }

            return $out;
        }
        if ($expr instanceof N\MemberExpression) {
            $object = $expr->getObject();
            if (! $expr->getComputed()) {
                $property = (string) ScriptMounts::propertyName($expr->getProperty());
                $ref = $property === 'current' ? $this->refOf($object, $scope) : null;
                if ($ref !== null) {
                    return $this->refValues($ref[0], $ref[1], $ref[2], $path, $whole, $depth + 1);
                }

                return $this->valuesOf($object, $scope, [$property, ...$path], $whole, $depth + 1);
            }
            // PROVIDERS[code]: any of the object's entries.
            $out = [];
            foreach ($this->objectsOf($object, $scope, $whole, $depth + 1) as [$literal, $literalScope]) {
                foreach ($literal->getProperties() as $property) {
                    if ($property instanceof N\Property) {
                        $out = [...$out, ...$this->valuesOf($property->getValue(), $literalScope, $path, $whole, $depth + 1)];
                    }
                }
            }

            return $out;
        }
        if ($expr instanceof N\CallExpression) {
            $callee = ScriptMounts::unwrap($expr->getCallee());
            $called = $callee instanceof N\Identifier ? $this->callableOf($callee, $scope) : null;
            if ($called === null || ! $called[0] instanceof N\Function_) {
                $whole = false;

                return [];
            }
            $out = [];
            foreach ($this->returnsOf($called[0]) as $returned) {
                $out = [...$out, ...$this->valuesOf($returned, $called[1]->inner($called[0], $called[1]->loops), $path, $whole, $depth + 1)];
            }

            return $out;
        }
        if ($path === []) {
            $value = $this->stringOf($expr, $scope, []);
            if ($value === null) {
                $whole = false;

                return [];
            }

            return [$value];
        }
        if ($expr instanceof N\ObjectExpression) {
            $key = array_shift($path);
            foreach ($expr->getProperties() as $property) {
                if ($property instanceof N\Property && ! $property->getComputed() && ScriptMounts::propertyName($property->getKey()) === $key) {
                    return $this->valuesOf($property->getValue(), $scope, $path, $whole, $depth + 1);
                }
            }
        }
        $whole = false;

        return [];
    }

    /**
     * `ref` of `ref.current`, when it is a `useRef()` of a component: the call, the scope it was
     * declared in, its name.
     *
     * @return ?array{0: N\CallExpression, 1: Scope, 2: string}
     */
    private function refOf(mixed $object, Scope $scope): ?array
    {
        $object = ScriptMounts::unwrap($object);
        if (! $object instanceof N\Identifier) {
            return null;
        }
        $found = $scope->lookup($object->getName(), $this->modules);
        $node = isset($found['node']) ? ScriptMounts::unwrap($found['node']) : null;

        return $node instanceof N\CallExpression && Scope::isHook($node, 'useRef') && isset($found['scope'])
            ? [$node, $found['scope'], $object->getName()]
            : null;
    }

    /**
     * What a ref can hold: its initial value and everything the component assigns to
     * `ref.current`, each read in the function the assignment is written in.
     *
     * @param  string[]  $path
     * @return string[]
     */
    private function refValues(N\CallExpression $call, Scope $scope, string $name, array $path, bool &$whole, int $depth): array
    {
        $out = [];
        $initial = ScriptMounts::unwrap($call->getArguments()[0] ?? null);
        if ($initial !== null && ! $initial instanceof N\NullLiteral && ! ($initial instanceof N\Identifier && $initial->getName() === 'undefined')) {
            $out = $this->valuesOf($initial, $scope, $path, $whole, $depth + 1);
        }
        $component = $scope->function;
        if ($component === null) {
            $whole = false;

            return $out;
        }
        $functions = [];
        $assignments = [];
        $component->traverse(function (N\Node $node) use ($component, $name, &$functions, &$assignments) {
            if ($node !== $component && $node instanceof N\Function_) {
                $functions[] = $node;
            } elseif ($node instanceof N\AssignmentExpression && $node->getOperator() === '=') {
                $left = ScriptMounts::unwrap($node->getLeft());
                $target = $left instanceof N\MemberExpression ? ScriptMounts::unwrap($left->getObject()) : null;
                if ($target instanceof N\Identifier && $target->getName() === $name && ScriptMounts::propertyName($left->getProperty()) === 'current') {
                    $assignments[] = $node;
                }
            }

            return null;
        });
        $span = static fn (N\Node $n): array => [$n->getLocation()->getStart()->getIndex(), $n->getLocation()->getEnd()->getIndex()];
        foreach ($assignments as $assignment) {
            [$at] = $span($assignment);
            $chain = array_filter($functions, static function (N\Node $f) use ($span, $at): bool {
                [$from, $to] = $span($f);

                return $from <= $at && $at < $to;
            });
            usort($chain, static fn (N\Node $a, N\Node $b): int => $span($a)[0] <=> $span($b)[0]);
            $inner = $scope;
            foreach ($chain as $fn) {
                $inner = $inner->inner($fn, $inner->loops);
            }
            $out = [...$out, ...$this->valuesOf($assignment->getRight(), $inner, $path, $whole, $depth + 1)];
        }

        return $out;
    }

    /**
     * The object literals an expression can be.
     *
     * @return array<int, array{0: N\ObjectExpression, 1: Scope}>
     */
    private function objectsOf(mixed $expr, Scope $scope, bool &$whole, int $depth): array
    {
        $expr = ScriptMounts::unwrap($expr);
        if ($depth > self::MAX_VALUE_STEPS) {
            return [];
        }
        if ($expr instanceof N\ObjectExpression) {
            return [[$expr, $scope]];
        }
        if ($expr instanceof N\Identifier) {
            $found = $scope->lookup($expr->getName(), $this->modules);

            return isset($found['node'], $found['scope']) && ! isset($found['prop']) ? $this->objectsOf($found['node'], $found['scope'], $whole, $depth + 1) : [];
        }
        $whole = false;

        return [];
    }

    /**
     * What a function returns: its expression body, or the argument of each `return` outside
     * the functions it declares.
     *
     * @return N\Node[]
     */
    private function returnsOf(N\Function_ $fn): array
    {
        $body = $fn->getBody();
        if ($fn instanceof N\ArrowFunctionExpression && $fn->getExpression()) {
            return [$body];
        }
        $out = [];
        $body->traverse(function (N\Node $node) use (&$out) {
            if ($node instanceof N\Function_ || $node instanceof N\Class_) {
                return Traverser::DONT_TRAVERSE_CHILD_NODES;
            }
            if ($node instanceof N\ReturnStatement && $node->getArgument() instanceof N\Node) {
                $out[] = $node->getArgument();
            }

            return null;
        });

        return $out;
    }

    /** @param  array<string, array{0: string[], 1: bool}>  $outer */
    private function stringOf(mixed $expr, Scope $scope, array $outer, int $hops = 0): ?string
    {
        $expr = ScriptMounts::unwrap($expr);
        $value = ScriptMounts::stringValue($expr);
        if ($value !== null || $hops > 3) {
            return $value;
        }
        if ($expr instanceof N\TemplateLiteral && $expr->getExpressions() === []) {
            return implode('', array_map(static fn (N\TemplateElement $q): string => (string) $q->getValue(), $expr->getQuasis()));
        }
        if ($expr instanceof N\Identifier) {
            if (isset($outer[$expr->getName()])) {
                [$values, $whole] = $outer[$expr->getName()];

                return count($values) === 1 && $whole ? $values[0] : null;
            }
            $found = $scope->lookup($expr->getName(), $this->modules);

            return isset($found['node']) && ! isset($found['prop']) ? $this->stringOf($found['node'], $found['scope'] ?? $scope, [], $hops + 1) : null;
        }

        return null;
    }

    /**
     * The functions inside `$fn` that do not run when `$fn` runs: a listener it registers
     * (`addEventListener`, `on...`, `subscribe`, `setInterval`), a function it stores (`const f = () =>`,
     * `x.onload = () =>`) and the cleanup it returns. Their lines are not `$fn`'s requests; a stored
     * function that `$fn` calls is reached by that call.
     *
     * @return array<int, array{0: int, 1: int, 2: int}> first line, last line, node id
     */
    private function deferred(N\Node $fn): array
    {
        $out = [];
        $mark = static function (mixed $node) use (&$out): void {
            $node = ScriptMounts::unwrap($node);
            if ($node instanceof N\Function_) {
                $out[spl_object_id($node)] = [ScriptSource::line($node), ScriptSource::endLine($node), spl_object_id($node)];
            }
        };
        $body = $fn instanceof N\Function_ ? $fn->getBody() : null;
        if ($body instanceof N\BlockStatement) {
            foreach ($body->getBody() as $statement) {
                if ($statement instanceof N\ReturnStatement) {
                    $mark($statement->getArgument());
                }
            }
        }
        $fn->traverse(function (N\Node $node) use ($fn, $mark) {
            if ($node === $fn) {
                return null;
            }
            if ($node instanceof N\VariableDeclarator) {
                $mark($node->getInit());
            } elseif ($node instanceof N\AssignmentExpression) {
                $mark($node->getRight());
            } elseif ($node instanceof N\CallExpression) {
                $callee = ScriptMounts::unwrap($node->getCallee());
                $name = match (true) {
                    $callee instanceof N\Identifier => $callee->getName(),
                    $callee instanceof N\MemberExpression && ! $callee->getComputed() => ScriptMounts::propertyName($callee->getProperty()),
                    default => null,
                };
                if ($name !== null && preg_match(self::LATER, $name) === 1) {
                    foreach ($node->getArguments() as $arg) {
                        $mark($arg);
                    }
                }
            }

            return null;
        });

        return array_values($out);
    }

    /**
     * `window.location.href = '/x'`, `location.assign('/x')`, `window.open('/x')`: where the handler
     * sends the browser, when the address is written in the code.
     *
     * @param  array<string,mixed>  $out
     */
    private function navigation(N\Node $node, Scope $scope, string $path, array &$out): void
    {
        $target = null;
        if ($node instanceof N\AssignmentExpression && $node->getOperator() === '=') {
            $left = $scope->module->text->text($node->getLeft(), 60);
            if (preg_match('/^(?:window\.)?(?:document\.)?location(?:\.href)?$/', $left) === 1) {
                $target = $node->getRight();
            }
        } elseif ($node instanceof N\CallExpression) {
            $callee = $scope->module->text->text($node->getCallee(), 60);
            if (preg_match('/^(?:window\.)?(?:location\.(?:assign|replace)|open)$/', $callee) === 1) {
                $target = $node->getArguments()[0] ?? null;
            }
        }
        $target = ScriptMounts::unwrap($target);
        $url = ScriptMounts::stringValue($target);
        if ($url === null && $target instanceof N\TemplateLiteral) {
            $url = implode('{}', array_map(static fn (N\TemplateElement $q): string => (string) $q->getValue(), $target->getQuasis()));
        }
        if ($url !== null && $url !== '' && $url !== '#') {
            $out['navigates'][$url.'|'.ScriptSource::line($node)] = ['url' => $url, 'file' => $path, 'line' => ScriptSource::line($node)];
        }
    }

    /**
     * The effects a component declares and the names their dependency lists watch.
     *
     * @return array<int, array{0: N\Node, 1: string[]}>
     */
    private function effectsOf(N\Node $component): array
    {
        if (isset($this->effects[$component])) {
            return $this->effects[$component];
        }
        $list = [];
        $component->traverse(function (N\Node $node) use (&$list) {
            if ($node instanceof N\CallExpression && Scope::isHook($node, 'useEffect', 'useLayoutEffect')) {
                $args = $node->getArguments();
                $fn = ScriptMounts::unwrap($args[0] ?? null);
                $deps = ScriptMounts::unwrap($args[1] ?? null);
                if ($fn instanceof N\Function_ && $deps instanceof N\ArrayExpression) {
                    $names = [];
                    foreach ($deps->getElements() as $dep) {
                        $root = ScriptMounts::unwrap($dep);
                        while ($root instanceof N\MemberExpression) {
                            $root = ScriptMounts::unwrap($root->getObject());
                        }
                        if ($root instanceof N\Identifier) {
                            $names[] = $root->getName();
                        }
                    }
                    $list[] = [$fn, $names];
                }
            }

            return null;
        });

        return $this->effects[$component] = $list;
    }
}
