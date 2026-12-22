<?php

declare(strict_types=1);

namespace Mapin\Access;

use Mapin\Extract\Php\Calls;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Reads authorization out of one PHP call (SPEC.md section 4.4): what a controller, a service or a
 * compiled Blade template asks about the user. Pure syntax plus the two lookups the reference
 * visitor already has (a class name and the type of an expression); it runs nothing and queries
 * nothing.
 *
 * Generic on purpose. It knows what Laravel and spatie/laravel-permission ship: `authorize()`, the
 * Gate (facade, injected contract, and the `app(Gate::class)` that `@can` compiles to), `can()` and
 * its siblings on the user, `hasPermissionTo()` and `hasRole()` and their siblings, and
 * `$this->middleware()` in a controller. What a host adds of its own (`hasModuleAccess('x')`, a
 * home-made `userCan()`) is declared in `mapin.authorization.calls`, never guessed.
 *
 * A check whose ability is not a string literal is reported as KIND_DYNAMIC rather than dropped, so
 * a count of "routes with a control" can say how many controls it could not read.
 */
final class AccessCheckDetector
{
    private const GATE_FQCNS = ['illuminate\contracts\auth\access\gate', 'illuminate\auth\access\gate'];

    private const GATE_FACADE = 'illuminate\support\facades\gate';

    private const GATE_METHODS = ['allows', 'denies', 'check', 'any', 'none', 'authorize', 'inspect'];

    private const CAN_METHODS = ['can', 'cannot', 'cant', 'canany'];

    private const SPATIE_PERMISSION_METHODS = ['haspermissionto', 'hasanypermission', 'hasallpermissions', 'hasdirectpermission', 'checkpermissionto'];

    private const SPATIE_ROLE_METHODS = ['hasrole', 'hasanyrole', 'hasallroles', 'hasexactroles'];

    /** @var array<string, array<int, array{name:string, class:?string, checks: array<int, array{kind:string, arg:int, action_arg:?int}>}>> lowercase method name => declared calls */
    private array $configured = [];

    /** @var (callable(string, string, ?string): array{0: ?array{class: string, source: string}, 1: string[]})|null */
    private $constantLookup = null;

    /** The class `self::` means where the call being read is. */
    private ?string $selfClass = null;

    /** @var array<string, true> lowercase classes consulted for a constant while reading the current check */
    private array $reads = [];

    /** @var array<string, ?Node\Expr> a constant's value as PHP source => the expression it parses to */
    private array $parsed = [];

    private ?Parser $parser = null;

    /**
     * How to read a class constant (`Role::ADMIN`, `self::EDIT`) used as an ability: the reference
     * visitor answers from the symbol index, given the class as written, the constant's name and
     * the class `self::` means there, with the class that declares it, its value as PHP source and
     * every class it looked at. Set as the visitor enters a class (and with no class, for a file's
     * top level or a template).
     *
     * @param  (callable(string, string, ?string): array{0: ?array{class: string, source: string}, 1: string[]})|null  $lookup
     */
    public function useConstants(?callable $lookup, ?string $selfClass): void
    {
        $this->constantLookup = $lookup;
        $this->selfClass = $selfClass;
    }

    /** @param array<int, array<string,mixed>> $configuredCalls `mapin.authorization.calls` */
    public function __construct(array $configuredCalls = [])
    {
        foreach ($configuredCalls as $call) {
            $name = is_string($call['name'] ?? null) ? $call['name'] : null;
            if ($name === null) {
                continue;
            }
            $checks = [];
            foreach ((array) ($call['checks'] ?? []) as $check) {
                $kind = $check['kind'] ?? null;
                if (! in_array($kind, [AccessCheck::KIND_PERMISSION, AccessCheck::KIND_MODULE, AccessCheck::KIND_ROLE], true) || ! is_int($check['arg'] ?? null)) {
                    continue;
                }
                $checks[] = ['kind' => $kind, 'arg' => $check['arg'], 'action_arg' => is_int($check['action_arg'] ?? null) ? $check['action_arg'] : null];
            }
            if ($checks !== []) {
                $this->configured[strtolower($name)][] = [
                    'name' => $name,
                    'class' => is_string($call['class'] ?? null) ? strtolower(ltrim($call['class'], '\\')) : null,
                    'checks' => $checks,
                ];
            }
        }
    }

