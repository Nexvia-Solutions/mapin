<?php

declare(strict_types=1);

namespace Mapin\Resolve;

use Illuminate\Support\Str;
use Mapin\Access\AccessCheck;
use Mapin\Access\AccessCheckDetector;
use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Extract\Php\Calls;
use Mapin\Extract\Php\TypeExpr;
use Mapin\Extract\SymbolIndex;
use Mapin\Graph\Edge;
use Mapin\Graph\EdgeType;
use Mapin\Graph\Key;
use Mapin\Graph\Node as GraphNode;
use Mapin\Graph\NodeType;
use Mapin\Graph\Resolution;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard as PrettyPrinter;

/**
 * Second pass, run once the SymbolIndex holds every class in the build (fresh or hydrated - see
 * SymbolIndex). Walks one file's already-parsed AST, tracks the type of every local variable in
 * scope as it goes, and resolves each call/new/app() site against the index. Every rule here was
 * measured against a real Laravel application before being written; see SPEC.md section 4.1 and
 * 4.2, and the phase 0 spike this was ported from (mapin/spike/resolve.php).
 */
final class ReferenceVisitor extends NodeVisitorAbstract
{
    /** How deep typeOf() goes into one expression (a call of a chain is one step). */
    private const MAX_TYPE_STEPS = 64;

    private const RELATION_MUTATORS = [
        'save', 'savemany', 'attach', 'detach', 'sync', 'syncwithoutdetaching',
        'togglewithoutdetaching', 'toggle', 'associate', 'dissociate',
        'updateexistingpivot', 'createmany', 'createmanyquietly',
    ];

    private const THROWABLE_SCALARS = ['getmessage', 'getcode', 'getfile', 'getline', 'gettraceasstring', '__tostring', 'gettrace'];

    /** Laravel's own default facade aliases, registered via config('app.aliases') at boot. */
    private const DEFAULT_FACADE_ALIASES = [
        'app' => 'Illuminate\Foundation\Application', 'artisan' => 'Illuminate\Support\Facades\Artisan',
        'auth' => 'Illuminate\Support\Facades\Auth', 'blade' => 'Illuminate\Support\Facades\Blade',
        'broadcast' => 'Illuminate\Support\Facades\Broadcast', 'bus' => 'Illuminate\Support\Facades\Bus',
        'cache' => 'Illuminate\Support\Facades\Cache', 'config' => 'Illuminate\Support\Facades\Config',
        'cookie' => 'Illuminate\Support\Facades\Cookie', 'crypt' => 'Illuminate\Support\Facades\Crypt',
        'date' => 'Illuminate\Support\Facades\Date', 'db' => 'Illuminate\Support\Facades\DB',
        'event' => 'Illuminate\Support\Facades\Event', 'file' => 'Illuminate\Support\Facades\File',
        'gate' => 'Illuminate\Support\Facades\Gate', 'hash' => 'Illuminate\Support\Facades\Hash',
        'http' => 'Illuminate\Support\Facades\Http', 'lang' => 'Illuminate\Support\Facades\Lang',
        'log' => 'Illuminate\Support\Facades\Log', 'mail' => 'Illuminate\Support\Facades\Mail',
        'notification' => 'Illuminate\Support\Facades\Notification', 'password' => 'Illuminate\Support\Facades\Password',
        'process' => 'Illuminate\Support\Facades\Process', 'queue' => 'Illuminate\Support\Facades\Queue',
        'ratelimiter' => 'Illuminate\Support\Facades\RateLimiter', 'redirect' => 'Illuminate\Support\Facades\Redirect',
        'redis' => 'Illuminate\Support\Facades\Redis', 'request' => 'Illuminate\Support\Facades\Request',
        'response' => 'Illuminate\Support\Facades\Response', 'route' => 'Illuminate\Support\Facades\Route',
        'schema' => 'Illuminate\Support\Facades\Schema', 'schedule' => 'Illuminate\Support\Facades\Schedule',
        'session' => 'Illuminate\Support\Facades\Session',
        'storage' => 'Illuminate\Support\Facades\Storage', 'str' => 'Illuminate\Support\Str',
        'arr' => 'Illuminate\Support\Arr', 'url' => 'Illuminate\Support\Facades\URL',
        'validator' => 'Illuminate\Support\Facades\Validator', 'view' => 'Illuminate\Support\Facades\View',
        'vite' => 'Illuminate\Support\Facades\Vite',
    ];

    /** A documented quirk: a manager implements a factory contract but forwards undeclared calls to another contract. */
    private const MANAGER_FORWARDS = [
        'illuminate\contracts\auth\factory' => 'Illuminate\Contracts\Auth\Guard',
    ];

    /** @var Edge[] */
    public array $edges = [];

    /** @var UnresolvedRow[] */
    public array $unresolved = [];

    /** @var GraphNode[] keyed by key, for classes referenced but not found in the index */
    public array $extraNodes = [];

    /** @var string[] */
    private array $classStack = [];

    private ?string $method = null;

    /** @var Node[] the nodes from the root down to the one being visited, to tell how a check is used (guard, branch or value) */
    private array $stack = [];

    /** @var array<string, array{0:?string,1:string,2:float}> */
    private array $scope = [];

    /** How many return chains returnOfFoundMethod() is walking at once, so one that leads back to itself ends. */
    private int $viaDepth = 0;

    /** @var array<int, array{only: string[], except: string[]}> a closure given to `$this->middleware()` (by object id) => the methods it applies to */
    private array $middlewareClosures = [];

    /** @var array<int, string> spl_object_id of a closure given to `Model::created()` and the like => the model or trait its first parameter is */
    private array $hookClosures = [];

    /**
     * Columns given to a model before it is saved, per receiver as written (`$order`, `$this`):
     * `$order->status = ...`, `$order->fill([...])`, `$order->forceFill([...])`,
     * `$order->setAttribute('status', ...)`. A `save()` or `update()` on that receiver takes them.
     *
     * @var array<string, string[]>
     */
    private array $pendingColumns = [];

    /**
     * For each closure being read, the pending columns of its parameters' names from outside it:
     * what a closure gets as a parameter starts clean inside it, and what is set on it there does
     * not leave it.
     *
     * @var list<array<string, string[]>>
     */
    private array $closureColumns = [];

    /** The writes that take a `fill()` chained right before them (`$order->fill([...])->save()`). */
    private const FILL_TAKERS = ['save', 'savequietly', 'saveorfail', 'push', 'update', 'updatequietly', 'updateorfail'];

    private ?string $namespace = null;

    /** @var array<string,string> */
    private array $uses = [];

    private readonly PrettyPrinter $printer;

    /** @param array<string,string> $routeKeysByName route name => "route:METHOD /uri", from RouteExtractor */
    public function __construct(
        private readonly SymbolIndex $index,
        private readonly string $file,
        private readonly array $routeKeysByName = [],
        private readonly AccessCheckDetector $access = new AccessCheckDetector,
        private readonly AuthUsers $authUsers = new AuthUsers(null, [], 0.0),
    ) {
        $this->printer = new PrettyPrinter;
        // The detector is shared by every file of a build: this file's lookup replaces the last one's.
        $this->access->useConstants($this->classConstant(...), null);
    }

