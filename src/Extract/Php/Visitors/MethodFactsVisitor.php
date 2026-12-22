<?php

declare(strict_types=1);

namespace Mapin\Extract\Php\Visitors;

use Mapin\Extract\Php\Calls;
use Mapin\Functional\Surface\Text;
use Mapin\Resolve\ControlFlow;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

/**
 * What a method answers the user with, read from its body (SPEC.md section 4.8): the messages it
 * leaves for the next page (`->with('success', '...')`, `session()->flash()`, `->withErrors()`),
 * the message of its JSON answer (`response()->json(['message' => '...'])`), an `abort()` with a
 * text, and a redirect to the previous page or to a literal path. A redirect to a named route is a
 * `links_route` edge with `redirect: true` instead (ReferenceVisitor), because it points at a node.
 *
 * Each fact keeps the conditions it runs under (ControlFlow). It needs no type: the shapes are read
 * as written, so a message passed through a variable or a helper is not seen.
 */
final class MethodFactsVisitor extends NodeVisitorAbstract
{
    /** Session keys whose value is a message for the user. */
    private const FLASH_KINDS = ['success', 'error', 'errors', 'warning', 'info', 'status', 'message', 'danger', 'alert'];

    /** JSON keys whose value is a message for the user. */
    private const JSON_KEYS = ['message', 'error', 'msg', 'mensaje', 'status_message'];

    private const TRANSLATORS = ['__', 'trans', 'trans_choice', '@lang'];

    /** @var array<string, array<string, array{messages?: list<array<string,mixed>>, redirects?: list<array<string,mixed>>}>> class => lowercase method => facts */
    public array $facts = [];

    /** @var Node[] */
    private array $stack = [];

    /** @var string[] */
    private array $classes = [];

    private ?string $method = null;

    private static ?Standard $printer = null;

