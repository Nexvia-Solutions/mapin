<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

/**
 * A forgiving reader for the markup BladeMasker leaves: it builds the tree of elements and text,
 * knows components (`<x-input>`), and never throws. A closing tag closes everything open inside its
 * match; one with no match is ignored. Because both branches of an `@if` are kept, a tag opened in
 * each branch can leave the tree a level deeper than the page really is: fields are still found,
 * but the card or label around one can be off.
 */
final class HtmlParser
{
    private const VOID = ['input', 'br', 'hr', 'img', 'meta', 'link', 'source', 'col', 'area', 'base', 'embed', 'param', 'track', 'wbr'];

    private const RAW = ['script', 'style'];

    public function parse(string $markup, string $rootView): HtmlNode
    {
        $root = new HtmlNode(HtmlNode::ROOT, view: $rootView);
        /** @var HtmlNode[] $stack */
        $stack = [$root];
        /** @var array<int, array{view:string, base:int, skipped:int}> $views */
        $views = [['view' => $rootView, 'base' => 1, 'skipped' => 0]];
        $loops = 0;
        $line = 1;
        $pos = 0;
        $len = strlen($markup);

        $here = static function () use (&$views, &$line): array {
            $v = $views[array_key_last($views)];

            return [$v['view'], $line - $v['base'] + 1 - $v['skipped']];
        };
        $add = function (HtmlNode $node) use (&$stack): void {
            $parent = $stack[array_key_last($stack)];
            $node->parent = $parent;
            $parent->children[] = $node;
        };

        while ($pos < $len) {
            $lt = strpos($markup, '<', $pos);
            if ($lt === false) {
                $lt = $len;
            }
            if ($lt > $pos) {
                $chunk = substr($markup, $pos, $lt - $pos);
                [$view, $at] = $here();
                if (trim($chunk) !== '') {
                    $add(new HtmlNode(HtmlNode::TEXT, text: $chunk, line: $at, view: $view, loops: $loops));
                }
                $line += substr_count($chunk, "\n");
                $pos = $lt;
            }
            if ($pos >= $len) {
                break;
            }

            if (substr($markup, $pos, 4) === '<!--') {
                $end = strpos($markup, '-->', $pos + 4);
                $end = $end === false ? $len : $end + 3;
                $comment = substr($markup, $pos, $end - $pos);
                if ($comment === '<!--mapin:loop-->') {
                    $loops++;
                } elseif ($comment === '<!--mapin:endloop-->') {
                    $loops = max(0, $loops - 1);
                } elseif (preg_match('/^<!--mapin:view:(.*)-->$/s', $comment, $m) === 1) {
                    $views[] = ['view' => $m[1], 'base' => $line, 'skipped' => 0];
                } elseif ($comment === '<!--mapin:endview-->' && count($views) > 1) {
                    $done = array_pop($views);
                    $views[array_key_last($views)]['skipped'] += $line - $done['base'];
                }
                $line += substr_count($comment, "\n");
                $pos = $end;

                continue;
            }
            if (preg_match('/<[!?]/A', $markup, $m, 0, $pos) === 1) {
                $end = strpos($markup, '>', $pos);
                $end = $end === false ? $len : $end + 1;
                $line += substr_count(substr($markup, $pos, $end - $pos), "\n");
                $pos = $end;

                continue;
            }
            if (preg_match('/<\/([A-Za-z][^\s>]*)\s*>/A', $markup, $m, 0, $pos) === 1) {
                $name = strtolower($m[1]);
                for ($i = count($stack) - 1; $i > 0; $i--) {
                    if ($stack[$i]->tag === $name) {
                        $stack = array_slice($stack, 0, $i);

                        break;
                    }
                }
                $line += substr_count($m[0], "\n");
                $pos += strlen($m[0]);

                continue;
            }
            if (preg_match('/<([A-Za-z][\w:.-]*)/A', $markup, $m, 0, $pos) !== 1) {
                $pos++;

                continue;
            }

            $name = strtolower($m[1]);
            $cursor = $pos + strlen($m[0]);
            [$attrs, $cursor, $selfClosing] = $this->attributes($markup, $cursor);
            [$view, $at] = $here();
            $line += substr_count(substr($markup, $pos, $cursor - $pos), "\n");
            $pos = $cursor;

            $node = new HtmlNode($name, $attrs, line: $at, view: $view, loops: $loops);
            if ($name === 'option' && $stack[array_key_last($stack)]->tag === 'option') {
                array_pop($stack);
            }
            $add($node);

            if (in_array($name, self::RAW, true) && ! $selfClosing && ! ($name === 'script' && self::holdsMarkup($attrs))) {
                $close = stripos($markup, '</'.$name, $pos);
                $close = $close === false ? $len : $close;
                $line += substr_count(substr($markup, $pos, $close - $pos), "\n");
                $pos = $close;
                $end = strpos($markup, '>', $pos);
                $end = $end === false ? $len : $end + 1;
                $pos = $end;

                continue;
            }
            if (! $selfClosing && ! in_array($name, self::VOID, true)) {
                $stack[] = $node;
            }
        }

        return $root;
    }