    public function enterNode(Node $node): null
    {
        $this->stack[] = $node;
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = $node->name?->toString();
            $this->uses = [];
        }
        if ($node instanceof Node\Stmt\Use_ && $node->type === Node\Stmt\Use_::TYPE_NORMAL) {
            foreach ($node->uses as $use) {
                $this->uses[$use->getAlias()->toString()] = $use->name->toString();
            }
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            $fqcn = isset($node->namespacedName)
                ? $node->namespacedName->toString()
                : 'anonymous@'.$this->file.':'.$node->getStartLine();
            $this->classStack[] = $fqcn;
            $this->access->useConstants($this->classConstant(...), $fqcn);
            $this->emitTableMapping($fqcn, $node->getStartLine());
        }
        if ($node instanceof Node\Stmt\ClassMethod) {
            $this->method = $node->name->toString();
            $this->scope = [];
            $this->pendingColumns = [];
            $this->bindParams($node->params);
        }
        $this->collectPendingColumns($node);
        if (($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction)) {
            $this->isolateParamColumns($node->params);
            $this->bindParams($node->params);
            // A model hook is called with the model: `static::created(function ($order) {...})`.
            $hooked = $this->hookClosures[spl_object_id($node)] ?? null;
            $first = $node->params[0] ?? null;
            if ($hooked !== null && $first !== null && $first->type === null && $first->var instanceof Node\Expr\Variable && is_string($first->var->name)) {
                $this->scope[$first->var->name] = [$hooked, 'param', 1.0];
            }
            // A closure middleware is called with the request, typed or not.
            $first = $node->params[0] ?? null;
            if ($first !== null && $first->type === null && $first->var instanceof Node\Expr\Variable && is_string($first->var->name)
                && isset($this->middlewareClosures[spl_object_id($node)])) {
                $this->scope[$first->var->name] = ['Illuminate\Http\Request', 'param', 1.0];
            }
        }
        if ($node instanceof Node\Stmt\Foreach_ && $node->valueVar instanceof Node\Expr\Variable && is_string($node->valueVar->name)) {
            [$type] = $this->typeOf($node->expr);
            if ($type !== null && str_starts_with($type, 'builder<')) {
                $this->scope[$node->valueVar->name] = [substr($type, 8, -1), 'eloquent', 0.7];
            } elseif ($type !== null && str_starts_with($type, 'collection<')) {
                $this->scope[$node->valueVar->name] = [substr($type, 11, -1), 'eloquent', 0.7];
            }
        }
        if ($node instanceof Node\Stmt\Catch_ && $node->var instanceof Node\Expr\Variable && is_string($node->var->name)) {
            foreach ($node->types as $type) {
                $resolved = $this->resolveClassName($type->toString());
                if ($resolved !== null) {
                    $this->scope[$node->var->name] = [$resolved, 'catch', 1.0];
                    break;
                }
            }
        }
        if ($node instanceof Node\Stmt\Expression) {
            $doc = $node->getDocComment()?->getText();
            if ($doc !== null && preg_match('/@var\s+([^\s]+)\s+\$(\w+)/', $doc, $match)) {
                $type = TypeExpr::fromDoc($match[1], $this->namespace, $this->uses, $this->templatesInScope());
                if ($type !== null) {
                    $this->scope[$match[2]] = [$this->selfish($type), 'docblock', 0.7];
                }
            }
        }
        if ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\Variable && is_string($node->var->name)) {
            [$type, $resolution, $confidence] = $this->typeOf($node->expr);
            $this->scope[$node->var->name] = $type !== null
                ? [$type, $resolution === 'new' ? 'local_new' : 'local_assign', min($confidence, $resolution === 'new' ? 1.0 : 0.8)]
                : [null, 'unknown_assign', 0.0];
        }

        if (Calls::makesClosure($node)) {
            $this->visitClosureCall($node);

            return null;
        }
        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            $this->visitMemberCall($node);
            $this->detectRedirectRoute($node);
            $this->detectConnectionTable($node);
        } elseif ($node instanceof Node\Expr\StaticCall) {
            $this->detectRedirectRoute($node);
            $this->visitStaticCall($node);
            $this->detectTableSideEffect($node);
            $this->detectDispatch($node);
            $this->detectObserver($node);
            $this->detectModelHook($node);
            $this->detectEventListen($node);
        } elseif ($node instanceof Node\Expr\New_) {
            $this->visitNew($node);
        } elseif ($node instanceof Node\Expr\FuncCall && $this->isContainerResolve($node)) {
            $this->visitContainerResolve($node);
        }
        if ($node instanceof Node\Expr\FuncCall) {
            $this->detectRenderOrRouteLink($node);
            $this->detectEventDispatch($node);
        }
        if (($node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier
            && strtolower($node->name->toString()) === 'make') {
            $this->detectViewMake($node);
        }
        $this->detectAccessChecks($node);

        return null;
    }

    public function leaveNode(Node $node): null
    {
        array_pop($this->stack);
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classStack);
            $this->access->useConstants($this->classConstant(...), $this->currentClass());
        }
        if ($node instanceof Node\Stmt\ClassMethod) {
            $this->method = null;
            $this->scope = [];
        }
        if (($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) && $this->closureColumns !== []) {
            // What was set inside on a parameter stays there; what was pending outside under the same name comes back.
            $outside = array_pop($this->closureColumns);
            foreach ($node->params as $param) {
                if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $this->forgetColumnsOf('$'.$param->var->name);
                }
            }
            $this->pendingColumns = [...$this->pendingColumns, ...$outside];
        }

        return null;
    }

    /**
     * Sets aside the pending columns of a closure's parameter names (`$e`, `$e->items`) while it is read.
     *
     * @param  Node\Param[]  $params
     */
    private function isolateParamColumns(array $params): void
    {
        $outside = [];
        foreach ($params as $param) {
            if ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $outside = [...$outside, ...$this->forgetColumnsOf('$'.$param->var->name)];
            }
        }
        $this->closureColumns[] = $outside;
    }

    /**
     * Drops the pending columns of a variable and of what hangs from it (`$e`, `$e->items`).
     *
     * @return array<string, string[]> what was dropped, by receiver
     */
    private function forgetColumnsOf(string $variable): array
    {
        $dropped = [];
        foreach ($this->pendingColumns as $receiver => $columns) {
            if ($receiver === $variable || str_starts_with($receiver, $variable.'->') || str_starts_with($receiver, $variable.'?->')) {
                $dropped[$receiver] = $columns;
                unset($this->pendingColumns[$receiver]);
            }
        }

        return $dropped;
    }

    /**
     * The template names in scope where the visitor is: those of the innermost class and of the
     * methods, functions and closures inside it that enclose this point.
     *
     * @return list<string>
     */
    private function templatesInScope(): array
    {
        $templates = [];
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            $node = $this->stack[$i];
            if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                array_push($templates, ...TypeExpr::templateNames($node->getDocComment()?->getText()));
            }
            if ($node instanceof Node\Stmt\ClassLike) {
                break;
            }
        }

        return $templates;
    }

    /** @param Node\Param[] $params */
    private function bindParams(array $params): void
    {
        [$owner] = [$this->currentClass()];
        $methodInfo = ($this->method !== null && $owner !== null)
            ? $this->index->get($owner)?->methods[strtolower($this->method)] ?? null
            : null;
        foreach ($params as $param) {
            if (! ($param->var instanceof Node\Expr\Variable && is_string($param->var->name))) {
                continue;
            }
            $type = TypeExpr::fromNode($param->type) ?? ($methodInfo['params'][$param->var->name] ?? null);
            $this->scope[$param->var->name] = $type !== null
                ? [$this->selfish($type), 'param', 1.0]
                : [null, 'untyped_param', 0.0];
        }
    }

    /**
     * A class constant used as an ability, looked up in the symbol index: the class as written
     * (`self`, `static` and `parent` taken from $context, the class the expression is in), then its
     * traits, parent and interfaces, the way PHP inherits a constant. Only project classes keep their
     * constants (ClassMeta::$constants), so a vendor's is not found and the check stays dynamic.
     *
     * @return array{0: ?array{class: string, source: string}, 1: string[]} what was found, and every class looked at
     */
    private function classConstant(string $class, string $name, ?string $context): array
    {
        $start = match (strtolower($class)) {
            'self', 'static' => $context,
            'parent' => $context === null ? null : $this->index->get($context)?->parent,
            default => $class,
        };
        $consulted = [];

        return [$this->findConstant($start, $name, $consulted), $consulted];
    }

    /**
     * @param  string[]  $consulted
     * @return array{class: string, source: string}|null
     */
    private function findConstant(?string $class, string $name, array &$consulted, int $depth = 0): ?array
    {
        if ($class === null || $depth > 15) {
            return null;
        }
        $consulted[] = $class;
        $meta = $this->index->get($class);
        if ($meta === null) {
            return null;
        }
        if (isset($meta->constants[$name])) {
            return ['class' => $meta->fqcn, 'source' => $meta->constants[$name]];
        }
        foreach ([...$meta->traits, ...($meta->parent !== null ? [$meta->parent] : []), ...$meta->interfaces] as $ancestor) {
            $found = $this->findConstant($ancestor, $name, $consulted, $depth + 1);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function currentClass(): ?string
    {
        return $this->classStack === [] ? null : end($this->classStack);
    }

    private function selfish(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $lower = strtolower($type);
        if ($lower === 'self' || $lower === 'static') {
            return $this->currentClass();
        }
        if ($lower === 'parent') {
            return $this->index->get($this->currentClass())?->parent;
        }

        return $type;
    }

    private function resolveClassName(string $name): ?string
    {
        $resolved = $this->selfish($name);
        if ($resolved !== null && ! str_contains($resolved, '\\') && ! $this->index->has($resolved)) {
            $alias = self::DEFAULT_FACADE_ALIASES[strtolower($resolved)] ?? null;
            if ($alias !== null) {
                return $alias;
            }
        }

        return $resolved;
    }

    private function isContainerResolve(Node\Expr\FuncCall $node): bool
    {
        return $node->name instanceof Node\Name
            && in_array(strtolower($node->name->toString()), ['app', 'resolve'], true)
            && isset($node->args[0]) && $node->args[0] instanceof Node\Arg
            && $node->args[0]->value instanceof Node\Expr\ClassConstFetch
            && $node->args[0]->value->class instanceof Node\Name;
    }

    /**
     * `$this->present(...)` and `Order::create(...)` make a Closure out of a method. The method is
     * referenced, and that is the edge `callers` and `impact` follow, marked `callable` because
     * nothing is called yet: the call's own effects (a redirect, a check, a write, a dispatch) are
     * not read, since they only happen if the Closure is called, somewhere this code does not say.
     */
    private function visitClosureCall(Node $node): void
    {
        $before = count($this->edges);
        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            $this->visitMemberCall($node);
        } elseif ($node instanceof Node\Expr\StaticCall) {
            $this->visitStaticCall($node);
        }
        for ($i = $before, $n = count($this->edges); $i < $n; $i++) {
            $edge = $this->edges[$i];
            if ($edge->type === EdgeType::Calls) {
                $this->edges[$i] = new Edge($edge->type, $edge->fromKey, $edge->toKey, $edge->file, $edge->line, $edge->resolution, $edge->confidence, [...$edge->meta, 'callable' => true], $edge->dependsOn);
            }
        }
    }

    private function visitMemberCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): void
    {
        $member = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        $direct = $node->var instanceof Node\Expr\Variable && $node->var->name === 'this';
        $this->index->startTracking();
        [$type, $resolution, $confidence] = $this->typeOf($node->var);
        $reads = $this->index->stopTracking();
        $this->record(EdgeType::Calls, $member, $type, $resolution, $confidence, $node->getStartLine(), $direct, $this->reason($node->var, $type), $node, $reads);
        if ($member !== null) {
            $this->detectScheduledCommand($node, $member, $type);
            $this->bindByRef($node, $type, $member);
        }
    }

    private function visitStaticCall(Node\Expr\StaticCall $node): void
    {
        $member = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
        if (! $node->class instanceof Node\Name) {
            $this->record(EdgeType::Calls, $member, null, 'unresolved', 0.0, $node->getStartLine(), false, 'dynamic_class', $node);

            return;
        }
        $special = in_array(strtolower($node->class->toString()), ['self', 'static', 'parent'], true);
        $this->index->startTracking();
        $class = $this->resolveClassName($node->class->toString());
        $reads = $this->index->stopTracking();
        $this->record(EdgeType::Calls, $member, $class, $special ? strtolower($node->class->toString()) : 'static', 1.0, $node->getStartLine(), false, null, $node, $reads);
        if ($member !== null) {
            $this->detectScheduledCommand($node, $member, $class);
            $this->bindByRef($node, $class, $member);
        }
    }

    /**
     * A variable passed to a parameter taken by reference holds, after the call, what the parameter
     * declares: `$this->addItem($request, ...)` with `?Request &$request` makes `$request` a Request
     * however it started (often `null`).
     */
    private function bindByRef(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, ?string $class, string $member): void
    {
        $found = $class !== null ? $this->index->findMethod($class, $member) : null;
        $byRef = $found[1]['by_ref'] ?? [];
        if ($byRef === [] || $node->isFirstClassCallable()) {
            return;
        }
        $names = array_keys($found[1]['params']);
        foreach ($node->getArgs() as $i => $arg) {
            $param = $arg->name !== null ? $arg->name->toString() : ($names[$i] ?? null);
            if ($param === null || ! in_array($param, $byRef, true) || ! ($arg->value instanceof Node\Expr\Variable && is_string($arg->value->name))) {
                continue;
            }
            $type = $found[1]['params'][$param] ?? null;
            if ($type !== null && in_array(strtolower($type), ['self', 'static'], true)) {
                $type = $found[0];
            }
            if ($type !== null) {
                $this->scope[$arg->value->name] = [$type, 'local_assign', 0.8];
            }
        }
    }

    private function visitNew(Node\Expr\New_ $node): void
    {
        if ($node->class instanceof Node\Name) {
            $this->index->startTracking();
            $class = $this->resolveClassName($node->class->toString());
            $reads = $this->index->stopTracking();
            $this->record(EdgeType::Instantiates, null, $class, 'new', 1.0, $node->getStartLine(), false, null, $node, $reads);
        } elseif (! $node->class instanceof Node\Stmt\Class_) {
            $this->record(EdgeType::Instantiates, null, null, 'unresolved', 0.0, $node->getStartLine(), false, 'dynamic_class', $node);
        }
    }

    private function visitContainerResolve(Node\Expr\FuncCall $node): void
    {
        /** @var Node\Expr\ClassConstFetch $target */
        $target = $node->args[0]->value;
        /** @var Node\Name $class */
        $class = $target->class;
        $this->index->startTracking();
        $resolved = $this->resolveClassName($class->toString());
        $reads = $this->index->stopTracking();
        $this->record(EdgeType::Resolves, null, $resolved, 'container', 1.0, $node->getStartLine(), false, null, $node, $reads);
    }

    /**
     * Each step reads a part of the expression, so it always ends; the cap only stops a pathological
     * nesting. A query chain takes one step per call (`Order::where()->...->lockForUpdate()->get()`),
     * and real ones run past ten calls, so the cap is far above that.
     *
     * @return array{0:?string,1:string,2:float}
     */
    private function typeOf(Node\Expr $expr, int $depth = 0): array
    {
        if ($depth > self::MAX_TYPE_STEPS) {
            return [null, 'unresolved', 0.0];
        }
        if (Calls::makesClosure($expr)) {
            // `$this->newOrder(...)` is a Closure, not what the method returns.
            return [null, 'unresolved', 0.0];
        }
        if ($expr instanceof Node\Expr\Variable) {
            if ($expr->name === 'this') {
                return [$this->currentClass(), 'this', 1.0];
            }

            return is_string($expr->name) ? ($this->scope[$expr->name] ?? [null, 'unresolved', 0.0]) : [null, 'unresolved', 0.0];
        }
        if ($expr instanceof Node\Expr\PropertyFetch || $expr instanceof Node\Expr\NullsafePropertyFetch) {
            return $this->typeOfPropertyFetch($expr, $depth);
        }
        if ($expr instanceof Node\Expr\New_) {
            return $expr->class instanceof Node\Name ? [$this->resolveClassName($expr->class->toString()), 'new', 1.0] : [null, 'unresolved', 0.0];
        }
        if ($expr instanceof Node\Expr\StaticCall) {
            if (! ($expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier)) {
                return [null, 'unresolved', 0.0];
            }

            $class = $this->resolveClassName($expr->class->toString());
            $result = $this->returnOf($class, $expr->name->toString(), 1.0, true);

            return ($class !== null ? $this->authUser($expr, $class, 1.0, $result) : null) ?? $result;
        }
        if ($expr instanceof Node\Expr\MethodCall || $expr instanceof Node\Expr\NullsafeMethodCall) {
            if (! $expr->name instanceof Node\Identifier) {
                return [null, 'unresolved', 0.0];
            }
            [$receiverType, , $receiverConf] = $this->typeOf($expr->var, $depth + 1);
            if ($receiverType === null) {
                return [null, 'unresolved', 0.0];
            }
            $result = $this->returnOf($receiverType, $expr->name->toString(), $receiverConf, false);

            return $this->authUser($expr, $receiverType, $receiverConf, $result) ?? $result;
        }
        if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name) {
            return $this->typeOfFuncCall($expr, $depth);
        }
        if ($expr instanceof Node\Expr\Ternary) {
            $branch = $this->typeOf($expr->if ?? $expr->cond, $depth + 1);

            return $branch[0] !== null ? $branch : $this->typeOf($expr->else, $depth + 1);
        }
        if ($expr instanceof Node\Expr\BinaryOp\Coalesce) {
            $left = $this->typeOf($expr->left, $depth + 1);

            return $left[0] !== null ? $left : $this->typeOf($expr->right, $depth + 1);
        }
        if ($expr instanceof Node\Expr\Assign) {
            return $this->typeOf($expr->expr, $depth + 1);
        }
        if ($expr instanceof Node\Expr\Cast\Object_) {
            return ['stdClass', 'cast', 1.0];
        }
        if ($expr instanceof Node\Expr\Clone_) {
            return $this->typeOf($expr->expr, $depth + 1);
        }

        return [null, 'unresolved', 0.0];
    }

    /** @return array{0:?string,1:string,2:float} */
    private function typeOfPropertyFetch(Node\Expr\PropertyFetch|Node\Expr\NullsafePropertyFetch $expr, int $depth): array
    {
        if (! $expr->name instanceof Node\Identifier) {
            return [null, 'unresolved', 0.0];
        }
        [$ownerType, , $ownerConf] = $this->typeOf($expr->var, $depth + 1);
        if ($ownerType === null) {
            return [null, 'unresolved', 0.0];
        }
        $prop = $this->index->findProp($ownerType, $expr->name->toString());
        if ($prop === null || $prop['type'] === null) {
            // Model relation accessed as property ($order->items): Eloquent's __get resolves this
            // to the related model or a collection of them, never to the Relation object itself.
            if ($this->index->isModel($ownerType)) {
                $method = $this->index->findMethod($ownerType, $expr->name->toString());
                if ($method !== null && $method[1]['return'] !== null && str_starts_with($method[1]['return'], 'relation<')) {
                    [$kind, , $target] = self::parseRelationMarker($method[1]['return']);

                    return [$kind === 'many' ? 'collection<'.$target.'>' : $target, 'eloquent', min(0.7, $ownerConf)];
                }
            }

            return [null, 'unresolved', 0.0];
        }
        $confidence = match ($prop['source']) {
            'typed_property', 'promoted_property', 'cast' => 1.0,
            'constructor_assignment' => 0.8,
            'docblock' => 0.7,
            default => 0.0,
        };

        return [$this->selfish($prop['type']), $prop['source'], min($confidence, $ownerConf)];
    }

    private const AUTHENTICATABLE = 'illuminate\contracts\auth\authenticatable';

    /**
     * `auth()->user()`, `Auth::user()`, `$request->user()`: the framework returns the logged-in user
     * as the `Authenticatable` contract (a guard) or untyped (the request), and the app calls its own
     * user model's methods on it. Typed as the user model of the guard the code names (none: the
     * default one), from AuthUsers, at its confidence. Null when it does not apply: another method,
     * a guard named by a variable or unknown, or no user model.
     *
     * @param  array{0:?string,1:string,2:float}  $result  what the call resolves to without this
     * @return array{0:?string,1:string,2:float}|null
     */
    private function authUser(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $expr, string $receiverType, float $receiverConfidence, array $result): ?array
    {
        if (! $expr->name instanceof Node\Identifier || strtolower($expr->name->toString()) !== 'user'
            || ($this->authUsers->default === null && $this->authUsers->guards === [])) {
            return null;
        }
        if ($result[0] === null) {
            $found = $this->index->findMethod($receiverType, 'user');
            if ($found === null || strtolower($found[0]) !== 'illuminate\http\request') {
                return null;
            }
        } elseif (strtolower(ltrim($result[0], '\\')) !== self::AUTHENTICATABLE) {
            return null;
        }
        $guard = $this->guardNamed($expr);
        $model = $guard === false ? null : $this->authUsers->modelFor($guard);
        if ($model === null || $this->index->get($model) === null) {
            return null;
        }

        return [$model, 'auth_user', min($receiverConfidence, $this->authUsers->confidence)];
    }

    /**
     * The guard a `user()` call names: `$request->user('admin')`, `auth('admin')->user()`,
     * `Auth::guard('admin')->user()`. Null when it names none (the default guard), false when it is
     * not a literal.
     */
    private function guardNamed(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $userCall): string|false|null
    {
        $literal = static function (Node\Arg $arg): string|false {
            return $arg->value instanceof Node\Scalar\String_ ? $arg->value->value : false;
        };
        $first = Calls::args($userCall)[0] ?? null;
        if ($first !== null) {
            return $literal($first);
        }
        $receiver = $userCall instanceof Node\Expr\StaticCall ? null : $userCall->var;
        $named = match (true) {
            $receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name => strtolower($receiver->name->toString()) === 'auth',
            ($receiver instanceof Node\Expr\MethodCall || $receiver instanceof Node\Expr\NullsafeMethodCall || $receiver instanceof Node\Expr\StaticCall)
                && $receiver->name instanceof Node\Identifier => strtolower($receiver->name->toString()) === 'guard',
            default => false,
        };
        $guard = $named && $receiver instanceof Node\Expr\CallLike ? (Calls::args($receiver)[0] ?? null) : null;

        return $guard !== null ? $literal($guard) : null;
    }

    /** @return array{0:?string,1:string,2:float} */
    private function typeOfFuncCall(Node\Expr\FuncCall $expr, int $depth): array
    {
        /** @var Node\Name $name */
        $name = $expr->name;
        $function = strtolower($name->toString());
        if (in_array($function, ['app', 'resolve'], true)) {
            if (isset($expr->args[0]) && $expr->args[0] instanceof Node\Arg
                && $expr->args[0]->value instanceof Node\Expr\ClassConstFetch
                && $expr->args[0]->value->class instanceof Node\Name) {
                return [$this->resolveClassName($expr->args[0]->value->class->toString()), 'container', 1.0];
            }
            if (! isset($expr->args[0])) {
                return ['Illuminate\Foundation\Application', 'container', 1.0];
            }

            return [null, 'unresolved', 0.0];
        }
        $return = $this->index->functionReturn($function);

        return $return !== null ? [$return, 'return_type', 0.8] : [null, 'unresolved', 0.0];
    }

    /**
     * Return type of $cls::$m or $cls->$m, with Eloquent, relation and facade rules.
     *
     * @return array{0:?string,1:string,2:float}
     */
    private function returnOf(?string $cls, string $member, float $inConfidence, bool $static): array
    {
        if ($cls === null) {
            return [null, 'unresolved', 0.0];
        }

        // A call through an interface resolves to the booted container's own binding when there is
        // one (confidence 1.0, it is not a guess); otherwise, if the project has exactly one
        // implementation, that (confidence 0.6) - SPEC.md 4.1 rule 4, in that preference order. This
        // applies even when the interface itself declares the member, since a graph edge naming the
        // concrete class is more useful than one naming the contract everyone shares. Applied here,
        // around every resolution path below, rather than duplicated in each one.
        $interfaceOverride = null;
        $interfaceResolutionKind = 'interface';
        if ($this->index->isInterface($cls)) {
            $bound = $this->index->binding($cls);
            if ($bound !== null) {
                $cls = $bound;
                $interfaceOverride = min($inConfidence, 1.0);
                $interfaceResolutionKind = 'container';
            } else {
                $implementation = $this->index->singleImplementation($cls);
                if ($implementation !== null) {
                    $cls = $implementation;
                    $interfaceOverride = min($inConfidence, 0.6);
                }
            }
        }

        $result = $this->resolveMember($cls, $member, $inConfidence, $static);
        if ($interfaceOverride !== null && $result[0] !== null) {
            return [$result[0], $interfaceResolutionKind, min($result[2], $interfaceOverride)];
        }

        return $result;
    }

    /** @return array{0:?string,1:string,2:float} */
    private function resolveMember(string $cls, string $member, float $inConfidence, bool $static): array
    {
        $lower = strtolower($member);

        // Eloquent relation methods forward undeclared calls to the related model's builder
        // (Illuminate's ForwardsCalls trait), except for a short list of relation-only mutators.
        if (str_starts_with($cls, 'relation<')) {
            [, , $target] = self::parseRelationMarker($cls);
            if (in_array($lower, self::RELATION_MUTATORS, true)) {
                return [null, 'scalar', 0.0];
            }
            $cls = 'builder<'.$target.'>';
        }

        if (str_starts_with($cls, 'builder<')) {
            return $this->returnOfBuilder(substr($cls, 8, -1), $lower, $inConfidence);
        }
        if (str_starts_with($cls, 'collection<')) {
            return $this->returnOfCollection(substr($cls, 11, -1), $lower, $inConfidence);
        }

        $found = $this->index->findMethod($cls, $member);
        if ($found !== null) {
            return $this->returnOfFoundMethod($cls, $found, $lower, $inConfidence);
        }
        if ($this->index->isModel($cls)) {
            return $this->returnOfModelForward($cls, $lower, $inConfidence);
        }

        $class = $this->index->get($cls);
        if ($class !== null && $static && isset($class->facadeMethods[$lower])) {
            return [$this->selfish($class->facadeMethods[$lower]), 'facade', min($inConfidence, 0.8)];
        }
        // PHP's Throwable interface guarantees these methods on any caught exception, indexed or not.
        if (! $static && in_array($lower, self::THROWABLE_SCALARS, true)) {
            return [null, 'scalar', 0.0];
        }
        if (! $static && $lower === 'getprevious') {
            return ['Throwable', 'throwable', min($inConfidence, 1.0)];
        }
        $forward = self::MANAGER_FORWARDS[strtolower($cls)] ?? null;
        if ($forward !== null) {
            $result = $this->returnOf($forward, $member, $inConfidence, $static);
            if ($result[0] !== null || $result[1] === 'scalar') {
                return [$result[0], $result[1], min($result[2], 0.8)];
            }
        }
        if ($class !== null && ! $class->project) {
            return [null, 'external_unknown', 0.0];
        }

        return [null, 'unresolved', 0.0];
    }

    /**
     * What an untyped method returns when its body returns a chain of calls on the object
     * (DeclarationVisitor::returnVia): the chain read on the receiver, call by call, with the same
     * rules as any other call. `itemsActivos()` returning `$this->items()->whereNull('x')`, on an
     * order, is the builder of its items.
     *
     * @param  list<string>  $via
     * @return array{0:?string,1:string,2:float}
     */
    private function returnOfVia(string $cls, array $via, float $inConfidence): array
    {
        if ($this->viaDepth >= 8) {
            return [null, 'unresolved', 0.0];
        }
        $this->viaDepth++;
        try {
            $result = [$cls, 'this', $inConfidence];
            foreach ($via as $member) {
                $result = $this->returnOf($result[0], $member, $result[2], false);
                if ($result[0] === null) {
                    return [null, 'unresolved', 0.0];
                }
            }

            return $result;
        } finally {
            $this->viaDepth--;
        }
    }

    /** @return array{0:?string,1:string,2:float} */
    private function returnOfBuilder(string $model, string $member, float $inConfidence): array
    {
        if (in_array($member, ['first', 'firstorfail', 'find', 'findorfail', 'create', 'firstorcreate', 'updateorcreate', 'firstornew', 'make', 'sole', 'forcecreate', 'firstwhere'], true)) {
            return [$model, 'eloquent', min($inConfidence, 0.7)];
        }
        if (in_array($member, ['get', 'all', 'cursor', 'lazy'], true)) {
            return ['collection<'.$model.'>', 'eloquent', min($inConfidence, 0.7)];
        }
        if (in_array($member, ['paginate', 'simplepaginate', 'cursorpaginate'], true)) {
            return ['Illuminate\Contracts\Pagination\LengthAwarePaginator', 'eloquent', min($inConfidence, 0.7)];
        }
        if (in_array($member, ['count', 'sum', 'max', 'min', 'avg', 'exists', 'doesntexist', 'value', 'tosql', 'update', 'delete', 'insert', 'pluck', 'chunk', 'each'], true)) {
            return [null, 'scalar', 0.0];
        }

        return ['builder<'.$model.'>', 'eloquent', min($inConfidence, 0.7)];
    }

    /** @return array{0:?string,1:string,2:float} */
    private function returnOfCollection(string $model, string $member, float $inConfidence): array
    {
        if (in_array($member, ['first', 'last', 'firstwhere', 'pop', 'shift', 'find', 'sole', 'firstorfail', 'random'], true)) {
            return [$model, 'eloquent', min($inConfidence, 0.7)];
        }
        if (in_array($member, ['filter', 'where', 'wherein', 'sortby', 'sortbydesc', 'reject', 'unique', 'values', 'take', 'skip', 'each', 'load', 'reverse', 'whereinstanceof', 'wherenotnull', 'slice', 'merge'], true)) {
            return ['collection<'.$model.'>', 'eloquent', min($inConfidence, 0.7)];
        }

        return ['Illuminate\Support\Collection', 'eloquent', min($inConfidence, 0.7)];
    }

    /**
     * @param  array{0:string,1:array{name:string,return:?string,static:bool,params:array<string,?string>,return_via?:list<string>,by_ref?:list<string>}}  $found
     * @return array{0:?string,1:string,2:float}
     */
    private function returnOfFoundMethod(string $cls, array $found, string $member, float $inConfidence): array
    {
        [$owner, $methodInfo] = $found;
        $return = $methodInfo['return'];
        if ($return === null && isset($methodInfo['return_via'])) {
            return $this->returnOfVia($cls, $methodInfo['return_via'], $inConfidence);
        }
        if ($return === null) {
            return $this->index->isModel($cls) && str_starts_with($member, 'scope')
                ? ['builder<'.$cls.'>', 'eloquent', min($inConfidence, 0.7)]
                : [null, 'unresolved', 0.0];
        }
        // The method's own return is our relation<kind,Target> marker (SPEC.md 4.1 rule 11): calling
        // it, or using it as the receiver of a further call, is Eloquent-family confidence, not a
        // plain declared-return-type hop - it still needs unwrapping wherever it is used next.
        if (str_starts_with($return, 'relation<')) {
            return [$return, 'eloquent', min($inConfidence, 0.7)];
        }
        $lower = strtolower($return);
        if (in_array($lower, ['static', 'self', '$this'], true)) {
            $return = $cls;
        } elseif ($lower === 'parent') {
            $return = $this->index->get($owner)?->parent;
        }
        if ($return !== null && $this->index->isModel($cls)
            && in_array(strtolower($return), ['illuminate\database\eloquent\builder', 'illuminate\database\eloquent\relations\relation'], true)) {
            return ['builder<'.$cls.'>', 'eloquent', min($inConfidence, 0.7)];
        }

        return [$return, 'return_type', min($inConfidence, 0.8)];
    }

    /** @return array{0:?string,1:string,2:float} */
    private function returnOfModelForward(string $cls, string $member, float $inConfidence): array
    {
        if (in_array($member, ['first', 'find', 'findorfail', 'firstorfail', 'create', 'firstorcreate', 'updateorcreate', 'make', 'fresh', 'refresh', 'load', 'loadmissing', 'replicate', 'setrelation', 'fill', 'forcefill', 'newinstance', 'findornew', 'firstornew'], true)) {
            return [$cls, 'eloquent', min($inConfidence, 0.7)];
        }
        if (in_array($member, ['get', 'all', 'paginate', 'pluck', 'count', 'sum', 'exists', 'save', 'delete', 'update', 'tojson', 'toarray', 'getkey', 'getattribute', 'setattribute', 'increment', 'decrement', 'touch', 'push', 'saveorfail', 'forcedelete', 'restore', 'trashed'], true)) {
            return [null, 'scalar', 0.0];
        }

        return ['builder<'.$cls.'>', 'eloquent', min($inConfidence, 0.7)];
    }

    private function reason(Node\Expr $receiver, ?string $type): ?string
    {
        if ($type !== null) {
            return null;
        }
        if ($receiver instanceof Node\Expr\Variable) {
            if (! is_string($receiver->name)) {
                return 'dynamic_variable';
            }
            $scope = $this->scope[$receiver->name] ?? null;

            return $scope === null ? 'unknown_variable' : ($scope[1] === 'untyped_param' ? 'untyped_param' : 'untyped_local');
        }
        if ($receiver instanceof Node\Expr\PropertyFetch || $receiver instanceof Node\Expr\NullsafePropertyFetch) {
            return ($receiver->var instanceof Node\Expr\Variable && $receiver->var->name === 'this') ? 'untyped_property' : 'property_chain';
        }
        if ($receiver instanceof Node\Expr\MethodCall || $receiver instanceof Node\Expr\NullsafeMethodCall) {
            return 'chain_unknown_return';
        }
        if ($receiver instanceof Node\Expr\StaticCall) {
            return 'static_unknown_return';
        }
        if ($receiver instanceof Node\Expr\FuncCall) {
            return 'function_unknown_return';
        }
        if ($receiver instanceof Node\Expr\ArrayDimFetch) {
            return 'array_element';
        }

        return 'other:'.$receiver->getType();
    }

    /** @param string[] $reads symbols already consulted by the caller while computing $type */
    private function record(
        EdgeType $edgeType,
        ?string $member,
        ?string $type,
        string $resolutionKind,
        float $confidence,
        int $line,
        bool $direct,
        ?string $reason,
        Node\Expr $receiver,
        array $reads = [],
    ): void {
        if ($type === null) {
            if (! $direct) {
                $this->unresolved[] = new UnresolvedRow(
                    $this->file,
                    $line,
                    $edgeType->value,
                    $this->printer->prettyPrintExpr($receiver),
                    null,
                    $member,
                    dependsOn: array_values(array_unique($reads)),
                );
            }

            return;
        }

        $base = $type;
        $on = null;
        if (str_starts_with($type, 'builder<') || str_starts_with($type, 'collection<')) {
            // A write on a query builder or a collection is not a write on one model: say so.
            $on = substr($type, 0, (int) strpos($type, '<'));
            $base = substr($type, strpos($type, '<') + 1, -1);
        } elseif (str_starts_with($type, 'relation<')) {
            // `$order->items()->create()` writes an item of the order, through the relation.
            [, $relationType, $base] = self::parseRelationMarker($type);
            $on = 'relation:'.$relationType;
        }

        $this->index->startTracking();

        // Same substitution as resolveMember(), applied here too: this path records the edge for
        // the call itself (visitMemberCall/visitStaticCall/visitNew/visitContainerResolve pass
        // straight through typeOf() without going through returnOf()), so an interface-typed
        // receiver needs its own check, not just the one further chaining goes through.
        if ($this->index->isInterface($base)) {
            $bound = $this->index->binding($base);
            if ($bound !== null) {
                $base = $bound;
                $resolutionKind = 'container';
                $confidence = min($confidence, 1.0);
            } else {
                $implementation = $this->index->singleImplementation($base);
                if ($implementation !== null) {
                    $base = $implementation;
                    $resolutionKind = 'interface';
                    $confidence = min($confidence, 0.6);
                }
            }
        }

        $targetKey = $this->targetKey($edgeType, $base, $member);
        $reads = [...$reads, ...$this->index->stopTracking()];
        if ($targetKey === null) {
            return;
        }

        $resolution = self::resolutionFromString($resolutionKind);
        $this->edges[] = new Edge(
            $edgeType,
            $this->currentTargetKey(),
            $targetKey,
            $this->file,
            $line,
            $resolution,
            $resolution !== null ? min($confidence, $resolution->baseConfidence()) : $confidence,
            [
                ...($member !== null ? ['member' => $member] : []),
                ...($edgeType === EdgeType::Calls && $this->callGate() !== null ? ['gate' => $this->callGate()] : []),
                ...($edgeType === EdgeType::Calls ? $this->middlewareScope() : []),
                ...($on !== null ? ['on' => $on] : []),
                ...($edgeType === EdgeType::Calls && $member !== null ? $this->writeMeta($member, $type, $base, $receiver) : []),
                ...$this->when(),
            ],
            array_values(array_unique($reads)),
        );
    }

    /**
     * For a write on a model (EloquentWrites::WRITES), how its receiver was typed (`via`: one model,
     * a query builder, the model class, a relation or a collection, which decides whether Eloquent
     * fires the model's events) and the columns it names (`columns`), each keyed by the member so a
     * line with two writes keeps both (Resolver merges the maps).
     *
     * @return array<string, mixed>
     */
    private function writeMeta(string $member, string $type, string $base, Node\Expr $call): array
    {
        if (! EloquentWrites::isWrite($member) || ! $this->index->isModel($base)) {
            return [];
        }
        $via = match (true) {
            str_starts_with($type, 'builder<') => EloquentWrites::VIA_BUILDER,
            str_starts_with($type, 'collection<') => EloquentWrites::VIA_COLLECTION,
            str_starts_with($type, 'relation<') => EloquentWrites::VIA_RELATION,
            $call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && strtolower($call->class->toString()) !== 'parent' => EloquentWrites::VIA_STATIC,
            default => EloquentWrites::VIA_INSTANCE,
        };
        $columns = $this->columnsOf($member, $call);
        [$pivotColumns, $pivotWhole] = $via === EloquentWrites::VIA_RELATION && EloquentWrites::isPivot($member) ? $this->pivotColumns($member, $call) : [[], true];

        return [
            'via' => [$member => $via],
            ...($columns !== [] ? ['columns' => [$member => $columns]] : []),
            ...($pivotColumns !== [] ? ['pivot_columns' => [$member => $pivotColumns]] : []),
            ...(! $pivotWhole ? ['pivot_columns_unknown' => [$member => true]] : []),
        ];
    }

    /**
     * The columns of the pivot a write through a many-to-many names besides the two keys: the keys
     * of the attributes of `attach($id, [...])` and `updateExistingPivot($id, [...])`, of the values
     * of `syncWithPivotValues($ids, [...])`, and those given per id (`sync([$id => [...]])`,
     * `attach([$id => [...]])`). Whether those are all of them: not when the ids or the attributes
     * come in a variable (which may carry attributes per id) or with a key made at run time.
     *
     * @return array{0: string[], 1: bool}
     */
    private function pivotColumns(string $member, Node\Expr $call): array
    {
        if (! $call instanceof Node\Expr\CallLike) {
            return [[], true];
        }
        $args = Calls::args($call);
        $write = strtolower($member);
        if ($write === 'detach') {
            return [[], true];
        }
        $columns = [];
        $whole = true;
        // The attributes for every id, as their own argument.
        $attributes = match ($write) {
            'attach', 'updateexistingpivot', 'syncwithpivotvalues' => $args[1] ?? null,
            default => null,
        };
        if ($attributes !== null) {
            [$keys, $all] = self::keysOf($attributes->value);
            $columns = $keys;
            $whole = $all;
        }
        // The ids, each maybe with its own attributes.
        $ids = $write === 'updateexistingpivot' ? null : ($args[0] ?? null);
        if ($ids !== null) {
            if ($ids->value instanceof Node\Expr\Array_) {
                foreach ($ids->value->items as $item) {
                    if ($item->unpack) {
                        $whole = false;
                    } elseif ($item->value instanceof Node\Expr\Array_) {
                        [$keys, $all] = self::keysOf($item->value);
                        $columns = [...$columns, ...$keys];
                        $whole = $whole && $all;
                    }
                }
            } elseif (! $ids->value instanceof Node\Scalar && $attributes === null) {
                // A variable or a call: a list of ids, or ids with attributes.
                $whole = false;
            }
        }

        return [array_values(array_unique($columns)), $whole];
    }

    /**
     * The columns a write names: the keys of the literal array it is given (`create([...])`,
     * `update([...])`, `insert([...])`, both arrays of `updateOrCreate()`), the literal column of
     * `increment('stock')` and the keys of its extra array, and for `save()` and `update()` the
     * columns given to the same receiver before it in the method (pendingColumns). A key or column
     * that is not a literal string is not known, and not listed.
     *
     * @return string[]
     */
    private function columnsOf(string $member, Node\Expr $call): array
    {
        if (! $call instanceof Node\Expr\CallLike) {
            return [];
        }
        $args = Calls::args($call);
        $keys = static fn (int $i): array => isset($args[$i]) ? self::literalKeys($args[$i]->value) : [];
        $write = strtolower($member);
        $columns = match (true) {
            in_array($write, ['increment', 'decrement', 'incrementquietly', 'decrementquietly'], true) => [
                ...(isset($args[0]) && $args[0]->value instanceof Node\Scalar\String_ ? [$args[0]->value->value] : []),
                ...$keys(2),
            ],
            in_array($write, ['incrementeach', 'decrementeach', 'incrementeachquietly', 'decrementeachquietly', 'firstorcreate', 'updateorcreate', 'createorfirst'], true) => [...$keys(0), ...$keys(1)],
            in_array($write, ['create', 'createquietly', 'forcecreate', 'forcecreatequietly', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'createmany', 'createmanyquietly', 'forcecreatemany', 'update', 'updatequietly', 'updateorfail'], true) => $keys(0),
            default => [],
        };
        if (in_array($write, self::FILL_TAKERS, true)
            && ($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall)) {
            $on = $call->var;
            // `$order->fill([...])->save()`: the fill is on the same line, read before it is visited.
            if ($on instanceof Node\Expr\MethodCall && $on->name instanceof Node\Identifier && in_array(strtolower($on->name->toString()), ['fill', 'forcefill'], true)
                && isset(Calls::args($on)[0])) {
                $columns = [...self::literalKeys(Calls::args($on)[0]->value), ...$columns];
                $on = $on->var;
            }
            $receiver = $this->printer->prettyPrintExpr($on);
            $columns = [...($this->pendingColumns[$receiver] ?? []), ...$columns];
            unset($this->pendingColumns[$receiver]);
        }

        return array_values(array_unique($columns));
    }

    /**
     * The string keys of a literal array, or of each literal array in a list of them (the rows of
     * `insert()` and `createMany()`).
     *
     * @return string[]
     */
    private static function literalKeys(Node\Expr $expr): array
    {
        if (! $expr instanceof Node\Expr\Array_) {
            return [];
        }
        $keys = [];
        foreach ($expr->items as $item) {
            if ($item->key instanceof Node\Scalar\String_) {
                $keys[] = $item->key->value;
            } elseif ($item->key === null && $item->value instanceof Node\Expr\Array_) {
                $keys = [...$keys, ...self::literalKeys($item->value)];
            }
        }

        return $keys;
    }

    /**
     * Remembers the columns given to a receiver before it is saved: a property set on it
     * (`$order->status = 'paid'`, `$this->total += $x`), its `fill([...])`, `forceFill([...])` or
     * `setAttribute('col', ...)`. A property the class declares (`$this->connection = ...`) is not a
     * column. Only a model's write takes them (writeMeta()), so what a controller sets on itself is
     * never listed.
     */
    private function collectPendingColumns(Node $node): void
    {
        if (($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp)
            && $node->var instanceof Node\Expr\PropertyFetch && $node->var->name instanceof Node\Identifier) {
            $receiver = $node->var->var;
            $column = $node->var->name->toString();
            if ($receiver instanceof Node\Expr\Variable && $receiver->name === 'this') {
                $class = $this->currentClass();
                $declared = $class !== null ? $this->index->findProp($class, $column) : null;
                if ($class === null || ! $this->index->isModel($class) || ($declared !== null && $declared['source'] !== 'cast')) {
                    return;
                }
            }
            $this->pendingColumns[$this->printer->prettyPrintExpr($receiver)][] = $column;

            return;
        }
        if (! $node instanceof Node\Expr\MethodCall || ! $node->name instanceof Node\Identifier) {
            return;
        }
        $method = strtolower($node->name->toString());
        // `$order->fill([...])->save()`: the save takes them (columnsOf()); they are not left for a later write.
        $parent = $this->stack[count($this->stack) - 2] ?? null;
        if (($parent instanceof Node\Expr\MethodCall || $parent instanceof Node\Expr\NullsafeMethodCall) && $parent->var === $node
            && $parent->name instanceof Node\Identifier && in_array(strtolower($parent->name->toString()), self::FILL_TAKERS, true)) {
            return;
        }
        $args = Calls::args($node);
        $columns = match ($method) {
            'fill', 'forcefill' => isset($args[0]) ? self::literalKeys($args[0]->value) : [],
            'setattribute' => isset($args[0]) && $args[0]->value instanceof Node\Scalar\String_ ? [$args[0]->value->value] : [],
            default => [],
        };
        if ($columns !== []) {
            $receiver = $this->printer->prettyPrintExpr($node->var);
            $this->pendingColumns[$receiver] = [...($this->pendingColumns[$receiver] ?? []), ...$columns];
        }
    }

    /**
     * A model hook: `static::created(function ($order) {...})` in a model's `boot()` or `booted()`,
     * or in a trait's `boot{Trait}()`, or `Order::created(...)` anywhere else, for any of the model
     * events (EloquentWrites::EVENTS). A `hooks` edge goes from the method the hook is written in to
     * the model or trait, with the event, and for a closure the lines it spans (`until`): what runs
     * when the event fires is the code of those lines, not the whole method. A callable
     * (`[self::class, 'stamp']`, `self::stamp(...)`) gives the edge from that method instead, and
     * runs whole. `forwards` says `static::`, `self::` or `parent::` registered it, so it holds for a
     * model that extends this one (Laravel registers it for the class being booted); a hook
     * registered on a named class holds only for that class.
     */
    private function detectModelHook(Node\Expr\StaticCall $node): void
    {
        if (! $node->name instanceof Node\Identifier || ! $node->class instanceof Node\Name) {
            return;
        }
        $event = EloquentWrites::hookEvent($node->name->toString());
        $arg = Calls::args($node)[0] ?? null;
        if ($event === null || $arg === null) {
            return;
        }
        $forwards = in_array(strtolower($node->class->toString()), ['self', 'static', 'parent'], true);
        $class = $forwards ? $this->currentClass() : $this->resolveClassName($node->class->toString());
        if ($class === null) {
            return;
        }
        $trait = $forwards && $this->index->get($class)?->kind === 'trait';
        if (! $trait && ! $this->index->isModel($class)) {
            return;
        }
        $meta = ['event' => $event, ...($forwards ? ['forwards' => true] : [])];
        $value = $arg->value;
        if ($value instanceof Node\Expr\Closure || $value instanceof Node\Expr\ArrowFunction) {
            $this->hookClosures[spl_object_id($value)] = $class;
            $this->edges[] = new Edge(EdgeType::Hooks, $this->currentTargetKey(), Key::classLike($class), $this->file, $value->getStartLine(), null, 1.0, [...$meta, 'until' => $value->getEndLine()]);

            return;
        }
        $method = $this->callableMethod($value);
        if ($method !== null) {
            $this->edges[] = new Edge(EdgeType::Hooks, $method, Key::classLike($class), $this->file, $node->getStartLine(), null, 1.0, $meta);
        }
    }

    /** The method a callable names: `[self::class, 'stamp']`, `[Order::class, 'stamp']` or `self::stamp(...)`. */
    private function callableMethod(Node\Expr $value): ?string
    {
        $class = null;
        $name = null;
        if ($value instanceof Node\Expr\Array_ && count($value->items) === 2
            && $value->items[0]->value instanceof Node\Expr\ClassConstFetch && $value->items[0]->value->class instanceof Node\Name
            && $value->items[1]->value instanceof Node\Scalar\String_) {
            $class = $this->resolveClassName($value->items[0]->value->class->toString());
            $name = $value->items[1]->value->value;
        } elseif ($value instanceof Node\Expr\StaticCall && $value->isFirstClassCallable() && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier) {
            $class = $this->resolveClassName($value->class->toString());
            $name = $value->name->toString();
        }
        if ($class === null || $name === null || $this->index->findMethod($class, $name) === null) {
            return null;
        }

        return Key::method($this->index->findMethod($class, $name)[0], $name);
    }

    /**
     * `strict` or `branch` when the result of this call decides something (`abort_if(! $this->may(), 403)`,
     * `if ($this->may())`), null otherwise, a call made as a plain statement or whose result is only
     * returned included. The access analysis uses it to count the checks of a helper that only
     * returns a boolean as the guard of the method that calls it.
     */
    private function callGate(): ?string
    {
        $kind = $this->guardKind(true);

        return $kind === 'value' ? null : $kind;
    }

    private function currentTargetKey(): string
    {
        $class = $this->currentClass();
        if ($class === null) {
            return Key::file($this->file);
        }

        return $this->method !== null ? Key::method($class, $this->method) : Key::classLike($class);
    }

    private function targetKey(EdgeType $edgeType, string $base, ?string $member): ?string
    {
        if ($edgeType !== EdgeType::Calls || $member === null) {
            return $this->classKeyFor($base);
        }
        $found = $this->index->findMethod($base, $member);
        if ($found !== null && $this->index->isProject($found[0])) {
            // Use the method's own declared casing, not how the call site happened to write it -
            // PHP method names are case-insensitive, but the node key must exactly match the one
            // PhpExtractor gave the declared method.
            return Key::method($found[0], $found[1]['name']);
        }

        return $this->classKeyFor($base);
    }

    private function classKeyFor(string $fqcn): ?string
    {
        if ($fqcn === '') {
            return null;
        }
        if ($this->index->has($fqcn)) {
            return Key::classLike($fqcn);
        }
        $key = Key::external($fqcn);
        if (! isset($this->extraNodes[$key])) {
            $this->extraNodes[$key] = new GraphNode(NodeType::External, $fqcn, $key);
        }

        return $key;
    }

    /**
     * Emits a maps_table edge for an Eloquent model, checked here (not at declaration time)
     * because it needs isModel()'s full parent-chain walk against the complete index, not just the
     * immediate `extends` clause a single file can see on its own. The table name is the model's
     * own declared $table when there is one, otherwise the same snake_case-plural-of-the-class-name
     * convention Eloquent's own Model::getTable() computes, so this is never a guess.
     */
    private function emitTableMapping(string $fqcn, int $line): void
    {
        if (! $this->index->isModel($fqcn)) {
            return;
        }
        $class = $this->index->get($fqcn);
        $table = $class?->tableOverride ?? Str::snake(Str::pluralStudly(class_basename($fqcn)));

        $this->edges[] = new Edge(
            EdgeType::MapsTable,
            Key::classLike($fqcn),
            $this->ensureTableNode($table),
            $this->file,
            $line,
            meta: ['source' => $class?->tableOverride !== null ? 'declared' : 'convention'],
        );
    }

    private function ensureTableNode(string $table): string
    {
        $key = Key::table($table);
        if (! isset($this->extraNodes[$key])) {
            $this->extraNodes[$key] = new GraphNode(NodeType::Table, $table, $key);
        }

        return $key;
    }

    private function ensureViewNode(string $view): string
    {
        $key = Key::view($view);
        if (! isset($this->extraNodes[$key])) {
            $this->extraNodes[$key] = new GraphNode(NodeType::View, $view, $key);
        }

        return $key;
    }

    /** @param Node\Arg[] $args */
    private function firstStringArg(array $args): ?string
    {
        $first = $args[0] ?? null;

        return ($first instanceof Node\Arg && $first->value instanceof Node\Scalar\String_) ? $first->value->value : null;
    }

    private const SCHEMA_TABLE_METHODS = ['create', 'table', 'drop', 'dropifexists', 'rename'];

    /**
     * Schema::create/table/drop/dropIfExists/rename('name', ...) and DB::table('name') - the table
     * name is always the migration or query's own literal string, never inferred, so a dynamic
     * table name (built from a variable) is simply not captured rather than guessed at.
     */
    private function detectTableSideEffect(Node\Expr\StaticCall $node): void
    {
        if (! $node->name instanceof Node\Identifier || ! $node->class instanceof Node\Name) {
            return;
        }
        $member = strtolower($node->name->toString());
        $facade = $this->resolveClassName($node->class->toString());
        $table = $this->firstStringArg($node->args);
        if ($table === null) {
            return;
        }

        if ($facade === 'Illuminate\Support\Facades\Schema' && in_array($member, self::SCHEMA_TABLE_METHODS, true)) {
            $op = $member === 'dropifexists' ? 'drop' : $member;
            $this->edges[] = new Edge(EdgeType::TouchesTable, $this->currentTargetKey(), $this->ensureTableNode($table), $this->file, $node->getStartLine(), meta: ['op' => $op]);
        } elseif ($facade === 'Illuminate\Support\Facades\DB' && $member === 'table') {
            $this->emitTableTouch($table, $node, []);
        }
    }

    /**
     * DB::connection('name')->table('t'): the same table touch as DB::table('t'), on the named
     * connection. A connection built at run time is kept as unknown rather than guessed at, and
     * DB::connection() with no argument is the default one, like DB::table().
     */
    private function detectConnectionTable(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $node): void
    {
        $on = $node->var;
        if (! $node->name instanceof Node\Identifier || strtolower($node->name->toString()) !== 'table'
            || ! $on instanceof Node\Expr\StaticCall || ! $on->name instanceof Node\Identifier || ! $on->class instanceof Node\Name
            || strtolower($on->name->toString()) !== 'connection'
            || $this->resolveClassName($on->class->toString()) !== 'Illuminate\Support\Facades\DB') {
            return;
        }
        $table = $this->firstStringArg($node->args);
        if ($table === null) {
            return;
        }
        $name = $this->firstStringArg($on->args);
        $connection = match (true) {
            $name !== null => ['connection' => $name],
            $on->args === [] => [],
            default => ['connection_unknown' => true],
        };
        $this->emitTableTouch($table, $node, $connection);
    }

    /**
     * One query on a table, with the write it ends in (`op`, `query` when it only reads), the
     * columns that write names and the connection it runs on.
     *
     * @param  array<string, string|true>  $connection
     */
    private function emitTableTouch(string $table, Node\Expr $node, array $connection): void
    {
        $write = $this->tableWriteCall();
        $this->edges[] = new Edge(EdgeType::TouchesTable, $this->currentTargetKey(), $this->ensureTableNode($table), $this->file, $node->getStartLine(), meta: [
            'op' => $write !== null && $write->name instanceof Node\Identifier ? $write->name->toString() : 'query',
            ...($write !== null ? $this->tableColumns($write) : []),
            ...$connection,
            ...$this->when(),
        ]);
    }

    /**
     * The columns a query-builder write names, from its literal arrays: the keys of the row or rows
     * of insert() and upsert(), of update(), of both arrays of updateOrInsert(), the column of
     * increment(). An array that is not literal, or a key made at run time, adds `columns_unknown`:
     * the write keeps the columns it does name and nothing is guessed.
     *
     * @return array<string, mixed>
     */
    private function tableColumns(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $write): array
    {
        if (! $write->name instanceof Node\Identifier) {
            return [];
        }
        $args = Calls::args($write);
        $name = strtolower($write->name->toString());
        // Which arguments name columns: an index holds an array of them, 'column' one column name.
        $sources = match (true) {
            in_array($name, ['insert', 'insertgetid', 'insertorignore', 'update', 'upsert'], true) => [0],
            in_array($name, ['updateorinsert', 'incrementeach', 'decrementeach'], true) => [0, 1],
            in_array($name, ['increment', 'decrement'], true) => ['column', 2],
            default => [],
        };
        if ($sources === []) {
            return [];
        }
        $columns = [];
        $complete = $args !== [] || $write->getRawArgs() === [];
        foreach ($sources as $source) {
            if ($source === 'column') {
                $first = $args[0]->value ?? null;
                if ($first instanceof Node\Scalar\String_) {
                    $columns[] = $first->value;
                } else {
                    $complete = false;
                }

                continue;
            }
            // A later array is optional (updateOrInsert's values, increment's extra columns).
            if (! isset($args[$source])) {
                continue;
            }
            [$keys, $whole] = self::keysOf($args[$source]->value);
            $columns = [...$columns, ...$keys];
            $complete = $complete && $whole;
        }

        return [
            ...($columns !== [] ? ['columns' => array_values(array_unique($columns))] : []),
            ...($complete ? [] : ['columns_unknown' => true]),
        ];
    }

    /**
     * The string keys of a literal array, or of each literal row in a list of them, and whether
     * those are all of them: false for a value that is no literal array, a spread, or a key that is
     * not a literal string.
     *
     * @return array{0: string[], 1: bool}
     */
    private static function keysOf(Node\Expr $expr): array
    {
        if (! $expr instanceof Node\Expr\Array_) {
            return [[], false];
        }
        $keys = [];
        $whole = true;
        foreach ($expr->items as $item) {
            if ($item->unpack) {
                $whole = false;
            } elseif ($item->key instanceof Node\Scalar\String_) {
                $keys[] = $item->key->value;
            } elseif ($item->key === null && $item->value instanceof Node\Expr\Array_) {
                [$row, $rowWhole] = self::keysOf($item->value);
                $keys = [...$keys, ...$row];
                $whole = $whole && $rowWhole;
            } else {
                $whole = false;
            }
        }

        return [$keys, $whole];
    }

    private const DISPATCH_METHODS = ['dispatch', 'dispatchif', 'dispatchunless', 'dispatchsync', 'dispatchnow', 'dispatchafterresponse'];

    /**
     * X::dispatch(...) dispatches X itself; Event::dispatch(new X()) and Bus::dispatch(new X())
     * dispatch their argument instead - two different shapes of the same underlying fact.
     */
    private function detectDispatch(Node\Expr\StaticCall $node): void
    {
        if (! $node->name instanceof Node\Identifier || ! $node->class instanceof Node\Name) {
            return;
        }
        $member = strtolower($node->name->toString());
        if (! in_array($member, self::DISPATCH_METHODS, true)) {
            return;
        }
        $facade = $this->resolveClassName($node->class->toString());

        $target = null;
        if (in_array($facade, ['Illuminate\Support\Facades\Event', 'Illuminate\Support\Facades\Bus'], true)) {
            $arg = $node->args[0] ?? null;
            if ($arg instanceof Node\Arg && $arg->value instanceof Node\Expr\New_ && $arg->value->class instanceof Node\Name) {
                $target = $this->resolveClassName($arg->value->class->toString());
            }
        } else {
            $target = $facade;
        }
        if ($target === null) {
            return;
        }
        $targetKey = $this->classKeyFor($target);
        if ($targetKey === null) {
            return;
        }
        $this->edges[] = new Edge(EdgeType::Dispatches, $this->currentTargetKey(), $targetKey, $this->file, $node->getStartLine(), meta: ['via' => $member, ...$this->when()]);
    }

    /** event(new X()), dispatch(new X()) and dispatch_sync(new X()): the helper forms of the Event facade and the bus. */
    private function detectEventDispatch(Node\Expr\FuncCall $node): void
    {
        $name = $node->name instanceof Node\Name ? strtolower($node->name->toString()) : null;
        if (! in_array($name, ['event', 'dispatch', 'dispatch_sync'], true)) {
            return;
        }
        $arg = $node->args[0] ?? null;
        if (! ($arg instanceof Node\Arg && $arg->value instanceof Node\Expr\New_ && $arg->value->class instanceof Node\Name)) {
            return;
        }
        $target = $this->resolveClassName($arg->value->class->toString());
        $targetKey = $target !== null ? $this->classKeyFor($target) : null;
        if ($targetKey === null) {
            return;
        }
        $this->edges[] = new Edge(EdgeType::Dispatches, $this->currentTargetKey(), $targetKey, $this->file, $node->getStartLine(), meta: ['via' => $name, ...$this->when()]);
    }

    /** view('name', ...), route('name', ...) and to_route('name', ...). */
    private function detectRenderOrRouteLink(Node\Expr\FuncCall $node): void
    {
        if (! $node->name instanceof Node\Name) {
            return;
        }
        $fn = strtolower($node->name->toString());
        if (! in_array($fn, ['view', 'route', 'to_route'], true)) {
            return;
        }
        $literal = $this->firstStringArg($node->args);
        if ($literal === null) {
            if (isset($node->args[0]) && $node->args[0] instanceof Node\Arg) {
                $this->unresolved[] = new UnresolvedRow($this->file, $node->getStartLine(), $fn, $this->printer->prettyPrintExpr($node), null, null);
            }

            return;
        }
        if ($fn === 'view') {
            $this->edges[] = new Edge(EdgeType::Renders, $this->currentTargetKey(), $this->ensureViewNode($literal), $this->file, $node->getStartLine());
        } else {
            $this->emitLinksRoute($literal, $node->getStartLine(), $fn === 'to_route');
        }
    }

    /** View::make('name', ...). */
    private function detectViewMake(Node\Expr\StaticCall $node): void
    {
        if (! $node->class instanceof Node\Name || $this->resolveClassName($node->class->toString()) !== 'Illuminate\Support\Facades\View') {
            return;
        }
        $literal = $this->firstStringArg($node->args);
        if ($literal === null) {
            return;
        }
        $this->edges[] = new Edge(EdgeType::Renders, $this->currentTargetKey(), $this->ensureViewNode($literal), $this->file, $node->getStartLine());
    }

    /**
     * Authorization (SPEC.md section 4.4): `checks_permission` and `checks_role` edges from the
     * method (or, in a Blade template, the file) that asks, to the permission, module or role it
     * asks about, with the mechanism in the edge's meta. A check whose ability is not a literal
     * points at `permission:(dynamic)` and keeps the printed expression, so it is counted and not lost.
     */
    private function detectAccessChecks(Node $node): void
    {
        $className = fn (string $name): ?string => $this->resolveClassName($name);
        $typeOf = fn (Node\Expr $expr): ?string => $this->typeOf($expr)[0];
        $print = fn (Node\Expr $expr): string => $this->printer->prettyPrintExpr($expr);

        if ($node->hasAttribute('mapin_access_handled')) {
            return;
        }
        $middleware = $this->access->controllerMiddleware($node, $print);
        if ($middleware !== null) {
            $middleware['inner']->setAttribute('mapin_access_handled', true);
            $checks = $middleware['checks'];
            // The checks written inside a closure middleware are read where they are, and apply to the
            // methods the declaration names (SPEC.md section 4.6).
            $arg = $middleware['inner']->args[0] ?? null;
            $value = $arg instanceof Node\Arg ? $arg->value : null;
            foreach ($value instanceof Node\Expr\Array_ ? array_map(static fn (?Node\ArrayItem $item): ?Node\Expr => $item?->value, $value->items) : [$value] as $expr) {
                if ($expr instanceof Node\Expr\Closure || $expr instanceof Node\Expr\ArrowFunction) {
                    $this->middlewareClosures[spl_object_id($expr)] = ['only' => $middleware['only'], 'except' => $middleware['except']];
                }
            }
        } else {
            $checks = $this->access->detect($node, $className, $typeOf, $print);
        }

        $isView = str_ends_with($this->file, '.blade.php');
        $guard = $checks === [] ? null : $this->guardKind();
        $answers = $guard === 'branch' && ! $this->decidingIfStops() && $this->inFunctionThatAnswers();
        $inMiddleware = $checks === [] ? null : $this->enclosingMiddlewareClosure();
        foreach ($checks as $check) {
            $from = $this->currentTargetKey();
            $only = $inMiddleware['only'] ?? $check->only;
            $except = $inMiddleware['except'] ?? $check->except;
            $meta = array_filter([
                'mechanism' => $check->mechanism,
                'action' => $check->action,
                'model' => $check->model,
                'only' => $only === [] ? null : $only,
                'except' => $except === [] ? null : $except,
                'ui' => $isView ? true : null,
                'expr' => $check->kind === AccessCheck::KIND_DYNAMIC ? $check->name : null,
                'scope' => $check->kind === AccessCheck::KIND_MIDDLEWARE || $inMiddleware !== null ? 'controller' : null,
                'answers' => $answers && $check->mechanism !== 'authorize' ? true : null,
                'guard' => match (true) {
                    $check->kind === AccessCheck::KIND_MIDDLEWARE, $check->kind === AccessCheck::KIND_DEFINE => null,
                    $check->mechanism === 'authorize' => 'strict',
                    default => $guard,
                },
            ], static fn ($v): bool => $v !== null);

            [$type, $key, $edgeType, $nodeName] = match ($check->kind) {
                AccessCheck::KIND_ROLE => [NodeType::Role, Key::role($check->name), EdgeType::ChecksRole, $check->name],
                AccessCheck::KIND_MODULE => [NodeType::Module, Key::module($check->name), EdgeType::ChecksPermission, $check->name],
                AccessCheck::KIND_DYNAMIC => [NodeType::Permission, Key::DYNAMIC_PERMISSION, EdgeType::ChecksPermission, '(dynamic)'],
                AccessCheck::KIND_DEFINE => [NodeType::Permission, Key::permission($check->name), EdgeType::DefinesPermission, $check->name],
                AccessCheck::KIND_MIDDLEWARE => [NodeType::Middleware, Key::middleware($check->name), EdgeType::UsesMiddleware, $check->name],
                default => [NodeType::Permission, Key::permission($check->name), EdgeType::ChecksPermission, $check->name],
            };
            $this->extraNodes[$key] ??= new GraphNode($type, $nodeName, $key);
            $this->edges[] = new Edge($edgeType, $from, $key, $this->file, $check->line, meta: $meta, dependsOn: $check->reads);
        }
    }

    /**
     * Whether the `if` a branch check decides stops the request in one of its own bodies:
     * `if (! $user->can('x')) { abort(403); }`. Such a check guards wherever it is written, not only
     * through what its function answers.
     */
    private function decidingIfStops(): bool
    {
        for ($i = count($this->stack) - 2; $i >= 0; $i--) {
            $node = $this->stack[$i];
            if ($node instanceof Node\FunctionLike) {
                return false;
            }
            if ($node instanceof Node\Stmt\If_ || $node instanceof Node\Stmt\ElseIf_) {
                $bodies = [$node->stmts];
                if ($node instanceof Node\Stmt\If_ && $node->else !== null) {
                    $bodies[] = $node->else->stmts;
                }
                foreach ($bodies as $body) {
                    foreach ($body as $stmt) {
                        if ($stmt instanceof Node\Stmt\Expression && self::stops($stmt->expr)) {
                            return true;
                        }
                    }
                }

                return false;
            }
        }

        return false;
    }

    private static function stops(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\Throw_
            || ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Name
                && in_array(strtolower($expr->name->toString()), ['abort', ...self::GUARD_FUNCTIONS], true));
    }

    /** @var array<int, bool> function-like node (by object id) => whether it returns a value */
    private array $answering = [];

    /**
     * Whether the function the node being visited is written in returns a value: a declared return
     * type other than `void` and `never`, or a `return` with a value. A `branch` check there may
     * only decide what it answers (`if ($user->hasRole('admin')) { return true; }`), which the
     * access analysis reads like a returned value (SPEC.md section 4.6).
     */
    private function inFunctionThatAnswers(): bool
    {
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            $node = $this->stack[$i];
            if ($node instanceof Node\FunctionLike) {
                return $this->answering[spl_object_id($node)] ??= self::answers($node);
            }
        }

        return false;
    }

    private static function answers(Node\FunctionLike $function): bool
    {
        if ($function instanceof Node\Expr\ArrowFunction) {
            return true;
        }
        $type = $function->getReturnType();
        if ($type !== null) {
            return ! ($type instanceof Node\Identifier && in_array($type->toLowerString(), ['void', 'never'], true));
        }
        $pending = $function->getStmts() ?? [];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof Node\Stmt\Return_ && $node->expr !== null) {
                return true;
            }
            if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                continue;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $sub = $node->$name;
                foreach (is_array($sub) ? $sub : [$sub] as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }

        return false;
    }

    /**
     * For a call or a check written inside a closure middleware: `scope: controller` and the methods it
     * applies to, so the access analysis reads it for the routes of the controller and not as part of
     * the constructor. Empty anywhere else.
     *
     * @return array<string, mixed>
     */
    private function middlewareScope(): array
    {
        $closure = $this->enclosingMiddlewareClosure();

        return $closure === null ? [] : array_filter(
            ['scope' => 'controller', 'only' => $closure['only'], 'except' => $closure['except']],
            static fn ($v): bool => $v !== [],
        );
    }

    /** @return array{only: string[], except: string[]}|null the closure middleware the node being visited is written in */
    private function enclosingMiddlewareClosure(): ?array
    {
        if ($this->middlewareClosures === []) {
            return null;
        }
        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            $node = $this->stack[$i];
            if (($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) && isset($this->middlewareClosures[spl_object_id($node)])) {
                return $this->middlewareClosures[spl_object_id($node)];
            }
        }

        return null;
    }

    private const GUARD_FUNCTIONS = ['abort_if', 'abort_unless', 'throw_if', 'throw_unless'];

    /**
     * How the check just found is used, read from the nodes above it:
     * `strict`: it stops the request by itself (a statement like `$this->authorize()`, or an argument
     * of `abort_if`); `branch`: it decides an `if`, a ternary or a loop, which may or may not stop
     * the request; `value`: it is returned, assigned or passed on, so it only answers a question.
     * A report that counts a route as protected has to be able to tell these apart.
     */
    private function guardKind(bool $callSite = false): string
    {
        for ($i = count($this->stack) - 2; $i >= 0; $i--) {
            $ancestor = $this->stack[$i];
            if ($ancestor instanceof Node\Stmt\Expression) {
                // A call made as a statement throws away what it returns: it only guards by failing itself.
                return $callSite ? 'value' : 'strict';
            }
            if ($ancestor instanceof Node\Expr\FuncCall && $ancestor->name instanceof Node\Name
                && in_array(strtolower($ancestor->name->toString()), self::GUARD_FUNCTIONS, true)) {
                return 'strict';
            }
            if ($ancestor instanceof Node\Stmt\If_ || $ancestor instanceof Node\Stmt\ElseIf_ || $ancestor instanceof Node\Expr\Ternary
                || $ancestor instanceof Node\Stmt\While_ || $ancestor instanceof Node\Expr\Match_ || $ancestor instanceof Node\MatchArm) {
                return 'branch';
            }
            // `if ($denied = $this->rejection())`: the condition decides on the assigned value. A
            // plain `$ok = $u->can('x');` only stores it.
            if (($ancestor instanceof Node\Expr\Assign || $ancestor instanceof Node\Expr\AssignRef) && $ancestor->expr === $this->stack[$i + 1]) {
                if (($this->stack[$i - 1] ?? null) instanceof Node\Stmt\Expression) {
                    return 'value';
                }

                continue;
            }
            // Passing through these does not change what the check is: `abort_if(! $u->can('x'), 403)`.
            if ($ancestor instanceof Node\Expr\BooleanNot || $ancestor instanceof Node\Expr\BinaryOp\BooleanAnd || $ancestor instanceof Node\Expr\BinaryOp\BooleanOr
                || $ancestor instanceof Node\Expr\BinaryOp\LogicalAnd || $ancestor instanceof Node\Expr\BinaryOp\LogicalOr || $ancestor instanceof Node\Arg
                || $ancestor instanceof Node\Expr\BinaryOp\Coalesce || $ancestor instanceof Node\Expr\Cast\Bool_) {
                continue;
            }

            return 'value';
        }

        return 'value';
    }

    private function emitLinksRoute(string $name, int $line, bool $redirect = false): void
    {
        $routeKey = $this->routeKeysByName[$name] ?? null;
        if ($routeKey === null) {
            $this->unresolved[] = new UnresolvedRow($this->file, $line, 'links_route', $name, null, null, ["route name '{$name}' not found"]);

            return;
        }
        $this->edges[] = new Edge(EdgeType::LinksRoute, $this->currentTargetKey(), $routeKey, $this->file, $line, meta: [
            ...($redirect || $this->insideRedirect() ? ['redirect' => true] : []),
            ...$this->when(),
        ]);
    }

    /**
     * The conditions this node runs under inside its method (ControlFlow::read()), as edge meta:
     * nothing when it always runs, and how many were cut when there were more than fit.
     *
     * @return array{when?: array<int, array{kind: string, cond: string}>, when_more?: int, when_more_guards?: int}
     */
    private function when(): array
    {
        return ControlFlow::read($this->stack);
    }

    private const TABLE_WRITES = ['insert', 'insertgetid', 'insertorignore', 'insertusing', 'update', 'updateorinsert', 'upsert', 'delete', 'truncate', 'increment', 'decrement', 'incrementeach', 'decrementeach', 'forcedelete'];

    /**
     * The write a `DB::table('x')` or `DB::connection(...)->table('x')` chain ends in
     * (`DB::table('x')->where(...)->update(...)`), read from the calls above it; null when the chain
     * only reads.
     */
    private function tableWriteCall(): Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|null
    {
        $write = null;
        for ($i = count($this->stack) - 2; $i >= 0; $i--) {
            $ancestor = $this->stack[$i];
            if (! ($ancestor instanceof Node\Expr\MethodCall || $ancestor instanceof Node\Expr\NullsafeMethodCall) || $ancestor->var !== $this->stack[$i + 1]) {
                break;
            }
            $name = $ancestor->name instanceof Node\Identifier ? strtolower($ancestor->name->toString()) : null;
            if ($name !== null && in_array($name, self::TABLE_WRITES, true)) {
                $write = $ancestor;
            }
        }

        return $write;
    }

    /**
     * Whether a `route()` call is where a redirect goes: `redirect(route('x'))`,
     * `redirect()->to(route('x'))`, `Redirect::to(route('x'))`.
     */
    private function insideRedirect(): bool
    {
        $arg = $this->stack[count($this->stack) - 2] ?? null;
        $call = $this->stack[count($this->stack) - 3] ?? null;
        if (! $arg instanceof Node\Arg) {
            return false;
        }

        return ($call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name && strtolower($call->name->toString()) === 'redirect')
            || (($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\StaticCall) && $call->name instanceof Node\Identifier
                && strtolower($call->name->toString()) === 'to' && $this->isRedirector($call));
    }

    /** `redirect()->route('x')` and `Redirect::route('x')`: a redirect to a named route. */
    private function detectRedirectRoute(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node): void
    {
        if ($node instanceof Node\Expr\NullsafeMethodCall || ! $node->name instanceof Node\Identifier || strtolower($node->name->toString()) !== 'route' || ! $this->isRedirector($node)) {
            return;
        }
        $literal = $this->firstStringArg($node->args);
        if ($literal !== null) {
            $this->emitLinksRoute($literal, $node->getStartLine(), true);
        }
    }

    /** `redirect()`, `redirect()->...`, `back()` or the `Redirect` facade, as the receiver of a call. */
    private function isRedirector(Node\Expr\MethodCall|Node\Expr\StaticCall $call): bool
    {
        if ($call instanceof Node\Expr\StaticCall) {
            return $call->class instanceof Node\Name && $this->resolveClassName($call->class->toString()) === 'Illuminate\Support\Facades\Redirect';
        }
        $receiver = $call->var;
        while ($receiver instanceof Node\Expr\MethodCall) {
            $receiver = $receiver->var;
        }

        return ($receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name && in_array(strtolower($receiver->name->toString()), ['redirect', 'back'], true))
            || ($receiver instanceof Node\Expr\StaticCall && $receiver->class instanceof Node\Name && $this->resolveClassName($receiver->class->toString()) === 'Illuminate\Support\Facades\Redirect');
    }

    /**
     * Model::observe(SomeObserver::class) - or an array of observers. The edge direction is
     * observer -> model (SPEC.md 3.2: "observes | class -> class (model)"), the opposite of the
     * static call's own receiver/argument order.
     */
    private function detectObserver(Node\Expr\StaticCall $node): void
    {
        if (! ($node->name instanceof Node\Identifier && strtolower($node->name->toString()) === 'observe')) {
            return;
        }
        if (! $node->class instanceof Node\Name) {
            return;
        }
        $model = $this->resolveClassName($node->class->toString());
        $modelKey = $model !== null ? $this->classKeyFor($model) : null;
        if ($modelKey === null || ! isset($node->args[0]) || ! $node->args[0] instanceof Node\Arg) {
            return;
        }
        foreach ($this->classConstTargets($node->args[0]->value) as $observer) {
            $observerKey = $this->classKeyFor($observer);
            if ($observerKey !== null) {
                $this->edges[] = new Edge(EdgeType::Observes, $observerKey, $modelKey, $this->file, $node->getStartLine());
            }
        }
    }

    /** Event::listen(SomeEvent::class, SomeListener::class) - or [SomeListener::class, 'handle']. */
    private function detectEventListen(Node\Expr\StaticCall $node): void
    {
        if (! ($node->name instanceof Node\Identifier && strtolower($node->name->toString()) === 'listen')) {
            return;
        }
        if (! $node->class instanceof Node\Name || $this->resolveClassName($node->class->toString()) !== 'Illuminate\Support\Facades\Event') {
            return;
        }
        $eventArg = $node->args[0] ?? null;
        $listenerArg = $node->args[1] ?? null;
        if (! $eventArg instanceof Node\Arg || ! $listenerArg instanceof Node\Arg) {
            return;
        }
        $events = $this->classConstTargets($eventArg->value);
        $listeners = $this->classConstTargets($listenerArg->value);
        foreach ($events as $event) {
            $eventKey = $this->classKeyFor($event);
            if ($eventKey === null) {
                continue;
            }
            foreach ($listeners as $listener) {
                $listenerKey = $this->classKeyFor($listener);
                if ($listenerKey !== null) {
                    $this->edges[] = new Edge(EdgeType::Listens, $listenerKey, $eventKey, $this->file, $node->getStartLine());
                }
            }
        }
    }

    /**
     * Resolves Foo::class, or an array literal of Foo::class / [Foo::class, 'method'] entries, to
     * the class names referenced - the two shapes Model::observe(), Event::listen() and a
     * $listen property all accept for "one or more classes".
     *
     * @return string[]
     */
    private function classConstTargets(Node\Expr $expr): array
    {
        if ($expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier && strtolower($expr->name->toString()) === 'class') {
            $resolved = $this->resolveClassName($expr->class->toString());

            return $resolved !== null ? [$resolved] : [];
        }
        if ($expr instanceof Node\Expr\Array_) {
            $targets = [];
            foreach ($expr->items as $item) {
                if ($item === null) { // @phpstan-ignore identical.alwaysFalse
                    continue;
                }
                $value = $item->value;
                if ($value instanceof Node\Expr\Array_ && isset($value->items[0]) && $value->items[0] !== null) {
                    $value = $value->items[0]->value;
                }
                $targets = [...$targets, ...$this->classConstTargets($value)];
            }

            return $targets;
        }

        return [];
    }

    private const SCHEDULE_RECEIVERS = ['illuminate\console\scheduling\schedule', 'illuminate\support\facades\schedule'];

    /**
     * $schedule->command(SendEmails::class)->daily() and Schedule::job(new X())->hourly() - only
     * the class-reference and new-instance forms resolve to a real target. A literal artisan
     * signature string ('emails:send {user}') cannot be mapped to the command class that handles
     * it without a command registry Mapin does not build, so that form is left unresolved rather
     * than guessed at.
     */
    private function detectScheduledCommand(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node, string $member, ?string $receiverType): void
    {
        if (! in_array(strtolower($member), ['command', 'job'], true)) {
            return;
        }
        if ($receiverType === null || ! in_array(strtolower($receiverType), self::SCHEDULE_RECEIVERS, true)) {
            return;
        }
        $arg = $node->args[0] ?? null;
        if (! $arg instanceof Node\Arg) {
            return;
        }

        $target = null;
        if ($arg->value instanceof Node\Expr\ClassConstFetch && $arg->value->class instanceof Node\Name
            && $arg->value->name instanceof Node\Identifier && strtolower($arg->value->name->toString()) === 'class') {
            $target = $this->resolveClassName($arg->value->class->toString());
        } elseif ($arg->value instanceof Node\Expr\New_ && $arg->value->class instanceof Node\Name) {
            $target = $this->resolveClassName($arg->value->class->toString());
        }
        if ($target === null) {
            return;
        }
        $targetKey = $this->classKeyFor($target);
        if ($targetKey === null) {
            return;
        }
        $this->edges[] = new Edge(EdgeType::Schedules, $this->currentTargetKey(), $targetKey, $this->file, $node->getStartLine(), meta: ['via' => strtolower($member)]);
    }

    /**
     * Unpacks the synthetic "relation<one|many,hasMany,App\Models\Book>" marker DeclarationVisitor
     * writes as a relation method's return type (SPEC.md 4.1 rule 11).
     *
     * @return array{0:string,1:string,2:string} [one|many, declared relation method name, target FQCN]
     */
    private static function parseRelationMarker(string $marker): array
    {
        return explode(',', substr($marker, 9, -1), 3);
    }

    private static function resolutionFromString(string $kind): ?Resolution
    {
        return match ($kind) {
            'static' => Resolution::StaticCall,
            'new' => Resolution::NewInstance,
            'self' => Resolution::SelfRef,
            'parent' => Resolution::ParentRef,
            'this' => Resolution::ThisRef,
            'typed_property', 'promoted_property' => Resolution::TypedProperty,
            'auth_user' => Resolution::AuthUser,
            'param' => Resolution::Param,
            'container' => Resolution::Container,
            'constructor_assignment' => Resolution::ConstructorAssignment,
            'local_assign', 'local_new' => Resolution::LocalAssign,
            'return_type' => Resolution::ReturnType,
            'facade' => Resolution::Facade,
            'cast' => Resolution::Cast,
            'catch' => Resolution::Catch_,
            'eloquent' => Resolution::Eloquent,
            'docblock' => Resolution::Docblock,
            'interface' => Resolution::Interface_,
            default => null,
        };
    }
}