    public function enterNode(Node $node): null
    {
        $this->stack[] = $node;
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classes[] = isset($node->namespacedName) ? $node->namespacedName->toString() : '';
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $this->method = $node->name->toString();
        } elseif ($this->method !== null && end($this->classes) !== '' && end($this->classes) !== false) {
            $this->read($node);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        array_pop($this->stack);
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classes);
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $this->method = null;
        }

        return null;
    }

    private function read(Node $node): void
    {
        if (Calls::makesClosure($node)) {
            // `back(...)`, `redirect()->with(...)`: a Closure, nothing redirected or said yet.
            return;
        }
        if ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
            $name = strtolower($node->name->toString());
            $args = Calls::args($node);
            if ($name === 'with' && $this->onRedirect($node) && isset($args[0], $args[1])) {
                $key = $this->literal($args[0]->value);
                if ($key !== null && in_array(strtolower($key), self::FLASH_KINDS, true)) {
                    $this->message(strtolower($key), $args[1]->value, $node);
                }
            } elseif ($name === 'witherrors' && isset($args[0])) {
                $this->messages('errors', $args[0]->value, $node);
            } elseif ($name === 'flash' && isset($args[0], $args[1]) && $this->isSession($node->var)) {
                $key = $this->literal($args[0]->value);
                if ($key !== null && in_array(strtolower($key), self::FLASH_KINDS, true)) {
                    $this->message(strtolower($key), $args[1]->value, $node);
                }
            } elseif ($name === 'json' && isset($args[0]) && $args[0]->value instanceof Node\Expr\Array_) {
                $this->json($args[0]->value, $args[1]->value ?? null, $node);
            } elseif ($name === 'back' && $this->isRedirectStart($node->var)) {
                $this->redirect(['to' => 'back'], $node);
            } elseif ($name === 'to' && $this->isRedirectStart($node->var) && isset($args[0]) && ($path = $this->literal($args[0]->value)) !== null) {
                $this->redirect(['to' => $path], $node);
            }
        } elseif ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier) {
            $class = ltrim($node->class->toString(), '\\');
            $name = strtolower($node->name->toString());
            $args = Calls::args($node);
            if (in_array($class, ['Illuminate\Validation\ValidationException', 'ValidationException'], true) && $name === 'withmessages' && isset($args[0])) {
                $this->messages('errors', $args[0]->value, $node);
            } elseif (in_array($class, ['Illuminate\Support\Facades\Session', 'Session'], true) && $name === 'flash' && isset($args[0], $args[1])) {
                $key = $this->literal($args[0]->value);
                if ($key !== null && in_array(strtolower($key), self::FLASH_KINDS, true)) {
                    $this->message(strtolower($key), $args[1]->value, $node);
                }
            } elseif (in_array($class, ['Illuminate\Support\Facades\Redirect', 'Redirect'], true) && $name === 'back') {
                $this->redirect(['to' => 'back'], $node);
            }
        } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower($node->name->toString());
            $args = Calls::args($node);
            if ($name === 'back') {
                $this->redirect(['to' => 'back'], $node);
            } elseif ($name === 'redirect' && isset($args[0]) && ($path = $this->literal($args[0]->value)) !== null) {
                $this->redirect(['to' => $path], $node);
            } elseif (in_array($name, ['abort', 'abort_if', 'abort_unless'], true)) {
                $offset = $name === 'abort' ? 0 : 1;
                if (isset($args[$offset + 1])) {
                    $code = $args[$offset]->value instanceof Node\Scalar\Int_ ? $args[$offset]->value->value : null;
                    $this->message('abort', $args[$offset + 1]->value, $node, $code !== null ? ['status' => $code] : []);
                }
            }
        }
    }

    /**
     * The JSON answer's message: under `message`, `error` or the like, as an error when the status
     * is 400 or more, or the array says `success => false` or `ok => false`.
     */
    private function json(Node\Expr\Array_ $array, ?Node\Expr $status, Node $at): void
    {
        $code = $status instanceof Node\Scalar\Int_ ? $status->value : null;
        $failed = $code !== null && $code >= 400;
        $text = null;
        $key = null;
        foreach ($array->items as $item) {
            if ($item->key === null) {
                continue;
            }
            $name = $this->literal($item->key);
            if ($name === null) {
                continue;
            }
            $name = strtolower($name);
            if (in_array($name, ['success', 'ok'], true) && $item->value instanceof Node\Expr\ConstFetch && strtolower($item->value->name->toString()) === 'false') {
                $failed = true;
            }
            if ($key === null && in_array($name, self::JSON_KEYS, true)) {
                $key = $name;
                $text = $item->value;
            }
        }
        if ($text !== null) {
            $this->message($failed || $key === 'error' ? 'error' : 'message', $text, $at, $code !== null ? ['status' => $code] : []);
        }
    }

    /** An array of messages (`withErrors([...])`) or one. */
    private function messages(string $kind, Node\Expr $value, Node $at): void
    {
        if ($value instanceof Node\Expr\Array_) {
            foreach ($value->items as $item) {
                if ($item !== null) {
                    $this->message($kind, $item->value instanceof Node\Expr\Array_ ? ($item->value->items[0]->value ?? $item->value) : $item->value, $at);
                }
            }

            return;
        }
        $this->message($kind, $value, $at);
    }

    /** @param array<string,mixed> $extra */
    private function message(string $kind, Node\Expr $value, Node $at, array $extra = []): void
    {
        [$text, $i18n] = $this->text($value);
        $fact = ['kind' => $kind, 'line' => $at->getStartLine(), ...$extra];
        if ($text !== null) {
            $fact['text'] = $text;
        } else {
            $fact['source'] = self::cut($this->print($value));
        }
        if ($i18n !== null) {
            $fact['text_i18n'] = $i18n;
        }
        $this->add('messages', $fact);
    }

    /** @param array<string,mixed> $fact */
    private function redirect(array $fact, Node $at): void
    {
        $this->add('redirects', [...$fact, 'line' => $at->getStartLine()]);
    }

    /** @param array<string,mixed> $fact */
    private function add(string $list, array $fact): void
    {
        $conditions = ControlFlow::conditions($this->stack);
        if ($conditions !== []) {
            $fact['when'] = $conditions;
        }
        $class = (string) end($this->classes);
        $this->facts[$class][strtolower((string) $this->method)][$list][] = $fact;
    }

    /**
     * The text of a message as the user reads it: literal parts as written, a translation key as
     * `{{t:key}}` (rendered later in the language asked for), anything computed as `…`. Null when
     * nothing in it is literal.
     *
     * @return array{0: ?string, 1: ?string} the text and, when a translation key is in it, the template
     */
    private function text(Node\Expr $value): array
    {
        $parts = [];
        $this->parts($value, $parts);
        $literal = false;
        $translated = false;
        $text = '';
        $template = '';
        foreach ($parts as [$kind, $part]) {
            if ($kind === 'text') {
                $literal = $literal || trim($part) !== '';
                $text .= $part;
                $template .= $part;
            } elseif ($kind === 't') {
                $literal = true;
                $translated = true;
                $text .= $part;
                $template .= '{{t:'.$part.'}}';
            } else {
                $text .= '…';
                $template .= '…';
            }
        }
        if (! $literal) {
            return [null, null];
        }

        return [Text::clean($text), $translated ? $template : null];
    }

    /** @param array<int, array{0: string, 1: string}> $parts */
    private function parts(Node\Expr $value, array &$parts): void
    {
        if ($value instanceof Node\Scalar\String_) {
            $parts[] = ['text', $value->value];
        } elseif ($value instanceof Node\Expr\BinaryOp\Concat) {
            $this->parts($value->left, $parts);
            $this->parts($value->right, $parts);
        } elseif ($value instanceof Node\Scalar\InterpolatedString) {
            foreach ($value->parts as $part) {
                $parts[] = $part instanceof Node\InterpolatedStringPart ? ['text', $part->value] : ['v', ''];
            }
        } elseif ($value instanceof Node\Expr\FuncCall && $value->name instanceof Node\Name
            && in_array(strtolower($value->name->toString()), self::TRANSLATORS, true)
            && ($first = Calls::args($value)[0] ?? null) !== null && ($key = $this->literal($first->value)) !== null) {
            $parts[] = ['t', $key];
        } else {
            $parts[] = ['v', ''];
        }
    }

    /** A redirect: `redirect()`, `back()`, `to_route()`, `Redirect::...` or a call chained on one. */
    private function onRedirect(Node\Expr\MethodCall $call): bool
    {
        $receiver = $call->var;
        while ($receiver instanceof Node\Expr\MethodCall) {
            $receiver = $receiver->var;
        }

        return ($receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name && in_array(strtolower($receiver->name->toString()), ['redirect', 'back', 'to_route'], true))
            || ($receiver instanceof Node\Expr\StaticCall && $receiver->class instanceof Node\Name && in_array(ltrim($receiver->class->toString(), '\\'), ['Illuminate\Support\Facades\Redirect', 'Redirect'], true));
    }

    /** `redirect()` with no argument, or the `Redirect` facade: what `->back()` and `->to()` are called on. */
    private function isRedirectStart(Node\Expr $receiver): bool
    {
        return $receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name && strtolower($receiver->name->toString()) === 'redirect' && $receiver->getRawArgs() === [];
    }

    /** `session()`, `$request->session()`, `Session::...`. */
    private function isSession(Node\Expr $receiver): bool
    {
        return ($receiver instanceof Node\Expr\FuncCall && $receiver->name instanceof Node\Name && strtolower($receiver->name->toString()) === 'session')
            || ($receiver instanceof Node\Expr\MethodCall && $receiver->name instanceof Node\Identifier && strtolower($receiver->name->toString()) === 'session');
    }

    private function literal(Node\Expr $value): ?string
    {
        return $value instanceof Node\Scalar\String_ ? $value->value : null;
    }

    private function print(Node\Expr $value): string
    {
        self::$printer ??= new Standard;

        return self::$printer->prettyPrintExpr($value);
    }

    private static function cut(string $code): string
    {
        $line = trim((string) preg_replace('/\s+/', ' ', $code));

        return mb_strlen($line) > ControlFlow::MAX_TEXT ? mb_substr($line, 0, ControlFlow::MAX_TEXT - 1).'…' : $line;
    }
}
