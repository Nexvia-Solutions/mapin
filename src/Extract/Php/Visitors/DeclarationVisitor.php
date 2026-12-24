<?php

declare(strict_types=1);

namespace Mapin\Extract\Php\Visitors;

use Illuminate\Support\Str;
use Mapin\Extract\ClassMeta;
use Mapin\Extract\Php\TypeExpr;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

/**
 * First pass over one file's AST: what it declares. Ported from the phase 0 spike
 * (mapin/spike/resolve.php), which measured every rule below against a real Laravel application
 * before it was written here - see SPEC.md section 4.1 and 4.2.
 */
final class DeclarationVisitor extends NodeVisitorAbstract
{
    private const RELATION_KINDS = [
        'hasone' => 'one', 'belongsto' => 'one', 'morphone' => 'one', 'hasonethrough' => 'one',
        'hasmany' => 'many', 'belongstomany' => 'many', 'morphmany' => 'many',
        'morphtomany' => 'many', 'hasmanythrough' => 'many',
    ];

    private const DATE_CASTS = ['date', 'datetime', 'immutable_date', 'immutable_datetime', 'custom_datetime', 'immutable_custom_datetime'];

    /** @var ClassMeta[] */
    public array $classes = [];

    /** @var array<string, ?string> lowercase function name => return type */
    public array $functions = [];

    /** @var array<string, int> lowercase function name => line where it is declared */
    public array $functionLines = [];

    /** @var ClassMeta[] */
    private array $stack = [];

    /** @var Node\Stmt[] the statements of the method being read */
    private array $methodStmts = [];

    private static ?Standard $printer = null;

    private ?string $namespace = null;

    /** @var list<list<string>> the template names of each class being visited, innermost last */
    private array $templateStack = [];

    /** @var array<string,string> alias => FQCN */
    private array $uses = [];