    /**
     * A `<script>` whose type says it holds markup, not code: Vue's `text/x-template`, `text/html`,
     * Handlebars, Mustache, Angular's `text/ng-template` and the like. The browser never runs it; a
     * framework renders it into the page, so it is read like the rest of the page. On an
     * open-source shop, 77% of the form controls of its views were written this way.
     *
     * @param  array<string, string|true>  $attrs
     */
    private static function holdsMarkup(array $attrs): bool
    {
        $type = $attrs['type'] ?? null;
        if (! is_string($type)) {
            return false;
        }
        $type = strtolower(trim(explode(';', $type, 2)[0]));

        return $type === 'text/html' || preg_match('#^text/[\w.+-]*(template|handlebars|mustache|tmpl)[\w.+-]*$#', $type) === 1;
    }

    /**
     * @return array{0: array<string, string|true>, 1: int, 2: bool} attributes, the position after the tag, and whether it closed itself
     */
    private function attributes(string $s, int $i): array
    {
        $attrs = [];
        $n = strlen($s);
        $selfClosing = false;

        while ($i < $n) {
            while ($i < $n && ctype_space($s[$i])) {
                $i++;
            }
            if ($i >= $n) {
                break;
            }
            if ($s[$i] === '>') {
                $i++;

                break;
            }
            if ($s[$i] === '/' && ($s[$i + 1] ?? '') === '>') {
                $selfClosing = true;
                $i += 2;

                break;
            }
            if ($s[$i] === '/' || $s[$i] === '"' || $s[$i] === "'" || $s[$i] === '=') {
                $i++;

                continue;
            }

            $start = $i;
            while ($i < $n && ! ctype_space($s[$i]) && ! in_array($s[$i], ['=', '>', '/'], true)) {
                $i++;
            }
            // A mark standing alone in a tag (`{{ $cond ? 'x' : '' }}`) is not an attribute.
            $name = strtolower(substr($s, $start, $i - $start));
            while ($i < $n && ctype_space($s[$i])) {
                $i++;
            }
            $value = true;
            if (($s[$i] ?? '') === '=') {
                $i++;
                while ($i < $n && ctype_space($s[$i])) {
                    $i++;
                }
                $q = $s[$i] ?? '';
                if ($q === '"' || $q === "'") {
                    $end = strpos($s, $q, $i + 1);
                    $end = $end === false ? $n : $end;
                    $value = substr($s, $i + 1, $end - $i - 1);
                    $i = $end + 1;
                } else {
                    $vs = $i;
                    while ($i < $n && ! ctype_space($s[$i]) && $s[$i] !== '>') {
                        $i++;
                    }
                    $value = substr($s, $vs, $i - $vs);
                    if (str_ends_with($value, '/') && ($s[$i] ?? '') === '>') {
                        $value = substr($value, 0, -1);
                        $selfClosing = true;
                    }
                }
            }
            if ($name !== '' && ! str_starts_with($name, Text::OPEN) && ! array_key_exists($name, $attrs)) {
                $attrs[$name] = $value;
            }
        }

        return [$attrs, $i, $selfClosing];
    }
}
