<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Syntax\Node as N;

/**
 * One parsed script module, with what the readers of this namespace ask of it: the names it binds
 * at its top level (functions, constants, classes), what it imports and from where, and what it
 * exports under which name. Nothing here follows an import: `ScriptModules` does.
 */
final class ScriptModule
{
    /** @var array<string, N\Node> top-level name => its function, class or the value it is given */
    public array $top = [];

    /** @var array<string, array{spec: string, imported: string}> local name => import ('default', '*' or the exported name) */
    public array $imports = [];

    /** @var array<string, string> exported name ('default' included) => the local name it exports */
    public array $exports = [];

    /** The default export when it is not a name (`export default function () {}`, `export default memo(X)`). */
    public ?N\Node $defaultValue = null;

    /** @var array<string, true> top-level `let`s declared without a value */
    public array $unset = [];

    /** @var array<string, true> top-level `let`s and `var`s something gives another value, anywhere in the module */
    public array $reassigned = [];

    /** @var array<string, true> */
    private array $variables = [];

    public readonly ScriptSource $text;

    public function __construct(
        public readonly string $path,
        public readonly N\Program $program,
        string $source,
    ) {
        $this->text = new ScriptSource($source);
        foreach ($program->getBody() as $statement) {
            $this->index($statement);
        }
        $this->reassigned = Scope::reassignedIn($program, $this->variables);
        $this->variables = [];
    }

    private function index(mixed $statement): void
    {
        if ($statement instanceof N\ImportDeclaration) {
            $spec = (string) $statement->getSource()->getValue();
            foreach ($statement->getSpecifiers() as $s) {
                $local = $s->getLocal()->getName();
                $this->imports[$local] = ['spec' => $spec, 'imported' => match (true) {
                    $s instanceof N\ImportDefaultSpecifier => 'default',
                    $s instanceof N\ImportNamespaceSpecifier => '*',
                    default => self::name($s->getImported()) ?? $local,
                }];
            }

            return;
        }
        if ($statement instanceof N\ExportDefaultDeclaration) {
            $decl = $statement->getDeclaration();
            if (($decl instanceof N\FunctionDeclaration || $decl instanceof N\ClassDeclaration) && $decl->getId() !== null) {
                $this->top[$decl->getId()->getName()] = $decl;
                $this->exports['default'] = $decl->getId()->getName();
            } elseif ($decl instanceof N\Identifier) {
                $this->exports['default'] = $decl->getName();
            } elseif ($decl instanceof N\Node) {
                $this->defaultValue = $decl;
            }

            return;
        }
        if ($statement instanceof N\ExportNamedDeclaration) {
            $decl = $statement->getDeclaration();
            if ($decl !== null) {
                foreach ($this->declared($decl) as $name) {
                    $this->exports[$name] = $name;
                }
                $this->index($decl);
            }
            // Peast types the source as always there; a local `export { a }` has none.
            if (! $statement->getSource() instanceof N\Literal) {
                foreach ($statement->getSpecifiers() as $s) {
                    $local = self::name($s->getLocal());
                    $exported = self::name($s->getExported());
                    if ($local !== null && $exported !== null) {
                        $this->exports[$exported] = $local;
                    }
                }
            }

            return;
        }
        if ($statement instanceof N\FunctionDeclaration || $statement instanceof N\ClassDeclaration) {
            if ($statement->getId() !== null) {
                $this->top[$statement->getId()->getName()] = $statement;
            }

            return;
        }
        if ($statement instanceof N\VariableDeclaration) {
            foreach ($statement->getDeclarations() as $d) {
                if (! $d->getId() instanceof N\Identifier) {
                    continue;
                }
                $name = $d->getId()->getName();
                if ($statement->getKind() !== N\VariableDeclaration::KIND_CONST) {
                    $this->variables[$name] = true;
                }
                $init = ScriptMounts::valueOf($d);
                if ($init !== null) {
                    $this->top[$name] = $init;
                    unset($this->unset[$name]);
                } elseif (! isset($this->top[$name])) {
                    $this->unset[$name] = true;
                }
            }
        }
    }

    /** @return string[] */
    private function declared(mixed $decl): array
    {
        if (($decl instanceof N\FunctionDeclaration || $decl instanceof N\ClassDeclaration) && $decl->getId() !== null) {
            return [$decl->getId()->getName()];
        }
        if ($decl instanceof N\VariableDeclaration) {
            $names = [];
            foreach ($decl->getDeclarations() as $d) {
                if ($d->getId() instanceof N\Identifier) {
                    $names[] = $d->getId()->getName();
                }
            }

            return $names;
        }

        return [];
    }

    /** An identifier's name, or a string literal's value (`export { x as "y" }`). */
    public static function name(mixed $node): ?string
    {
        return match (true) {
            $node instanceof N\Identifier => $node->getName(),
            $node instanceof N\StringLiteral => (string) $node->getValue(),
            default => null,
        };
    }

    /** What the module exports as `$name`: a top-level node, or null when it is not one this module declares. */
    public function exported(string $name): ?N\Node
    {
        if ($name === 'default' && $this->defaultValue !== null) {
            return $this->defaultValue;
        }
        $local = $this->exports[$name] ?? null;

        return $local !== null ? ($this->top[$local] ?? null) : null;
    }
}