    public function __construct(private readonly string $relativePath, private readonly bool $isProject) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = $node->name?->toString();
            $this->uses = [];
        }
        if ($node instanceof Node\Stmt\Use_ && $node->type === Node\Stmt\Use_::TYPE_NORMAL) {
            foreach ($node->uses as $use) {
                $this->uses[$use->getAlias()->toString()] = $use->name->toString();
            }
        }
        if ($node instanceof Node\Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                if (($node->type === Node\Stmt\Use_::TYPE_UNKNOWN ? $use->type : $node->type) === Node\Stmt\Use_::TYPE_NORMAL) {
                    $this->uses[$use->getAlias()->toString()] = $node->prefix->toString().'\\'.$use->name->toString();
                }
            }
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->enterClassLike($node);
        }
        if ($node instanceof Node\Stmt\Property && $this->stack !== []) {
            $this->visitProperty($node);
        }
        if ($node instanceof Node\Stmt\ClassMethod && $this->stack !== []) {
            $this->visitMethod($node);
        }
        if ($node instanceof Node\Stmt\Function_) {
            $this->visitFunction($node);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        // On leave, not on enter: NameResolver has resolved the class names inside the value by now.
        if (($node instanceof Node\Stmt\ClassConst || $node instanceof Node\Stmt\EnumCase) && $this->stack !== [] && $this->isProject) {
            $this->visitConstant($node);
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->stack);
            array_pop($this->templateStack);
        }

        return null;
    }

    private function enterClassLike(Node\Stmt\ClassLike $node): void
    {
        $fqcn = isset($node->namespacedName) ? $node->namespacedName->toString() : $this->anonymousName($node);
        $kind = match (true) {
            $node instanceof Node\Stmt\Interface_ => 'interface',
            $node instanceof Node\Stmt\Trait_ => 'trait',
            $node instanceof Node\Stmt\Enum_ => 'enum',
            default => 'class',
        };
        $parent = ($node instanceof Node\Stmt\Class_ && $node->extends !== null) ? $node->extends->toString() : null;
        $class = new ClassMeta($fqcn, $kind, $this->relativePath, $node->getStartLine(), $parent, $this->isProject);

        if ($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Enum_) {
            foreach ($node->implements as $interface) {
                $class->interfaces[] = $interface->toString();
            }
        } elseif ($node instanceof Node\Stmt\Interface_) {
            foreach ($node->extends as $interface) {
                $class->interfaces[] = $interface->toString();
            }
        }
        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\TraitUse) {
                foreach ($stmt->traits as $trait) {
                    // NameResolver resolves a TraitUse when it enters it, after this class: read as written.
                    $class->traits[] = $this->resolveName($trait);
                }
            }
        }

        $doc = $node->getDocComment()?->getText();
        $templates = TypeExpr::templateNames($doc);
        if ($doc !== null && preg_match_all('/@method\s+static\s+([^\s]+)\s+(\w+)\s*\(/', $doc, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $return = TypeExpr::fromDoc($match[1], $this->namespace, $this->uses, $templates);
                if ($return !== null) {
                    $class->facadeMethods[strtolower($match[2])] = $return;
                }
            }
        }

        $this->classes[] = $class;
        $this->stack[] = $class;
        $this->templateStack[] = $templates;
    }

    /** @return list<string> the template names of the class being visited */
    private function classTemplates(): array
    {
        return $this->templateStack === [] ? [] : $this->templateStack[array_key_last($this->templateStack)];
    }

    private function anonymousName(Node\Stmt\ClassLike $node): string
    {
        return 'anonymous@'.$this->relativePath.':'.$node->getStartLine();
    }

    private function visitProperty(Node\Stmt\Property $node): void
    {
        $class = end($this->stack);
        $type = TypeExpr::fromNode($node->type);
        $source = $type !== null ? 'typed_property' : 'untyped';
        if ($type === null) {
            $doc = $node->getDocComment()?->getText();
            if ($doc !== null && preg_match('/@var\s+([^\s]+)/', $doc, $match)) {
                $type = TypeExpr::fromDoc($match[1], $this->namespace, $this->uses, $this->classTemplates());
                $source = $type !== null ? 'docblock' : 'untyped';
            }
        }

        foreach ($node->props as $prop) {
            $name = $prop->name->toString();
            if (! isset($class->props[$name]) || $class->props[$name]['type'] === null) {
                $class->props[$name] = ['type' => $type, 'source' => $source];
            }
            if (($name === 'casts' || $name === 'dates') && $prop->default instanceof Node\Expr\Array_) {
                $this->readDateCasts($class, $name, $prop->default);
            }
            if ($name === 'table' && $prop->default instanceof Node\Scalar\String_) {
                $class->tableOverride = $prop->default->value;
            }
            if ($name === 'connection' && $prop->default instanceof Node\Scalar\String_) {
                $class->connection = $prop->default->value;
            } elseif ($name === 'connection' && $prop->default !== null
                && ! ($prop->default instanceof Node\Expr\ConstFetch && strtolower($prop->default->name->toString()) === 'null')) {
                // A constant or an expression: the model names a connection this cannot read.
                $class->connectionUnknown = true;
            }
            if ($name === 'signature' && $prop->default instanceof Node\Scalar\String_) {
                $class->signature = $prop->default->value;
            }
            if ($name === 'listen' && $prop->default instanceof Node\Expr\Array_) {
                $this->readListenMap($class, $prop->default);
            }
            if ($name === 'dispatchesEvents' && $prop->default instanceof Node\Expr\Array_) {
                foreach ($prop->default->items as $item) {
                    $event = $item->key instanceof Node\Scalar\String_ ? $item->key->value : null;
                    $dispatched = $this->classConstName($item->value);
                    if ($event !== null && $dispatched !== null) {
                        $class->modelEvents[$dispatched][] = $event;
                    }
                }
            }
        }
    }

    /**
     * protected $listen = [Event::class => [Listener::class, ...], ...] - EventServiceProvider's
     * declarative event-to-listener map (SPEC.md 3.2 "listens", the $listen source).
     */
    private function readListenMap(ClassMeta $class, Node\Expr\Array_ $array): void
    {
        foreach ($array->items as $item) {
            if ($item === null || $item->key === null) { // @phpstan-ignore identical.alwaysFalse
                continue;
            }
            $event = $this->classConstName($item->key);
            if ($event === null || ! $item->value instanceof Node\Expr\Array_) {
                continue;
            }
            foreach ($item->value->items as $listenerItem) {
                $listener = $listenerItem !== null ? $this->classConstName($listenerItem->value) : null; // @phpstan-ignore ternary.elseUnreachable
                if ($listener !== null) {
                    $class->listenMap[$event][] = $listener;
                }
            }
        }
    }

    private function classConstName(Node\Expr $expr): ?string
    {
        return ($expr instanceof Node\Expr\ClassConstFetch && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier && strtolower($expr->name->toString()) === 'class')
            ? $this->resolveName($expr->class)
            : null;
    }

    /**
     * NameResolver, registered ahead of this visitor in the same NodeTraverser, only resolves a
     * Name node to its FQCN when the traverser's own recursion reaches it. Every caller of this
     * method reads a Name out of order - via NodeFinder, or straight off a property/array literal
     * inside enterNode() - before that recursion gets there, so the node is still exactly as
     * written in source (e.g. "Book" for a `use`-imported class). This applies the same
     * uses/namespace resolution NameResolver would have, using the import table this visitor
     * already tracks for TypeExpr::fromDoc().
     */
    private function resolveName(Node\Name $name): string
    {
        if ($name instanceof Node\Name\FullyQualified) {
            return $name->toString();
        }
        $raw = $name->toString();
        $first = explode('\\', $raw)[0];
        if (isset($this->uses[$first])) {
            return $this->uses[$first].substr($raw, strlen($first));
        }

        return $this->namespace !== null ? $this->namespace.'\\'.$raw : $raw;
    }

    private function readDateCasts(ClassMeta $class, string $propertyName, Node\Expr\Array_ $array): void
    {
        foreach ($array->items as $item) {
            // ArrayItem entries are only null for a skipped slot in list() destructuring, which an
            // array literal default value never is - php-parser's own type does not rule it out.
            if ($item === null) { // @phpstan-ignore identical.alwaysFalse
                continue;
            }
            if ($propertyName === 'dates' && $item->value instanceof Node\Scalar\String_) {
                $class->props[$item->value->value] = ['type' => 'Carbon\Carbon', 'source' => 'cast'];

                continue;
            }
            if ($propertyName === 'casts' && $item->key instanceof Node\Scalar\String_ && $item->value instanceof Node\Scalar\String_) {
                $castType = explode(':', $item->value->value, 2)[0];
                if (in_array($castType, self::DATE_CASTS, true)) {
                    $isImmutable = str_starts_with($castType, 'immutable_');
                    $class->props[$item->key->value] = ['type' => $isImmutable ? 'Carbon\CarbonImmutable' : 'Carbon\Carbon', 'source' => 'cast'];
                }
            }
        }
    }

    private function visitMethod(Node\Stmt\ClassMethod $node): void
    {
        $class = end($this->stack);
        // The class's templates hold in each of its methods, a method's own only in that method.
        $templates = [...$this->classTemplates(), ...TypeExpr::templateNames($node->getDocComment()?->getText())];
        $params = [];
        $byRef = [];
        foreach ($node->params as $param) {
            $paramName = ($param->var instanceof Node\Expr\Variable && is_string($param->var->name)) ? $param->var->name : null;
            if ($param->byRef && $paramName !== null) {
                $byRef[] = $paramName;
            }
            $paramType = TypeExpr::fromNode($param->type);
            if ($paramType === null && $paramName !== null) {
                $doc = $node->getDocComment()?->getText();
                if ($doc !== null && preg_match('/@param\s+([^\s]+)\s+\$'.preg_quote($paramName, '/').'\b/', $doc, $match)) {
                    $paramType = TypeExpr::fromDoc($match[1], $this->namespace, $this->uses, $templates);
                }
            }
            if ($paramName !== null) {
                $params[$paramName] = $paramType;
                if ($param->flags !== 0) {
                    $class->props[$paramName] = ['type' => $paramType, 'source' => $paramType !== null ? 'promoted_property' : 'untyped'];
                }
            }
        }

        $return = TypeExpr::fromNode($node->returnType);
        if ($return === null) {
            $doc = $node->getDocComment()?->getText();
            if ($doc !== null && ($expr = TypeExpr::extractReturnExpr($doc)) !== null) {
                $return = TypeExpr::fromDoc($expr, $this->namespace, $this->uses, $templates);
            }
        }

        $pivot = null;
        $this->methodStmts = $node->stmts ?? [];
        if ($node->stmts !== null) {
            $finder = new NodeFinder;
            foreach ($finder->findInstanceOf($node->stmts, Node\Stmt\Return_::class) as $return_) {
                if ($return_->expr === null) {
                    continue;
                }
                $relation = $this->findRelationCall($return_->expr) ?? $this->relationInVariable($return_->expr, $node->stmts);
                if ($relation !== null) {
                    $return = 'relation<'.$relation[0].','.$relation[1].','.$relation[2].'>';
                    $pivot = $relation[3];
                    break;
                }
            }
        }

        $via = $return === null && $node->stmts !== null ? self::returnVia($node->stmts) : null;

        $class->addMethod($node->name->toString(), [
            'return' => $return,
            'static' => $node->isStatic(),
            'params' => $params,
            ...($pivot !== null ? ['pivot' => $pivot] : []),
            ...($via !== null ? ['return_via' => $via] : []),
            ...($byRef !== [] ? ['by_ref' => $byRef] : []),
        ], $node->getStartLine());

        if (strtolower($node->name->toString()) === '__construct' && $node->stmts !== null) {
            $this->scanConstructorAssignments($class, $node->stmts, $params);
        }
    }

    /**
     * @param  Node\Stmt[]  $stmts
     * @param  array<string,?string>  $params
     */
    private function scanConstructorAssignments(ClassMeta $class, array $stmts, array $params): void
    {
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($stmts, Node\Expr\Assign::class) as $assign) {
            if (! ($assign->var instanceof Node\Expr\PropertyFetch
                && $assign->var->var instanceof Node\Expr\Variable && $assign->var->var->name === 'this'
                && $assign->var->name instanceof Node\Identifier)) {
                continue;
            }
            $propName = $assign->var->name->toString();
            $rhs = $assign->expr;
            $type = null;
            if ($rhs instanceof Node\Expr\Variable && is_string($rhs->name) && ($params[$rhs->name] ?? null) !== null) {
                $type = $params[$rhs->name];
            } elseif ($rhs instanceof Node\Expr\New_ && $rhs->class instanceof Node\Name) {
                $type = $this->resolveName($rhs->class);
            } elseif ($rhs instanceof Node\Expr\FuncCall && $rhs->name instanceof Node\Name
                && in_array(strtolower($rhs->name->toString()), ['app', 'resolve'], true)
                && isset($rhs->args[0]) && $rhs->args[0] instanceof Node\Arg
                && $rhs->args[0]->value instanceof Node\Expr\ClassConstFetch
                && $rhs->args[0]->value->class instanceof Node\Name) {
                $type = $this->resolveName($rhs->args[0]->value->class);
            }
            if ($type !== null && (! isset($class->props[$propName]) || $class->props[$propName]['type'] === null)) {
                $class->props[$propName] = ['type' => $type, 'source' => 'constructor_assignment'];
            }
        }
    }

    /**
     * What a method with no declared type returns when every return of its own body (not of a
     * closure inside it) is the same chain of calls on another method of the object:
     * `return $this->items()->whereNull('x');` is ['items', 'whereNull']. The resolver types it by
     * walking that chain (ReferenceVisitor::returnOfFoundMethod), so an inherited method, a relation
     * and a declared return type all count the way they do anywhere else.
     *
     * @param  Node\Stmt[]  $stmts
     * @return list<string>|null
     */
    private static function returnVia(array $stmts): ?array
    {
        $via = null;
        $pending = $stmts;
        while ($pending !== []) {
            $node = array_shift($pending);
            if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                continue;
            }
            if ($node instanceof Node\Stmt\Return_) {
                $chain = $node->expr !== null ? self::chainOnThis($node->expr) : null;
                if ($chain === null || ($via !== null && $via !== $chain)) {
                    return null;
                }
                $via = $chain;

                continue;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $sub = $node->{$name};
                foreach (is_array($sub) ? $sub : [$sub] as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }

        return $via;
    }

    /**
     * The names of a chain of method calls that starts on `$this`: `$this->a()->b()` is ['a', 'b'].
     *
     * @return list<string>|null
     */
    private static function chainOnThis(Node\Expr $expr): ?array
    {
        $names = [];
        while ($expr instanceof Node\Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            array_unshift($names, $expr->name->toString());
            $expr = $expr->var;
        }

        return $names !== [] && $expr instanceof Node\Expr\Variable && $expr->name === 'this' ? $names : null;
    }

    /**
     * Descends a chain such as $this->hasMany(Item::class)->withDefault() looking for the
     * innermost call to a relation method on $this with a Foo::class first argument.
     *
     * @return array{0:string,1:string}|null
     */
    /**
     * @return array{0:string,1:string,2:string,3:array<string,mixed>|null}|null [one|many, declared relation method name, target FQCN, the pivot of a many-to-many]
     */
    private function findRelationCall(Node\Expr $expr): ?array
    {
        while ($expr instanceof Node\Expr\MethodCall) {
            if ($expr->var instanceof Node\Expr\Variable && $expr->var->name === 'this'
                && $expr->name instanceof Node\Identifier
                && isset(self::RELATION_KINDS[strtolower($expr->name->toString())])
                && isset($expr->args[0]) && $expr->args[0] instanceof Node\Arg
                && $expr->args[0]->value instanceof Node\Expr\ClassConstFetch
                && $expr->args[0]->value->class instanceof Node\Name) {
                $target = $this->resolveName($expr->args[0]->value->class);

                return [
                    self::RELATION_KINDS[strtolower($expr->name->toString())],
                    $expr->name->toString(),
                    $target,
                    $this->pivotOf(strtolower($expr->name->toString()), $expr->args, $target),
                ];
            }
            $expr = $expr->var;
        }

        return null;
    }

    /**
     * A relation a method builds into a local variable and returns (`$relation = $this->belongsToMany(...);
     * return $relation;`): the last assignment of that variable in the method that is one.
     *
     * @param  Node\Stmt[]  $stmts
     * @return array{0:string,1:string,2:string,3:array<string,mixed>|null}|null
     */
    private function relationInVariable(Node\Expr $expr, array $stmts): ?array
    {
        if (! $expr instanceof Node\Expr\Variable || ! is_string($expr->name)) {
            return null;
        }
        $found = null;
        foreach ((new NodeFinder)->findInstanceOf($stmts, Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $expr->name) {
                $found = $this->findRelationCall($assign->expr) ?? $found;
            }
        }

        return $found;
    }

    /**
     * The table that joins the two models of a many-to-many: `table` from the literal second
     * argument of belongsToMany() (the part after a database name and a dot, with `qualified`, also
     * when the database is made at run time and the table after it is literal), or
     * from Laravel's convention when there is none (the two class names in snake case, sorted, with
     * `convention`); `model` when the argument is a class, whose table it is; `unknown` when it is
     * made at run time. For morphToMany() the third argument, or the plural of the second.
     *
     * @param  array<Node\Arg|Node\VariadicPlaceholder>  $args
     * @return array<string,mixed>|null null for a relation with no pivot
     */
    private function pivotOf(string $kind, array $args, string $target): ?array
    {
        $at = function (int $i) use ($args): ?Node\Expr {
            $value = isset($args[$i]) && $args[$i] instanceof Node\Arg && $args[$i]->name === null ? $args[$i]->value : null;

            return $value instanceof Node\Expr\Variable ? $this->assignedOnce($value) ?? $value : $value;
        };
        if ($kind === 'morphtomany') {
            $table = $at(2) ?? $at(1);
            if ($at(2) === null && $table instanceof Node\Scalar\String_) {
                return ['table' => Str::plural($table->value), 'convention' => true];
            }
        } elseif ($kind === 'belongstomany') {
            $table = $at(1);
            if ($table === null || ($table instanceof Node\Expr\ConstFetch && strtolower($table->name->toString()) === 'null')) {
                $class = end($this->stack);
                $segments = [Str::snake(class_basename($target)), Str::snake(class_basename($class->fqcn))];
                sort($segments);

                return ['table' => strtolower(implode('_', $segments)), 'convention' => true];
            }
        } else {
            return null;
        }
        if ($table instanceof Node\Scalar\String_) {
            $dot = strrpos($table->value, '.');

            return $dot === false ? ['table' => $table->value] : ['table' => substr($table->value, $dot + 1), 'qualified' => true];
        }
        // A database made at run time before a literal table (`$database.'.users_roles'`).
        $tail = '';
        while ($table instanceof Node\Expr\BinaryOp\Concat && $table->right instanceof Node\Scalar\String_) {
            $tail = $table->right->value.$tail;
            $table = $table->left;
        }
        $dot = strrpos($tail, '.');
        if ($dot !== false && $dot < strlen($tail) - 1) {
            return ['table' => substr($tail, $dot + 1), 'qualified' => true];
        }
        if ($table instanceof Node\Expr\ClassConstFetch && $table->class instanceof Node\Name
            && $table->name instanceof Node\Identifier && strtolower($table->name->toString()) === 'class') {
            return ['model' => $this->resolveName($table->class)];
        }

        return ['unknown' => true];
    }

    /** What a local variable of the method being read holds, when it is assigned once. */
    private function assignedOnce(Node\Expr\Variable $variable): ?Node\Expr
    {
        if (! is_string($variable->name)) {
            return null;
        }
        $values = [];
        foreach ((new NodeFinder)->findInstanceOf($this->methodStmts, Node\Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Node\Expr\Variable && $assign->var->name === $variable->name) {
                $values[] = $assign->expr;
            }
        }

        return count($values) === 1 ? $values[0] : null;
    }

    private function visitConstant(Node\Stmt\ClassConst|Node\Stmt\EnumCase $node): void
    {
        $class = end($this->stack);
        $pairs = $node instanceof Node\Stmt\EnumCase
            ? [[$node->name->toString(), $node->expr]]
            : array_map(static fn (Node\Const_ $const): array => [$const->name->toString(), $const->value], $node->consts);
        foreach ($pairs as [$name, $value]) {
            if ($value !== null && self::buildsString($value)) {
                $class->constants[$name] = (self::$printer ??= new Standard)->prettyPrintExpr($value);
            }
        }
    }

    /** What an ability can be made of: a string, an array of them, another constant, or a concatenation or array_merge() of those. */
    private static function buildsString(Node\Expr $expr): bool
    {
        if ($expr instanceof Node\Expr\Array_) {
            foreach ($expr->items as $item) {
                if (! self::buildsString($item->value)) {
                    return false;
                }
            }

            return $expr->items !== [];
        }
        if ($expr instanceof Node\Expr\FuncCall) {
            if (! $expr->name instanceof Node\Name || strtolower($expr->name->toString()) !== 'array_merge' || $expr->args === []) {
                return false;
            }
            foreach ($expr->args as $arg) {
                if (! $arg instanceof Node\Arg || $arg->unpack || ! self::buildsString($arg->value)) {
                    return false;
                }
            }

            return true;
        }

        return match (true) {
            $expr instanceof Node\Scalar\String_ => true,
            $expr instanceof Node\Expr\BinaryOp\Concat => self::buildsString($expr->left) && self::buildsString($expr->right),
            $expr instanceof Node\Expr\ClassConstFetch => $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier && strtolower($expr->name->toString()) !== 'class',
            default => false,
        };
    }

    private function visitFunction(Node\Stmt\Function_ $node): void
    {
        $name = isset($node->namespacedName) ? $node->namespacedName->toString() : $node->name->toString();
        $return = TypeExpr::fromNode($node->returnType);
        if ($return === null) {
            $doc = $node->getDocComment()?->getText();
            if ($doc !== null && ($expr = TypeExpr::extractReturnExpr($doc)) !== null) {
                $return = TypeExpr::fromDoc($expr, $this->namespace, $this->uses, TypeExpr::templateNames($doc));
            }
        }
        $this->functions[strtolower($name)] = $return;
        $this->functionLines[strtolower($name)] = $node->getStartLine();
    }
}
