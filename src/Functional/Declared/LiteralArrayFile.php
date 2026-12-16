<?php

declare(strict_types=1);

namespace Mapin\Functional\Declared;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Reads a PHP file that returns an array written as literals (`return [...]`, the shape of a
 * Laravel config file or a package's `Config/menu.php`) without running it. A value that is not a
 * literal (a variable, a call, a constant of the application) is read as null, never guessed;
 * `__('key')` and `trans('key')` are read as their key, which the caller may then translate.
 */
final class LiteralArrayFile
{
    /** @return array<array-key, mixed>|null null when the file is missing, does not parse or does not return an array */
    public static function read(string $path): ?array
    {
        $code = is_file($path) ? file_get_contents($path) : false;
        if ($code === false) {
            return null;
        }
        try {
            $stmts = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (Error) {
            return null;
        }
        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        $stmts = $traverser->traverse($stmts);

        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Return_ && $stmt->expr instanceof Expr\Array_) {
                return self::array($stmt->expr);
            }
        }

        return null;
    }

    private static function value(?Expr $e): mixed
    {
        return match (true) {
            $e instanceof Scalar\String_, $e instanceof Scalar\Int_, $e instanceof Scalar\Float_ => $e->value,
            $e instanceof Expr\ConstFetch => match (strtolower($e->name->toString())) {
                'true' => true,
                'false' => false,
                default => null,
            },
            $e instanceof Expr\UnaryMinus && ($e->expr instanceof Scalar\Int_ || $e->expr instanceof Scalar\Float_) => -$e->expr->value,
            $e instanceof Expr\BinaryOp\Concat => self::concat($e),
            $e instanceof Expr\ClassConstFetch && $e->class instanceof Node\Name && $e->name instanceof Node\Identifier && strtolower($e->name->name) === 'class' => $e->class->toString(),
            $e instanceof Expr\FuncCall => self::translationKey($e),
            $e instanceof Expr\Array_ => self::array($e),
            default => null,
        };
    }

    /** @return array<array-key, mixed> */
    private static function array(Expr\Array_ $array): array
    {
        $out = [];
        foreach ($array->items as $item) {
            if ($item->unpack) {
                continue;
            }
            $value = self::value($item->value);
            if ($item->key === null) {
                $out[] = $value;

                continue;
            }
            $key = self::value($item->key);
            if (is_string($key) || is_int($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private static function concat(Expr\BinaryOp\Concat $e): ?string
    {
        $left = self::value($e->left);
        $right = self::value($e->right);

        return (is_string($left) || is_int($left)) && (is_string($right) || is_int($right)) ? $left.$right : null;
    }

    /** `__('menu.sales')`, `trans('menu.sales')`: the key, as written. */
    private static function translationKey(Expr\FuncCall $call): ?string
    {
        if (! $call->name instanceof Node\Name || ! in_array(strtolower($call->name->getLast()), ['__', 'trans', 'trans_choice'], true)) {
            return null;
        }
        $first = $call->args[0] ?? null;

        return $first instanceof Node\Arg && $first->value instanceof Scalar\String_ ? $first->value->value : null;
    }
}
