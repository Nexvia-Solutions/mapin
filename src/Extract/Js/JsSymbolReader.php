<?php

declare(strict_types=1);

namespace Mapin\Extract\Js;

use Peast\Syntax\Node as N;
use Peast\Syntax\Utils;

/**
 * Reads one parsed JavaScript module (SPEC.md section 4.9): the functions, classes and methods
 * it declares at its top level, what it imports and exports in either module system (CommonJS
 * `require`/`module.exports` and ES `import`/`export`), and every call whose target a name in the
 * file can say. Nothing here reaches outside the file: an import stays a specifier and a name,
 * and `JsSymbols` resolves it against the other modules of the build.
 *
 * A call is attributed to the symbol whose body holds it, a callback inside it included; code at
 * the top of the module belongs to the module itself. A name is only followed when the file
 * binds it at its top level or as a `require` inside the function: a parameter or a local
 * variable of the same name hides it, so `function run(query) { query() }` calls nothing this
 * reader can name, and says nothing. What is not known is left out, never guessed.
 */
final class JsSymbolReader
{
    /** What an Express app, router or route answers to besides `use`. */
    private const ROUTE_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'all'];

    /** @var list<array{kind: string, name: string, class: ?string, line: int, meta: array<string,mixed>}> */
    private array $symbols = [];

    /** @var array<string, string> top-level name => symbol key */
    private array $topSymbols = [];

    /** @var array<string, array{spec: string, imported: string, const: bool, line: int}> top-level name => import */
    private array $topBindings = [];

    /** @var array<string, array<string,mixed>> top-level name => the class an instance of it was made from */
    private array $topInstances = [];

    /** @var array<string, true> every other top-level name: declared, so it hides nothing but is no symbol either */
    private array $topValues = [];

    /** @var list<array{spec: string, line: int, kind: string}> */
    private array $imports = [];

    /** @var list<array{line: int, source: string}> */
    private array $dynamicImports = [];

    /** @var array<string, array{local?: string, symbol?: string, binding?: array<string,mixed>, value?: true}> */
    private array $exports = [];

    /** @var list<array{spec: string, names: array<string,string>|string}> */
    private array $reexports = [];

    /** What `module.exports` is when the module assigns it whole: a local name, an import, or a value. */
    /** @var ?array<string,mixed> */
    private ?array $moduleValue = null;

    private string $format = 'script';

    /** @var list<array{from: ?string, target: array<string,mixed>, line: int, new: bool, expr: string}> */
    private array $calls = [];

    /** @var list<array{class: string, line: int, parent: array<string,mixed>}> */
    private array $extends = [];

    /** @var list<array<string, mixed>> function scopes, innermost last: name => null | ['binding' => ...] | ['instance' => ...] */
    private array $scopes = [];

    /** @var array<string, array<string, true>> class => names its code assigns to `this.x`, or declares as a field that is no function */
    private array $fields = [];

    /** @var array<string, string> top-level name => `app` or `router`: what `express()` or `express.Router()` made */
    private array $expressObjects = [];

    /** @var list<array<string,mixed>> every `use` and route registered on those, in source order (SPEC.md section 4.10) */
    private array $registrations = [];

    /** @var array<string, array<string,mixed>> top-level const => the call it holds (`const requireBoss = requireRight(...)`) */
    private array $topCalls = [];

    /** @var array<string, string> top-level const => the string it holds */
    private array $topStrings = [];

    /** @var array<string, N\ArrayExpression> top-level const => the array it holds (`const guard = [requireUser, ...]`) */
    private array $topArrays = [];

    /** @var array<string, int> how many inline handlers took each name, so the next one gets ` (2)` */
    private array $inlineNames = [];

    /** @var list<string> the conditions of the top-level `if`s a statement is under, outermost first */
    private array $conditions = [];

    /** @var list<array<string,mixed>> registrations on an app or router that only run inside a function or a loop */
    private array $missed = [];

    private ?string $from = null;

    private ?string $className = null;

    private ?string $superName = null;

    private function __construct(
        private readonly string $path,
        private readonly string $source,
    ) {}

    /**
     * @return array{
     *     format: string,
     *     symbols: list<array{kind: string, name: string, class: ?string, line: int, meta: array<string,mixed>}>,
     *     imports: list<array{spec: string, line: int, kind: string}>,
     *     dynamic_imports: list<array{line: int, source: string}>,
     *     exports: array<string, array<string,mixed>>,
     *     reexports: list<array{spec: string, names: array<string,string>|string}>,
     *     module_value: ?array<string,mixed>,
     *     calls: list<array{from: ?string, target: array<string,mixed>, line: int, new: bool, expr: string}>,
     *     extends: list<array{class: string, line: int, parent: array<string,mixed>}>,
     *     bindings: list<array{spec: string, imported: string, const: bool, line: int}>,
     *     fields: array<string, list<string>>,
     *     express: ?array{objects: array<string,string>, registrations: list<array<string,mixed>>}
     * }
     */
    public static function read(string $path, string $source, N\Program $program): array
    {
        $reader = new self($path, $source);
        $reader->program($program);

        return [
            'format' => $reader->format,
            'symbols' => $reader->symbols,
            'imports' => $reader->imports,
            'dynamic_imports' => $reader->dynamicImports,
            'exports' => $reader->resolvedExports(),
            'reexports' => $reader->reexports,
            'module_value' => $reader->resolvedModuleValue(),
            'calls' => $reader->calls,
            'extends' => $reader->extends,
            'bindings' => array_values(array_filter($reader->topBindings, static fn (array $b): bool => $b['imported'] !== '*')),
            'fields' => array_map(static fn (array $names): array => array_keys($names), $reader->fields),
            'express' => $reader->express(),
        ];
    }

    /**
     * What the module makes and registers with Express, or null when it does nothing with it.
     *
     * @return ?array{objects: array<string,string>, registrations: list<array<string,mixed>>, missed?: list<array<string,mixed>>}
     */
    private function express(): ?array
    {
        // A registration inside a function counts on an app or router of the module, which may
        // be made below the function (hoisting), or on one the function makes itself.
        $missed = [];
        foreach ($this->missed as $registration) {
            if ($registration['local'] || isset($this->expressObjects[$registration['on']])) {
                $missed[implode('|', [$registration['on'], $registration['line'], $registration['method'], $registration['path'] ?? ''])] ??= $registration;
            }
        }
        if ($this->expressObjects === [] && $missed === []) {
            return null;
        }

        return array_filter([
            'objects' => $this->expressObjects,
            'registrations' => $this->registrations,
            'missed' => array_values($missed),
        ], static fn (array $v, string $k): bool => $k !== 'missed' || $v !== [], ARRAY_FILTER_USE_BOTH);
    }

    public static function functionKey(string $path, string $name): string
    {
        return 'function:'.$path.'#'.$name;
    }

    public static function classKey(string $path, string $name): string
    {
        return 'class:'.$path.'#'.$name;
    }

    public static function methodKey(string $path, string $class, string $method): string
    {
        return 'method:'.$path.'#'.$class.'::'.$method;
    }

    private function program(N\Program $program): void
    {
        $body = $program->getBody();
        // Declarations first, so a call above the function it names still finds it (hoisting),
        // and so a name the module binds anywhere at its top hides nothing it should not.
        foreach ($body as $statement) {
            $this->declare($statement);
        }
        foreach ($body as $statement) {
            $this->statement($statement);
        }
    }

    /** First pass over a top-level statement: what names it binds, and which of them are symbols. */
    private function declare(mixed $statement): void
    {
        if ($statement instanceof N\ExportNamedDeclaration || $statement instanceof N\ExportDefaultDeclaration) {
            $this->format = 'esm';
            $declaration = $statement->getDeclaration();
            if ($declaration instanceof N\Node) {
                $this->declare($declaration);
            }

            return;
        }
        if ($statement instanceof N\ImportDeclaration || $statement instanceof N\ExportAllDeclaration) {
            $this->format = 'esm';
        }
        $name = $statement instanceof N\FunctionDeclaration || $statement instanceof N\ClassDeclaration ? self::nameOf($statement->getId()) : null;
        if ($statement instanceof N\FunctionDeclaration && $name !== null) {
            $this->topSymbols[$name] = $this->addSymbol('function', $name, null, $statement, $this->functionMeta($statement));

            return;
        }
        if ($statement instanceof N\ClassDeclaration && $name !== null) {
            $this->topSymbols[$name] = $this->addSymbol('class', $name, null, $statement, []);

            return;
        }
        if ($statement instanceof N\VariableDeclaration) {
            foreach ($statement->getDeclarations() as $declarator) {
                $this->declareVariable($declarator, $statement->getKind() === 'const');
            }
        }
    }

    private function declareVariable(N\VariableDeclarator $declarator, bool $const): void
    {
        $id = $declarator->getId();
        $init = self::unwrap($declarator->getInit());
        if ($id instanceof N\Identifier) {
            $name = $id->getName();
            if ($init instanceof N\FunctionExpression || $init instanceof N\ArrowFunctionExpression) {
                $this->topSymbols[$name] = $this->addSymbol('function', $name, null, $declarator, $this->functionMeta($init));

                return;
            }
            if ($init instanceof N\ClassExpression) {
                $this->topSymbols[$name] = $this->addSymbol('class', $name, null, $declarator, []);

                return;
            }
            $required = $this->requireOf($init);
            if ($required !== null) {
                [$spec, $member] = $required;
                $this->topBindings[$name] = ['spec' => $spec, 'imported' => $member ?? '*', 'const' => $const, 'line' => self::line($declarator)];

                return;
            }
            $this->topValues[$name] = true;

            return;
        }
        // const { a, b: c } = require('./x')
        $required = $this->requireOf($init);
        if ($id instanceof N\ObjectPattern && $required !== null && $required[1] === null) {
            foreach ($id->getProperties() as $property) {
                if ($property instanceof N\Property && ! $property->getComputed() && $property->getValue() instanceof N\Identifier) {
                    $imported = self::propertyName($property->getKey());
                    if ($imported !== null) {
                        $local = $property->getValue()->getName();
                        $this->topBindings[$local] = ['spec' => $required[0], 'imported' => $imported, 'const' => $const, 'line' => self::line($declarator)];
                    }
                }
            }

            return;
        }
        foreach (self::patternNames($id) as $name) {
            $this->topValues[$name] = true;
        }
    }

    /** Second pass over a top-level statement: imports, exports, symbol bodies and calls. */
    private function statement(mixed $statement): void
    {
        if ($statement instanceof N\ImportDeclaration) {
            $spec = self::stringValue($statement->getSource());
            if ($spec === null) {
                return;
            }
            $this->imports[] = ['spec' => $spec, 'line' => self::line($statement), 'kind' => 'import'];
            foreach ($statement->getSpecifiers() as $specifier) {
                $local = $specifier->getLocal()->getName();
                $imported = match (true) {
                    $specifier instanceof N\ImportDefaultSpecifier => 'default',
                    $specifier instanceof N\ImportNamespaceSpecifier => '*',
                    $specifier instanceof N\ImportSpecifier => self::moduleName($specifier->getImported()) ?? $local,
                    default => $local,
                };
                $this->topBindings[$local] = ['spec' => $spec, 'imported' => $imported, 'const' => true, 'line' => self::line($statement)];
            }

            return;
        }
        if ($statement instanceof N\ExportAllDeclaration) {
            $spec = self::stringValue($statement->getSource());
            if ($spec !== null) {
                $this->imports[] = ['spec' => $spec, 'line' => self::line($statement), 'kind' => 'reexport'];
                $as = self::moduleName($statement->getExported());
                $this->reexports[] = ['spec' => $spec, 'names' => $as !== null ? [$as => '*'] : '*'];
            }

            return;
        }
        if ($statement instanceof N\ExportNamedDeclaration) {
            $declaration = $statement->getDeclaration();
            if ($declaration instanceof N\Node) {
                foreach ($this->declaredNames($declaration) as $name) {
                    $this->exports[$name] = ['local' => $name];
                }
                $this->statement($declaration);

                return;
            }
            $spec = self::stringValue($statement->getSource());
            $names = [];
            foreach ($statement->getSpecifiers() as $specifier) {
                $local = self::moduleName($specifier->getLocal());
                $exported = self::moduleName($specifier->getExported());
                if ($local === null || $exported === null) {
                    continue;
                }
                if ($spec !== null) {
                    $names[$exported] = $local;
                } else {
                    $this->exports[$exported] = ['local' => $local];
                }
            }
            if ($spec !== null) {
                $this->imports[] = ['spec' => $spec, 'line' => self::line($statement), 'kind' => 'reexport'];
                $this->reexports[] = ['spec' => $spec, 'names' => $names];
            }

            return;
        }
        if ($statement instanceof N\ExportDefaultDeclaration) {
            $declaration = $statement->getDeclaration();
            $name = $declaration instanceof N\FunctionDeclaration || $declaration instanceof N\ClassDeclaration ? self::nameOf($declaration->getId()) : null;
            if ($name !== null) {
                $this->exports['default'] = ['local' => $name];
                $this->statement($declaration);

                return;
            }
            $this->exports['default'] = $this->exportedValue('default', $declaration, $statement);

            return;
        }
        $name = $statement instanceof N\FunctionDeclaration || $statement instanceof N\ClassDeclaration ? self::nameOf($statement->getId()) : null;
        if ($statement instanceof N\FunctionDeclaration && $name !== null) {
            $this->symbolBody($this->topSymbols[$name] ?? null, $statement);

            return;
        }
        if ($statement instanceof N\ClassDeclaration && $name !== null) {
            $this->classBody($name, $statement, $statement);

            return;
        }
        if ($statement instanceof N\VariableDeclaration) {
            foreach ($statement->getDeclarations() as $declarator) {
                $this->topDeclarator($declarator, $statement->getKind() === 'const');
            }

            return;
        }
        if ($statement instanceof N\ExpressionStatement) {
            $expression = self::unwrap($statement->getExpression());
            if ($expression instanceof N\AssignmentExpression && $expression->getOperator() === '=' && $this->moduleAssignment($expression, $statement)) {
                return;
            }
            if ($expression instanceof N\CallExpression && $this->registration($expression)) {
                return;
            }
        }
        if ($statement instanceof N\IfStatement) {
            $this->conditional($statement);

            return;
        }
        $this->walk($statement);
    }

    /**
     * A top-level `if`: what it registers with Express is read, marked with the condition it
     * runs under (`!(...)` for the `else`), and everything else is walked as before.
     */
    private function conditional(N\IfStatement $if): void
    {
        $condition = $if->getTest();
        $this->walk($condition);
        $test = $condition instanceof N\Node ? self::clipped($this->sourceOf($condition)) : '?';
        foreach ([[$if->getConsequent(), $test], [$if->getAlternate(), '!('.$test.')']] as [$branch, $when]) {
            if (! $branch instanceof N\Node) {
                continue;
            }
            $this->conditions[] = $when;
            foreach ($branch instanceof N\BlockStatement ? $branch->getBody() : [$branch] as $inner) {
                $expression = $inner instanceof N\ExpressionStatement ? self::unwrap($inner->getExpression()) : null;
                if ($inner instanceof N\IfStatement) {
                    $this->conditional($inner);
                } elseif (! ($expression instanceof N\CallExpression && $this->registration($expression))) {
                    $this->walk($inner);
                }
            }
            array_pop($this->conditions);
        }
    }

    private static function clipped(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', trim($text));

        return strlen($text) > 80 ? substr($text, 0, 77).'...' : $text;
    }

    private function topDeclarator(N\VariableDeclarator $declarator, bool $const = false): void
    {
        $id = $declarator->getId();
        $init = self::unwrap($declarator->getInit());
        if ($id instanceof N\Identifier && $init instanceof N\CallExpression) {
            $made = $this->expressFactory($init);
            if ($made !== null) {
                $this->expressObjects[$id->getName()] = $made;
            } elseif ($const && ! $init instanceof N\NewExpression && $this->requireOf($init) === null) {
                $this->topCalls[$id->getName()] = $this->handlerArg($init, null);
            }
        }
        if ($id instanceof N\Identifier && $const && ($text = self::stringValue($init)) !== null) {
            $this->topStrings[$id->getName()] = $text;
        }
        if ($id instanceof N\Identifier && $const && $init instanceof N\ArrayExpression) {
            $this->topArrays[$id->getName()] = $init;
        }
        if ($id instanceof N\Identifier && isset($this->topSymbols[$id->getName()])) {
            $name = $id->getName();
            if ($init instanceof N\ClassExpression) {
                $this->classBody($name, $init, $declarator);
            } elseif ($init instanceof N\Node) {
                $this->symbolBody($this->topSymbols[$name], $init);
            }

            return;
        }
        if ($id instanceof N\Identifier && $init instanceof N\NewExpression) {
            $class = $this->reference(self::unwrap($init->getCallee()));
            if ($class !== null) {
                $this->topInstances[$id->getName()] = $class;
            }
        }
        if ($init instanceof N\Node) {
            $this->walk($init);
        }
    }

    /**
     * `module.exports = ...`, `module.exports.name = ...` and `exports.name = ...`. False when the
     * assignment is something else, which is then walked like any other statement.
     */
    private function moduleAssignment(N\AssignmentExpression $assignment, N\Node $statement): bool
    {
        $left = $assignment->getLeft();
        $right = self::unwrap($assignment->getRight());
        if (self::isModuleExports($left)) {
            if ($this->format === 'script') {
                $this->format = 'cjs';
            }
            if ($right instanceof N\ObjectExpression) {
                $this->moduleValue = ['object' => true];
                foreach ($right->getProperties() as $property) {
                    if (! $property instanceof N\Property || $property->getComputed()) {
                        if ($property instanceof N\Node) {
                            $this->walk($property);
                        }

                        continue;
                    }
                    $name = self::propertyName($property->getKey());
                    if ($name === null) {
                        continue;
                    }
                    $this->exports[$name] = $this->exportedValue($name, $property->getValue(), $property);
                }

                return true;
            }
            $this->moduleValue = $this->exportedValue('default', $right, $statement);
            $this->exports['default'] = $this->moduleValue;

            return true;
        }
        $name = $left instanceof N\MemberExpression ? $this->exportsMember($left) : null;
        if ($name === null) {
            return false;
        }
        if ($this->format === 'script') {
            $this->format = 'cjs';
        }
        $this->exports[$name] = $this->exportedValue($name, $right, $statement);

        return true;
    }

    /**
     * What an export holds: a symbol it defines in place (named after the export, unless the
     * function or class names itself), a local name, an import, or a value with no symbol behind it.
     *
     * @return array<string,mixed>
     */
    private function exportedValue(string $exportName, mixed $value, N\Node $at): array
    {
        $value = self::unwrap($value);
        if ($value instanceof N\FunctionExpression || $value instanceof N\ArrowFunctionExpression || $value instanceof N\FunctionDeclaration) {
            $name = $value instanceof N\ArrowFunctionExpression ? $exportName : (self::nameOf($value->getId()) ?? $exportName);
            if (! isset($this->topSymbols[$name])) {
                $this->topSymbols[$name] = $this->addSymbol('function', $name, null, $at, $this->functionMeta($value));
            }
            $this->symbolBody($this->topSymbols[$name], $value);

            return ['symbol' => $this->topSymbols[$name]];
        }
        if ($value instanceof N\ClassExpression || $value instanceof N\ClassDeclaration) {
            $name = self::nameOf($value->getId()) ?? $exportName;
            if (! isset($this->topSymbols[$name])) {
                $this->topSymbols[$name] = $this->addSymbol('class', $name, null, $at, []);
            }
            $this->classBody($name, $value, $at);

            return ['symbol' => $this->topSymbols[$name]];
        }
        if ($value instanceof N\Identifier) {
            return ['local' => $value->getName()];
        }
        $required = $this->requireOf($value);
        if ($required !== null) {
            $this->walk($value);

            return ['binding' => ['spec' => $required[0], 'imported' => $required[1] ?? '*', 'const' => true, 'line' => self::line($at)]];
        }
        if ($value instanceof N\Node) {
            $this->walk($value);
        }

        return ['value' => true];
    }

    /** @return array<string, array<string,mixed>> */
    private function resolvedExports(): array
    {
        $resolved = [];
        foreach ($this->exports as $name => $export) {
            $resolved[$name] = $this->resolveLocal($export);
        }

        return $resolved;
    }

    /** @return ?array<string,mixed> */
    private function resolvedModuleValue(): ?array
    {
        return $this->moduleValue === null ? null : $this->resolveLocal($this->moduleValue);
    }

    /**
     * A local name an export points at, turned into what it is: a symbol, an import passed on,
     * or a value.
     *
     * @param  array<string,mixed>  $export
     * @return array<string,mixed>
     */
    private function resolveLocal(array $export): array
    {
        if (! isset($export['local'])) {
            return $export;
        }
        $local = (string) $export['local'];
        if (isset($this->topSymbols[$local])) {
            return ['symbol' => $this->topSymbols[$local]];
        }
        if (isset($this->topBindings[$local])) {
            return ['binding' => $this->topBindings[$local]];
        }

        return ['value' => true, 'local' => $local];
    }

    /**
     * What an `express()`-family call makes: `app` for `express()`, `router` for
     * `express.Router()` and `Router()` taken from the package, or null for any other call.
     */
    private function expressFactory(N\CallExpression $call): ?string
    {
        $callee = self::unwrap($call->getCallee());
        if ($callee instanceof N\CallExpression) {
            return $this->requireCall($callee) === 'express' ? 'app' : null;
        }
        if ($callee instanceof N\Identifier) {
            $binding = $this->expressBinding($callee);

            return match ($binding) {
                '*', 'default' => 'app',
                'Router' => 'router',
                default => null,
            };
        }
        if (! $callee instanceof N\MemberExpression || $callee->getComputed() || self::propertyName($callee->getProperty()) !== 'Router') {
            return null;
        }
        $object = self::unwrap($callee->getObject());
        if ($object instanceof N\CallExpression) {
            return $this->requireCall($object) === 'express' ? 'router' : null;
        }

        return in_array($this->expressBinding($object), ['*', 'default'], true) ? 'router' : null;
    }

    /** What a name imports from the `express` package (`*`, `default`, `Router`), or null. */
    private function expressBinding(mixed $node): ?string
    {
        if (! $node instanceof N\Identifier) {
            return null;
        }
        $found = $this->lookup($node->getName());
        $binding = is_array($found) ? ($found['binding'] ?? null) : null;

        return is_array($binding) && $binding['spec'] === 'express' ? (string) $binding['imported'] : null;
    }

    /**
     * `router.get('/x', ...)`, `app.use('/api', ...)`, `router.route('/x').get(...).post(...)`
     * and the same chained, on an app or router this module made: each one recorded with its
     * path and what it is given, in order. False when the statement is anything else, which is
     * then walked like any other.
     */
    private function registration(N\CallExpression $call): bool
    {
        $chain = [];
        $node = $call;
        while ($node instanceof N\CallExpression && ! $node instanceof N\NewExpression) {
            $callee = self::unwrap($node->getCallee());
            if (! $callee instanceof N\MemberExpression || $callee->getComputed()) {
                return false;
            }
            $method = self::propertyName($callee->getProperty());
            if ($method === null) {
                return false;
            }
            array_unshift($chain, [strtolower($method), $node]);
            $node = self::unwrap($callee->getObject());
        }
        if (! $node instanceof N\Identifier || ! isset($this->expressObjects[$node->getName()])) {
            return false;
        }
        $on = $node->getName();

        // Read the whole chain before recording any of it: one call that is not a registration
        // (`app.get('setting')`, `router.param(...)`) leaves the statement to the plain walk.
        $route = false;
        foreach ($chain as $i => [$method, $at]) {
            $arguments = $at->getArguments();
            if ($method === 'route') {
                if ($route || $i !== 0 || count($arguments) !== 1) {
                    return false;
                }
                $route = true;

                continue;
            }
            if ($method === 'use') {
                if ($route || $arguments === []) {
                    return false;
                }

                continue;
            }
            if (! in_array($method, self::ROUTE_METHODS, true) || count($arguments) < ($route ? 1 : 2)) {
                return false;
            }
        }

        $routePath = [null, null];
        foreach ($chain as [$method, $at]) {
            $arguments = $at->getArguments();
            if ($method === 'route') {
                $routePath = $this->pathOf($arguments[0]);

                continue;
            }
            [$path, $pathText] = $routePath;
            if ($method !== 'use' && ! $route) {
                [$path, $pathText] = $this->pathOf($arguments[0]);
                $arguments = array_slice($arguments, 1);
            } elseif ($method === 'use' && $this->isPathArgument($arguments[0])) {
                [$path, $pathText] = $this->pathOf($arguments[0]);
                $arguments = array_slice($arguments, 1);
            }
            $context = ['on' => $on, 'method' => $method, 'path' => $path];
            $handlers = [];
            foreach ($this->flattened($arguments) as $argument) {
                $handlers[] = $this->handlerArg($argument, $context);
            }
            $this->registrations[] = array_filter([
                'on' => $on,
                'method' => $method,
                'path' => $path,
                'path_text' => $pathText,
                'line' => self::line($at),
                'args' => $handlers,
                'when' => $this->conditions === [] ? null : $this->conditions,
            ], static fn ($v): bool => $v !== null);
        }

        return true;
    }

    /**
     * Express flattens arrays of handlers at any depth (`[requireUser, requireRight('x')]`), so
     * each one is read as an argument of its own; so is an array a top-level const holds, given
     * as it is (`guard`) or spread (`...guard`). A spread of anything else stays a SpreadElement,
     * which the routes report: what it holds is only known at runtime.
     *
     * @param  array<int, mixed>  $arguments
     * @return list<mixed>
     */
    private function flattened(array $arguments, int $depth = 0): array
    {
        $flat = [];
        foreach ($arguments as $argument) {
            $plain = self::unwrap($argument);
            $spread = $plain instanceof N\SpreadElement;
            if ($spread) {
                $plain = self::unwrap($plain->getArgument());
            }
            if ($plain instanceof N\Identifier && isset($this->topArrays[$plain->getName()]) && $depth < 8) {
                $plain = $this->topArrays[$plain->getName()];
            }
            if ($plain instanceof N\ArrayExpression && $depth < 8) {
                array_push($flat, ...$this->flattened(array_values(array_filter($plain->getElements(), static fn ($e): bool => $e !== null)), $depth + 1));
            } else {
                $flat[] = $spread ? self::unwrap($argument) : $argument;
            }
        }

        return $flat;
    }

    /** Whether the first argument of `use()` is the path it mounts on (also an array of paths), not a handler. */
    private function isPathArgument(mixed $node): bool
    {
        $node = self::unwrap($node);
        if ($node instanceof N\Identifier && isset($this->topArrays[$node->getName()])) {
            $node = $this->topArrays[$node->getName()];
        }
        if ($node instanceof N\ArrayExpression) {
            $elements = $node->getElements();
            foreach ($elements as $element) {
                $element = self::unwrap($element);
                if (! $element instanceof N\StringLiteral && ! $element instanceof N\TemplateLiteral && ! $element instanceof N\RegExpLiteral) {
                    return false;
                }
            }

            return $elements !== [];
        }

        return $node instanceof N\StringLiteral || $node instanceof N\TemplateLiteral
            || $node instanceof N\RegExpLiteral || ($node instanceof N\Identifier && isset($this->topStrings[$node->getName()]));
    }

    /**
     * A registration's path: the string, also one a top-level const holds, or null with the
     * source when it is only known at runtime (a variable, an array of paths, a regular expression).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function pathOf(mixed $node): array
    {
        $node = self::unwrap($node);
        $text = self::stringValue($node);
        if ($text === null && $node instanceof N\Identifier) {
            $text = $this->topStrings[$node->getName()] ?? null;
        }
        if ($text !== null) {
            return [$text, null];
        }

        return [null, $node instanceof N\Node ? $this->sourceOf($node) : null];
    }

    /**
     * What a registration is given, described so the routes can be put together across modules
     * later: a function written in place (which becomes a symbol of its own, so the calls in it
     * belong to it and not to the module), a name of this module or an import, a router, a call
     * (`wrap(fn)`, `requireRight('x')`) with its string arguments and what it is given, or
     * just its source. With a null context nothing is recorded: the description of a top-level
     * const's call, read once more when a registration names the const.
     *
     * @param  ?array{on: string, method: string, path: ?string}  $context
     * @return array<string,mixed>
     */
    private function handlerArg(mixed $node, ?array $context): array
    {
        $node = self::unwrap($node);
        if ($node instanceof N\SpreadElement) {
            // `...rights.guards`: handlers only known at runtime (a const array of the module is
            // expanded before it gets here).
            $this->walk($node->getArgument());

            return ['spread' => true, 'text' => self::clipped($this->sourceOf($node))];
        }
        if ($node instanceof N\FunctionExpression || $node instanceof N\ArrowFunctionExpression) {
            if ($context === null) {
                return ['unnamed' => true, 'text' => 'function'];
            }
            $key = $this->addSymbol('function', $this->inlineName($context), null, $node, [...$this->functionMeta($node), 'inline' => true]);
            $this->symbolBody($key, $node);

            return ['fn' => $key, 'text' => 'function'];
        }
        if ($node instanceof N\Identifier) {
            $name = $node->getName();
            if (isset($this->expressObjects[$name])) {
                return ['router' => $name, 'text' => $name];
            }
            if (isset($this->topCalls[$name])) {
                return ['const' => $name, 'value' => $this->topCalls[$name], 'text' => $name];
            }

            return [...($this->reference($node) ?? []), 'text' => $name];
        }
        if ($node instanceof N\MemberExpression && ! $node->getComputed()) {
            return [...($this->target($node) ?? []), 'text' => self::calleeText($node)];
        }
        if ($node instanceof N\CallExpression && ! $node instanceof N\NewExpression) {
            $spec = $this->requireCall($node);
            if ($spec !== null) {
                if ($context !== null) {
                    $this->imports[] = ['spec' => $spec, 'line' => self::line($node), 'kind' => 'require'];
                }

                return ['binding' => ['spec' => $spec, 'imported' => '*', 'const' => true, 'line' => self::line($node)], 'text' => $this->sourceOf($node)];
            }
            $callee = self::unwrap($node->getCallee());
            $target = $this->target($callee);
            if ($context !== null) {
                if ($target !== null) {
                    $this->calls[] = ['from' => $this->from, 'target' => $target, 'line' => self::line($node), 'new' => false, 'expr' => self::calleeText($callee)];
                }
                if ($callee instanceof N\MemberExpression) {
                    $this->walk($callee->getObject());
                } elseif (! $callee instanceof N\Identifier) {
                    $this->walk($callee);
                }
            }
            $strings = [];
            $arguments = [];
            $texts = [];
            foreach ($node->getArguments() as $argument) {
                $string = self::stringValue($argument);
                $strings[] = $string;
                $arguments[] = $described = $this->handlerArg($argument, $context);
                $plain = self::unwrap($argument);
                $texts[] = match (true) {
                    $string !== null => json_encode($string, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $plain instanceof N\ObjectExpression => '{...}',
                    $plain instanceof N\ArrayExpression => '[...]',
                    default => (string) ($described['text'] ?? '...'),
                };
            }

            // `wrap(function)`, `requireRight("x", {...})`: what the call is, not its whole source.
            return array_filter([
                'call' => $target,
                'callee' => self::calleeText($callee),
                'strings' => $strings,
                'args' => $arguments,
                'text' => self::calleeText($callee).'('.implode(', ', $texts).')',
            ], static fn ($v): bool => $v !== null);
        }
        if ($context !== null) {
            $this->walk($node);
        }

        return ['text' => $node instanceof N\Node ? $this->sourceOf($node) : ''];
    }

    /**
     * The name of a function written in place in a registration: where it was registered
     * (`router.get /staff/:id`), and ` (2)`, ` (3)` for the next ones with the same.
     *
     * @param  array{on: string, method: string, path: ?string}  $context
     */
    private function inlineName(array $context): string
    {
        $base = $context['on'].'.'.$context['method'].($context['path'] !== null && $context['path'] !== '' ? ' '.$context['path'] : '');
        $count = ($this->inlineNames[$base] ?? 0) + 1;
        $this->inlineNames[$base] = $count;

        return $count === 1 ? $base : $base.' ('.$count.')';
    }

    private function symbolBody(?string $key, mixed $function): void
    {
        [$from, $class, $super] = [$this->from, $this->className, $this->superName];
        $this->from = $key;
        $this->className = null;
        $this->superName = null;
        $this->walk($function);
        [$this->from, $this->className, $this->superName] = [$from, $class, $super];
    }

    private function classBody(string $name, N\Class_ $class, N\Node $at): void
    {
        $classKey = $this->topSymbols[$name] ?? self::classKey($this->path, $name);
        $parent = self::unwrap($class->getSuperClass());
        if ($parent instanceof N\Node) {
            // A parent this file cannot name (a global such as EventTarget, a call) still is one:
            // a method missing from the class may be inherited from it.
            $this->extends[] = ['class' => $classKey, 'line' => self::line($at), 'parent' => $this->reference($parent) ?? ['unknown' => true]];
        }
        if ($parent instanceof N\Node) {
            $this->walk($parent);
        }

        [$from, $outerClass, $outerSuper] = [$this->from, $this->className, $this->superName];
        $this->className = $name;
        $this->superName = $parent instanceof N\Identifier ? $parent->getName() : null;
        foreach ($class->getBody()->getBody() as $member) {
            $isMethod = $member instanceof N\MethodDefinition;
            $value = $member instanceof N\MethodDefinition || $member instanceof N\PropertyDefinition ? self::unwrap($member->getValue()) : null;
            $isFunctionField = $member instanceof N\PropertyDefinition
                && ($value instanceof N\ArrowFunctionExpression || $value instanceof N\FunctionExpression);
            $methodName = ($isMethod || $isFunctionField) && ! $member->getComputed() ? self::propertyName($member->getKey()) : null;
            if ($methodName !== null) {
                $meta = $this->functionMeta($value);
                if ($member->getStatic()) {
                    $meta['static'] = true;
                }
                if ($isMethod && in_array($member->getKind(), ['get', 'set'], true)) {
                    $meta['accessor'] = $member->getKind();
                }
                $this->from = $this->addSymbol('method', $methodName, $name, $member, $meta);
            } else {
                $this->from = $classKey;
                if ($member instanceof N\PropertyDefinition && ! $member->getComputed() && ($field = self::propertyName($member->getKey())) !== null) {
                    $this->fields[$name][$field] = true;
                }
            }
            $this->walk($member);
        }
        [$this->from, $this->className, $this->superName] = [$from, $outerClass, $outerSuper];
    }

    /**
     * Calls, inline requires and the function scopes a subtree opens. Each call is recorded once,
     * for the expression it calls; its arguments and the object it is called on are walked for
     * the calls inside them.
     */
    private function walk(mixed $node): void
    {
        if (! $node instanceof N\Node) {
            return;
        }
        if ($node instanceof N\Function_) {
            $this->scopes[] = $this->functionScope($node);
            foreach ($node->getParams() as $param) {
                $this->walk($param);
            }
            $this->walk($node->getBody());
            array_pop($this->scopes);

            return;
        }
        if ($node instanceof N\ClassExpression || ($node instanceof N\ClassDeclaration && $this->scopes !== [])) {
            // A class inside a function is not a symbol of the module; its `this` is not the
            // enclosing class's either.
            [$class, $super] = [$this->className, $this->superName];
            $this->className = null;
            $this->superName = null;
            foreach (Utils::getExpandedNodeProperties($node) as $child) {
                $this->walk($child instanceof N\Node ? $child : null);
            }
            [$this->className, $this->superName] = [$class, $super];

            return;
        }
        if ($node instanceof N\VariableDeclarator && $this->scopes !== []) {
            $this->localDeclarator($node);
        }
        // `this.onTick = onTick`: a field, which may hold a function the class calls later.
        if ($node instanceof N\AssignmentExpression && $this->className !== null) {
            $left = self::unwrap($node->getLeft());
            if ($left instanceof N\MemberExpression && ! $left->getComputed() && self::unwrap($left->getObject()) instanceof N\ThisExpression) {
                $field = self::propertyName($left->getProperty());
                if ($field !== null) {
                    $this->fields[$this->className][$field] = true;
                }
            }
        }
        // NewExpression is a CallExpression in Peast.
        if ($node instanceof N\CallExpression) {
            $this->call($node);

            return;
        }
        if ($node instanceof N\ImportExpression) {
            $spec = self::stringValue($node->getSource());
            if ($spec !== null) {
                $this->imports[] = ['spec' => $spec, 'line' => self::line($node), 'kind' => 'dynamic'];
            } else {
                $this->dynamicImports[] = ['line' => self::line($node), 'source' => $this->sourceOf($node)];
            }
        }
        foreach (Utils::getExpandedNodeProperties($node) as $child) {
            $this->walk($child instanceof N\Node ? $child : null);
        }
    }

    /** `const x = require('./y')` or `const q = new Queue()` inside a function: what x stands for there. */
    private function localDeclarator(N\VariableDeclarator $declarator): void
    {
        $id = $declarator->getId();
        $init = self::unwrap($declarator->getInit());
        $scope = count($this->scopes) - 1;
        if ($id instanceof N\Identifier && $init instanceof N\CallExpression && ! $init instanceof N\NewExpression && ($kind = $this->expressFactory($init)) !== null) {
            // `const r = express.Router()` inside a function: what it registers is not placed.
            $this->scopes[$scope][$id->getName()] = ['express' => $kind];

            return;
        }
        $required = $this->requireOf($init);
        if ($id instanceof N\Identifier && $required !== null) {
            $this->scopes[$scope][$id->getName()] = ['binding' => ['spec' => $required[0], 'imported' => $required[1] ?? '*', 'const' => true, 'line' => self::line($declarator)]];

            return;
        }
        if ($id instanceof N\ObjectPattern && $required !== null && $required[1] === null) {
            foreach ($id->getProperties() as $property) {
                if ($property instanceof N\Property && ! $property->getComputed() && $property->getValue() instanceof N\Identifier) {
                    $imported = self::propertyName($property->getKey());
                    if ($imported !== null) {
                        $this->scopes[$scope][$property->getValue()->getName()] = ['binding' => ['spec' => $required[0], 'imported' => $imported, 'const' => true, 'line' => self::line($declarator)]];
                    }
                }
            }

            return;
        }
        if ($id instanceof N\Identifier && $init instanceof N\NewExpression) {
            $class = $this->reference(self::unwrap($init->getCallee()));
            if ($class !== null) {
                $this->scopes[$scope][$id->getName()] = ['instance' => $class];
            }
        }
    }

    private function call(N\CallExpression $call): void
    {
        $callee = self::unwrap($call->getCallee());
        $isNew = $call instanceof N\NewExpression;
        $line = self::line($call);
        if (! $isNew) {
            $this->missedRegistration($call);
        }

        $required = $isNew ? null : $this->requireCall($call);
        if ($required !== null) {
            $this->imports[] = ['spec' => $required, 'line' => $line, 'kind' => 'require'];
        } elseif ($callee instanceof N\Identifier && $callee->getName() === 'require' && ! $isNew && $this->lookup('require') === false) {
            $this->dynamicImports[] = ['line' => $line, 'source' => $this->sourceOf($call)];
        } else {
            $target = $this->target($callee);
            if ($target !== null) {
                $this->calls[] = ['from' => $this->from, 'target' => $target, 'line' => $line, 'new' => $isNew, 'expr' => self::calleeText($callee)];
            }
        }

        if ($callee instanceof N\MemberExpression) {
            $this->walk($callee->getObject());
            if ($callee->getComputed()) {
                $this->walk($callee->getProperty());
            }
        } elseif (! $callee instanceof N\Identifier) {
            $this->walk($callee);
        }
        foreach ($call->getArguments() as $argument) {
            $this->walk($argument);
        }
    }

    /**
     * A call that registers a route or a middleware but is not a statement at the top of the
     * module: inside a function (`function setup() { app.post(...) }`, a callback of `forEach`),
     * in a loop, or on a router a function makes and returns. Express only runs it when that code
     * runs, which this reading cannot tell, so it is kept to be reported, never made a route.
     * Whether the name is an app or router of the module is only known once the module is read.
     */
    private function missedRegistration(N\CallExpression $call): void
    {
        $chain = [];
        $node = $call;
        while ($node instanceof N\CallExpression && ! $node instanceof N\NewExpression) {
            $callee = self::unwrap($node->getCallee());
            if (! $callee instanceof N\MemberExpression || $callee->getComputed()) {
                return;
            }
            $method = self::propertyName($callee->getProperty());
            if ($method === null) {
                return;
            }
            array_unshift($chain, [strtolower($method), $node]);
            $node = self::unwrap($callee->getObject());
        }
        if (! $node instanceof N\Identifier || $chain === []) {
            return;
        }
        $name = $node->getName();
        $local = false;
        for ($i = count($this->scopes) - 1; $i >= 0; $i--) {
            if (array_key_exists($name, $this->scopes[$i])) {
                $entry = $this->scopes[$i][$name];
                if (! is_array($entry) || ! isset($entry['express'])) {
                    return;
                }
                $local = true;
                break;
            }
        }
        [$method, $at] = $chain[count($chain) - 1];
        $count = count($at->getArguments());
        $route = $chain[0][0] === 'route';
        if (! ($method === 'use' && ! $route && $count >= 1) && ! (in_array($method, self::ROUTE_METHODS, true) && $count >= ($route ? 1 : 2))) {
            return;
        }
        $first = $route ? ($chain[0][1]->getArguments()[0] ?? null) : ($method === 'use' ? null : ($at->getArguments()[0] ?? null));
        [$path, $pathText] = $first !== null ? $this->pathOf($first) : [null, null];
        $this->missed[] = [
            'on' => $name,
            'local' => $local,
            'method' => $method,
            'path' => $path ?? $pathText,
            'line' => self::line($at),
            'text' => self::clipped($this->sourceOf($call)),
        ];
    }

    /**
     * What a callee names, as far as this file can say: a symbol of its own, an import (and a
     * member of it), a method of the class it is in, or one of a class an instance was made from.
     *
     * @return ?array<string,mixed>
     */
    private function target(mixed $callee): ?array
    {
        if ($callee instanceof N\Identifier) {
            return $this->reference($callee);
        }
        if (! $callee instanceof N\MemberExpression) {
            return null;
        }
        $property = $callee->getComputed() ? self::stringValue($callee->getProperty()) : self::propertyName($callee->getProperty());
        if ($property === null) {
            return null;
        }
        $object = self::unwrap($callee->getObject());
        if ($object instanceof N\ThisExpression) {
            return $this->className !== null ? ['this' => $this->className, 'member' => $property] : null;
        }
        if ($object instanceof N\Super) {
            return $this->superName !== null ? ['super' => $this->superName, 'class' => $this->className, 'member' => $property] : null;
        }
        if ($object instanceof N\CallExpression) {
            $spec = $this->requireCall($object);

            return $spec !== null ? ['binding' => ['spec' => $spec, 'imported' => '*', 'const' => true, 'line' => self::line($object)], 'member' => $property] : null;
        }
        if (! $object instanceof N\Identifier) {
            return null;
        }
        $found = $this->lookup($object->getName());
        if (is_array($found) && isset($found['instance'])) {
            return ['instance' => $found['instance'], 'member' => $property];
        }
        $reference = $this->reference($object);

        return $reference === null ? null : [...$reference, 'member' => $property];
    }

    /**
     * What a bare name refers to: a symbol of this module, an import, or nothing this file can
     * name (a local, a parameter, a global).
     *
     * @return ?array<string,mixed>
     */
    private function reference(mixed $node): ?array
    {
        if (! $node instanceof N\Identifier) {
            return null;
        }
        $found = $this->lookup($node->getName());
        if (! is_array($found)) {
            return null;
        }
        if (isset($found['symbol'])) {
            return ['symbol' => $found['symbol']];
        }
        if (isset($found['binding'])) {
            return ['binding' => $found['binding']];
        }

        return null;
    }

    /**
     * The innermost binding of a name: false when nothing binds it (a global), null when a scope
     * binds it to something unknown, or what it is.
     *
     * @return false|null|array<string,mixed>
     */
    private function lookup(string $name): false|null|array
    {
        for ($i = count($this->scopes) - 1; $i >= 0; $i--) {
            if (array_key_exists($name, $this->scopes[$i])) {
                return $this->scopes[$i][$name];
            }
        }
        if (isset($this->topSymbols[$name])) {
            return ['symbol' => $this->topSymbols[$name]];
        }
        if (isset($this->topBindings[$name])) {
            return ['binding' => $this->topBindings[$name]];
        }
        if (isset($this->topInstances[$name])) {
            return ['instance' => $this->topInstances[$name]];
        }
        if (isset($this->topValues[$name])) {
            return null;
        }

        return false;
    }

    /**
     * Every name a function binds in its own body (parameters, var, let, const, function and
     * class declarations, catch parameters), without going into the functions inside it. Block
     * scope is not told apart: a name bound anywhere in the function hides the outer one in all
     * of it, which can only leave a call out, never point one at the wrong symbol.
     *
     * @return array<string, null>
     */
    private function functionScope(N\Function_ $function): array
    {
        $names = [];
        foreach ($function->getParams() as $param) {
            foreach (self::patternNames($param) as $name) {
                $names[$name] = null;
            }
        }
        $ownName = $function instanceof N\FunctionExpression ? self::nameOf($function->getId()) : null;
        if ($ownName !== null) {
            $names[$ownName] = null;
        }
        $stack = [$function->getBody()];
        while ($stack !== []) {
            $node = array_pop($stack);
            if (! $node instanceof N\Node) {
                continue;
            }
            if ($node instanceof N\VariableDeclarator) {
                foreach (self::patternNames($node->getId()) as $name) {
                    $names[$name] = null;
                }
            } elseif ($node instanceof N\FunctionDeclaration || $node instanceof N\ClassDeclaration) {
                $declared = self::nameOf($node->getId());
                if ($declared !== null) {
                    $names[$declared] = null;
                }
            } elseif ($node instanceof N\CatchClause && $node->getParam() !== null) {
                foreach (self::patternNames($node->getParam()) as $name) {
                    $names[$name] = null;
                }
            }
            if ($node instanceof N\Function_ || $node instanceof N\Class_) {
                continue;
            }
            foreach (Utils::getExpandedNodeProperties($node) as $child) {
                $stack[] = $child;
            }
        }

        return $names;
    }

    /** @return list<string> */
    private function declaredNames(mixed $declaration): array
    {
        $name = $declaration instanceof N\FunctionDeclaration || $declaration instanceof N\ClassDeclaration ? self::nameOf($declaration->getId()) : null;
        if ($name !== null) {
            return [$name];
        }
        if ($declaration instanceof N\VariableDeclaration) {
            $names = [];
            foreach ($declaration->getDeclarations() as $declarator) {
                $names = [...$names, ...self::patternNames($declarator->getId())];
            }

            return $names;
        }

        return [];
    }

    /**
     * `require('x')`, `require('x').member` and `await import('x')`: the specifier and the member
     * read off it. Null for anything else, and for a `require` the file rebinds itself.
     *
     * @return ?array{0: string, 1: ?string}
     */
    private function requireOf(mixed $node): ?array
    {
        $node = self::unwrap($node);
        if ($node instanceof N\AwaitExpression) {
            $node = self::unwrap($node->getArgument());
            if ($node instanceof N\ImportExpression) {
                $spec = self::stringValue($node->getSource());

                return $spec !== null ? [$spec, null] : null;
            }
        }
        if ($node instanceof N\CallExpression) {
            $spec = $this->requireCall($node);

            return $spec !== null ? [$spec, null] : null;
        }
        if ($node instanceof N\MemberExpression && ! $node->getComputed()) {
            $object = self::unwrap($node->getObject());
            $spec = $object instanceof N\CallExpression ? $this->requireCall($object) : null;
            $member = self::propertyName($node->getProperty());

            return $spec !== null && $member !== null ? [$spec, $member] : null;
        }

        return null;
    }

    private function requireCall(N\CallExpression $call): ?string
    {
        $callee = self::unwrap($call->getCallee());
        if (! $callee instanceof N\Identifier || $callee->getName() !== 'require' || $this->lookup('require') !== false) {
            return null;
        }
        $arguments = $call->getArguments();

        return count($arguments) === 1 ? self::stringValue($arguments[0]) : null;
    }

    private function exportsMember(N\MemberExpression $member): ?string
    {
        if ($member->getComputed()) {
            return null;
        }
        $object = self::unwrap($member->getObject());
        $isExports = ($object instanceof N\Identifier && $object->getName() === 'exports' && $this->lookup('exports') === false)
            || self::isModuleExports($object);

        return $isExports ? self::propertyName($member->getProperty()) : null;
    }

    private static function isModuleExports(mixed $node): bool
    {
        $node = self::unwrap($node);

        return $node instanceof N\MemberExpression && ! $node->getComputed()
            && self::unwrap($node->getObject()) instanceof N\Identifier && self::unwrap($node->getObject())->getName() === 'module'
            && self::propertyName($node->getProperty()) === 'exports';
    }

    /**
     * @param  array<string,mixed>  $meta
     */
    private function addSymbol(string $kind, string $name, ?string $class, N\Node $at, array $meta): string
    {
        $key = match ($kind) {
            'class' => self::classKey($this->path, $name),
            'method' => self::methodKey($this->path, (string) $class, $name),
            default => self::functionKey($this->path, $name),
        };
        foreach ($this->symbols as $symbol) {
            if ($symbol['kind'] === $kind && $symbol['name'] === $name && $symbol['class'] === $class) {
                return $key;
            }
        }
        $this->symbols[] = ['kind' => $kind, 'name' => $name, 'class' => $class, 'line' => self::line($at), 'meta' => $meta];

        return $key;
    }

    /** @return array<string,mixed> */
    private function functionMeta(mixed $function): array
    {
        if (! $function instanceof N\Function_) {
            return [];
        }
        $meta = ['params' => count($function->getParams())];
        if ($function->getAsync()) {
            $meta['async'] = true;
        }

        return $meta;
    }

    /** The source of a node, for the rare row that shows it: Peast counts positions in characters. */
    private function sourceOf(N\Node $node): string
    {
        $location = $node->getLocation();
        $start = $location->getStart()->getIndex();
        $text = (string) preg_replace('/\s+/', ' ', mb_substr($this->source, $start, $location->getEnd()->getIndex() - $start, 'UTF-8'));

        return mb_strlen($text, 'UTF-8') > 200 ? mb_substr($text, 0, 197, 'UTF-8').'...' : $text;
    }

    /** `db.query`, `this.flush`, `new Queue`'s `Queue`: what a call names, written from the tree. */
    private static function calleeText(mixed $node): string
    {
        $node = self::unwrap($node);

        return match (true) {
            $node instanceof N\Identifier => $node->getName(),
            $node instanceof N\ThisExpression => 'this',
            $node instanceof N\Super => 'super',
            $node instanceof N\MemberExpression => self::calleeText($node->getObject()).'.'.($node->getComputed()
                ? '['.(self::stringValue($node->getProperty()) ?? '...').']'
                : (self::propertyName($node->getProperty()) ?? '...')),
            $node instanceof N\CallExpression => self::calleeText($node->getCallee()).'()',
            default => '...',
        };
    }

    private static function unwrap(mixed $node): ?N\Node
    {
        while ($node instanceof N\ParenthesizedExpression || $node instanceof N\ChainExpression) {
            $node = $node->getExpression();
        }

        return $node instanceof N\Node ? $node : null;
    }

    /** The name of an identifier Peast may leave null (an anonymous function's id, an optional label). */
    private static function nameOf(mixed $identifier): ?string
    {
        return $identifier instanceof N\Identifier ? $identifier->getName() : null;
    }

    private static function line(N\Node $node): int
    {
        return $node->getLocation()->getStart()->getLine();
    }

    /** A string literal, or a template literal with nothing interpolated. */
    public static function stringValue(mixed $node): ?string
    {
        if ($node instanceof N\StringLiteral) {
            return (string) $node->getValue();
        }
        if ($node instanceof N\TemplateLiteral && $node->getExpressions() === []) {
            $quasis = $node->getQuasis();

            return count($quasis) === 1 ? (string) $quasis[0]->getValue() : null;
        }

        return null;
    }

    private static function propertyName(mixed $key): ?string
    {
        if ($key instanceof N\Identifier) {
            return $key->getName();
        }
        if ($key instanceof N\PrivateIdentifier) {
            return '#'.$key->getName();
        }

        return self::stringValue($key);
    }

    private static function moduleName(mixed $node): ?string
    {
        return $node instanceof N\Identifier ? $node->getName() : self::stringValue($node);
    }

    /** What a property of an object pattern binds: its value, or the rest element itself. */
    private static function patternTarget(mixed $property): mixed
    {
        return $property instanceof N\Property ? $property->getValue() : $property;
    }

    /** @return list<string> */
    private static function patternNames(mixed $pattern): array
    {
        if ($pattern instanceof N\Identifier) {
            return [$pattern->getName()];
        }
        if ($pattern instanceof N\AssignmentPattern) {
            return self::patternNames($pattern->getLeft());
        }
        if ($pattern instanceof N\RestElement) {
            return self::patternNames($pattern->getArgument());
        }
        if ($pattern instanceof N\ArrayPattern) {
            $names = [];
            foreach ($pattern->getElements() as $element) {
                $names = [...$names, ...self::patternNames($element)];
            }

            return $names;
        }
        if ($pattern instanceof N\ObjectPattern) {
            $names = [];
            foreach ($pattern->getProperties() as $property) {
                $names = [...$names, ...self::patternNames(self::patternTarget($property))];
            }

            return $names;
        }

        return [];
    }
}