    /**
     * @param  callable(string): ?string  $className  resolves a class name as written to a FQCN
     * @param  callable(Node\Expr): ?string  $typeOf  the type the reference visitor tracks for an expression
     * @param  callable(Node\Expr): string  $print  prints an expression
     * @return AccessCheck[]
     */
    public function detect(Node $node, callable $className, callable $typeOf, callable $print): array
    {
        // Every constant this call reads, its action included, is a dependency of the checks it yields.
        $this->reads = [];
        if (Calls::makesClosure($node)) {
            // `$this->authorize(...)` makes a Closure: nothing is checked where it is written.
            return [];
        }
        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            return $this->fromMethodCall($node, $typeOf, $print);
        }
        if ($node instanceof Node\Expr\StaticCall) {
            return $this->fromStaticCall($node, $className, $print);
        }
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            return $this->configuredChecks(strtolower($node->name->toString()), null, $node, $print);
        }

        return [];
    }

    /**
     * `$this->middleware('a')->only('index')`, called on the outermost call of the chain. Null when
     * the node is not the start of a controller middleware declaration.
     *
     * @return array{checks: AccessCheck[], inner: Node\Expr\MethodCall, only: string[], except: string[]}|null
     */
    public function controllerMiddleware(Node $node, callable $print): ?array
    {
        if (! $node instanceof Node\Expr\MethodCall || ! $node->name instanceof Node\Identifier || Calls::makesClosure($node)) {
            return null;
        }
        $this->reads = [];
        $only = [];
        $except = [];
        $call = $node;
        while ($call instanceof Node\Expr\MethodCall && $call->name instanceof Node\Identifier && in_array(strtolower($call->name->toString()), ['only', 'except'], true)) {
            [$names] = $this->literals((Calls::args($call)[0] ?? null)?->value);
            if (strtolower($call->name->toString()) === 'only') {
                $only = $names;
            } else {
                $except = $names;
            }
            $call = $call->var;
        }
        if (! $call instanceof Node\Expr\MethodCall || ! $call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== 'middleware' || ! $this->isThis($call->var) || Calls::makesClosure($call)) {
            return null;
        }

        $checks = [];
        $value = (Calls::args($call)[0] ?? null)?->value;
        foreach ($value instanceof Node\Expr\Array_ ? $value->items : [new Node\ArrayItem($value ?? new Node\Scalar\String_(''))] as $item) {
            $expr = $item->value ?? null;
            if ($expr instanceof Node\Scalar\String_) {
                $checks[] = new AccessCheck(AccessCheck::KIND_MIDDLEWARE, $expr->value, 'controller_middleware', $node->getStartLine(), only: $only, except: $except, reads: array_keys($this->reads));
            } elseif ($expr !== null && ! $expr instanceof Node\Expr\Closure && ! $expr instanceof Node\Expr\ArrowFunction) {
                // A closure is read from inside: its checks are the controller's (ReferenceVisitor::middlewareScope()).
                $checks[] = new AccessCheck(AccessCheck::KIND_DYNAMIC, $print($expr), 'controller_middleware', $node->getStartLine());
            }
        }

        return ['checks' => $checks, 'inner' => $call, 'only' => $only, 'except' => $except];
    }

    /**
     * Whether a call to this method is read as an access check where it is written, so its body is
     * how that check is answered and not another check of the route: `can()`, Spatie's methods and
     * the host's declared calls (by name, and by class when the declaration names one).
     */
    public function isCheckMethod(string $class, string $method): bool
    {
        $name = strtolower($method);
        if (in_array($name, [...self::CAN_METHODS, ...self::SPATIE_PERMISSION_METHODS, ...self::SPATIE_ROLE_METHODS], true)) {
            return true;
        }
        foreach ($this->configured[$name] ?? [] as $declared) {
            if ($declared['class'] === null || $declared['class'] === strtolower(ltrim($class, '\\'))) {
                return true;
            }
        }

        return false;
    }

    /** @return AccessCheck[] */
    private function fromMethodCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node, callable $typeOf, callable $print): array
    {
        if (! $node->name instanceof Node\Identifier) {
            return [];
        }
        $name = strtolower($node->name->toString());
        $line = $node->getStartLine();

        if ($this->isThis($node->var) && in_array($name, ['authorize', 'authorizeforuser'], true)) {
            return $this->abilityChecks(Calls::args($node), $name === 'authorizeforuser' ? 1 : 0, AccessCheck::KIND_PERMISSION, 'authorize', $line, $print, model: true);
        }
        if (in_array($name, self::GATE_METHODS, true) && $this->isGateReceiver($node->var, $typeOf)) {
            return $this->abilityChecks(Calls::args($node), 0, AccessCheck::KIND_PERMISSION, $name === 'authorize' ? 'authorize' : 'gate', $line, $print, model: true);
        }
        if (in_array($name, self::CAN_METHODS, true)) {
            return $this->abilityChecks(Calls::args($node), 0, AccessCheck::KIND_PERMISSION, 'can', $line, $print, model: true);
        }
        if (in_array($name, self::SPATIE_PERMISSION_METHODS, true)) {
            return $this->abilityChecks(Calls::args($node), 0, AccessCheck::KIND_PERMISSION, 'spatie_permission', $line, $print);
        }
        if (in_array($name, self::SPATIE_ROLE_METHODS, true)) {
            return $this->abilityChecks(Calls::args($node), 0, AccessCheck::KIND_ROLE, 'spatie_role', $line, $print, splitPipes: true);
        }

        return $this->configuredChecks($name, null, $node, $print);
    }

    /** @return AccessCheck[] */
    private function fromStaticCall(Node\Expr\StaticCall $node, callable $className, callable $print): array
    {
        if (! $node->name instanceof Node\Identifier || ! $node->class instanceof Node\Name) {
            return [];
        }
        $name = strtolower($node->name->toString());
        $class = $className($node->class->toString());
        $classLower = $class !== null ? strtolower(ltrim($class, '\\')) : null;
        $line = $node->getStartLine();

        if ($classLower === self::GATE_FACADE) {
            if (in_array($name, self::GATE_METHODS, true)) {
                return $this->abilityChecks(Calls::args($node), 0, AccessCheck::KIND_PERMISSION, $name === 'authorize' ? 'authorize' : 'gate', $line, $print, model: true);
            }
            if ($name === 'define') {
                return $this->abilityChecks(Calls::args($node), 0, AccessCheck::KIND_DEFINE, 'gate_define', $line, $print);
            }

            return [];
        }

        return $this->configuredChecks($name, $classLower, $node, $print);
    }

    /**
     * @param  Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall|Node\Expr\FuncCall  $call
     * @return AccessCheck[]
     */
    private function configuredChecks(string $name, ?string $classLower, Node\Expr\CallLike $call, callable $print): array
    {
        if (! isset($this->configured[$name])) {
            return [];
        }
        $args = Calls::args($call);
        $result = [];
        foreach ($this->configured[$name] as $declared) {
            if ($declared['class'] !== null && $declared['class'] !== $classLower) {
                continue;
            }
            foreach ($declared['checks'] as $check) {
                $action = null;
                if ($check['action_arg'] !== null) {
                    [$actions] = $this->literals($args[$check['action_arg']]->value ?? null);
                    $action = $actions[0] ?? null;
                }
                $result = [...$result, ...$this->abilityChecks($args, $check['arg'], $check['kind'], 'custom:'.$declared['name'], $call->getStartLine(), $print, action: $action)];
            }
        }

        return $result;
    }

    /**
     * @param  Node\Arg[]  $args
     * @return AccessCheck[]
     */
    private function abilityChecks(array $args, int $index, string $kind, string $mechanism, int $line, callable $print, ?string $action = null, bool $model = false, bool $splitPipes = false): array
    {
        $value = ($args[$index] ?? null)?->value;
        if ($value === null) {
            return [];
        }
        [$names, $complete] = $this->literals($value, $splitPipes);
        $reads = array_keys($this->reads);
        $modelName = null;
        if ($model && isset($args[$index + 1]) && $args[$index + 1]->value instanceof Node\Expr\ClassConstFetch
            && $args[$index + 1]->value->class instanceof Node\Name && $args[$index + 1]->value->name instanceof Node\Identifier
            && strtolower($args[$index + 1]->value->name->toString()) === 'class') {
            $modelName = $args[$index + 1]->value->class->toString();
        }

        $checks = [];
        foreach ($names as $name) {
            $checks[] = new AccessCheck($kind, $name, $mechanism, $line, $action, $modelName, reads: $reads);
        }
        if (! $complete && $kind !== AccessCheck::KIND_DEFINE) {
            $checks[] = new AccessCheck(AccessCheck::KIND_DYNAMIC, $print($value), $mechanism, $line, $action, reads: $reads);
        } elseif (! $complete) {
            $checks[] = new AccessCheck(AccessCheck::KIND_DYNAMIC, $print($value), $mechanism, $line, reads: $reads);
        }

        return $checks;
    }

    /**
     * The strings an argument holds: a literal, every element of an array, a class constant or a
     * backed enum case (`->value` or the case itself, which Laravel and Spatie turn into its value),
     * an array_merge() or a concatenation of those. `self::` means $context, the class the
     * expression was written in.
     *
     * @return array{0: string[], 1: bool} the strings, and whether the whole argument could be read
     */
    private function literals(?Node $expr, bool $splitPipes = false, ?string $context = null, int $depth = 0): array
    {
        if ($depth > 10) {
            return [[], false];
        }
        $context ??= $this->selfClass;
        if ($expr instanceof Node\Scalar\String_) {
            $values = $splitPipes ? array_map('trim', explode('|', $expr->value)) : [$expr->value];

            return [array_values(array_filter($values, static fn (string $v): bool => $v !== '')), true];
        }
        if ($expr instanceof Node\Expr\Array_) {
            $names = [];
            $complete = true;
            foreach ($expr->items as $item) {
                [$inner, $ok] = $this->literals($item->value, $splitPipes, $context, $depth + 1);
                $names = [...$names, ...$inner];
                $complete = $complete && $ok;
            }

            return [$names, $complete];
        }

        if ($expr instanceof Node\Expr\PropertyFetch && $expr->var instanceof Node\Expr\ClassConstFetch
            && $expr->name instanceof Node\Identifier && $expr->name->toString() === 'value') {
            return $this->literals($expr->var, $splitPipes, $context, $depth + 1);
        }
        if ($expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier
            && strtolower($expr->name->toString()) !== 'class') {
            return $this->constantLiterals($expr->class->toString(), $expr->name->toString(), $splitPipes, $context, $depth);
        }
        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name && strtolower($expr->name->toString()) === 'array_merge') {
            $names = [];
            $complete = Calls::args($expr) !== [];
            foreach (Calls::args($expr) as $arg) {
                [$inner, $ok] = $this->literals($arg->value, $splitPipes, $context, $depth + 1);
                $names = [...$names, ...$inner];
                $complete = $complete && $ok;
            }

            return [$names, $complete];
        }
        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            [$left, $leftOk] = $this->literals($expr->left, false, $context, $depth + 1);
            [$right, $rightOk] = $this->literals($expr->right, false, $context, $depth + 1);
            if ($leftOk && $rightOk && count($left) === 1 && count($right) === 1) {
                return $this->literals(new Node\Scalar\String_($left[0].$right[0]), $splitPipes, $context, $depth + 1);
            }

            return [[], false];
        }

        return [[], false];
    }

    /** @return array{0: string[], 1: bool} */
    private function constantLiterals(string $class, string $name, bool $splitPipes, ?string $context, int $depth): array
    {
        if ($this->constantLookup === null) {
            return [[], false];
        }
        [$found, $consulted] = ($this->constantLookup)($class, $name, $context);
        foreach ($consulted as $read) {
            $this->reads[strtolower($read)] = true;
        }
        if ($found === null) {
            return [[], false];
        }
        if (! array_key_exists($found['source'], $this->parsed)) {
            $this->parsed[$found['source']] = $this->parseExpression($found['source']);
        }

        return $this->literals($this->parsed[$found['source']], $splitPipes, $found['class'], $depth + 1);
    }

    /** A stored constant value back to an expression; its class names were stored fully qualified. */
    private function parseExpression(string $source): ?Node\Expr
    {
        try {
            $stmts = ($this->parser ??= (new ParserFactory)->createForNewestSupportedVersion())->parse('<?php '.$source.';');
        } catch (Error) {
            return null;
        }
        $first = $stmts[0] ?? null;

        return $first instanceof Node\Stmt\Expression ? $first->expr : null;
    }

    private function isThis(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\Variable && $expr->name === 'this';
    }

    /** The Gate facade is handled by the caller; this is the instance forms: a typed Gate, or what `@can` compiles to. */
    private function isGateReceiver(Node\Expr $receiver, callable $typeOf): bool
    {
        if ($receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name && strtolower($receiver->name->toString()) === 'app') {
            $arg = (Calls::args($receiver)[0] ?? null)?->value;

            return $arg instanceof Node\Expr\ClassConstFetch && $arg->class instanceof Node\Name
                && in_array(strtolower(ltrim($arg->class->toString(), '\\')), self::GATE_FQCNS, true);
        }
        $type = $typeOf($receiver);

        return $type !== null && in_array(strtolower(ltrim($type, '\\')), self::GATE_FQCNS, true);
    }
}
