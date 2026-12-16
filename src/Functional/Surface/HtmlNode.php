<?php

declare(strict_types=1);

namespace Mapin\Functional\Surface;

/** One element (or run of text) of the markup BladeMasker produced. */
final class HtmlNode
{
    public const TEXT = '#text';

    public const ROOT = '#root';

    /** @var HtmlNode[] */
    public array $children = [];

    public ?HtmlNode $parent = null;

    /**
     * @param  array<string, string|true>  $attrs  names lowercased; a bare attribute is `true`
     * @param  string  $view  the view this node was written in (an included partial, not the page)
     * @param  int  $loops  how many loops (`@foreach`, `@for`, `@while`) it sits inside
     */
    public function __construct(
        public readonly string $tag,
        public readonly array $attrs = [],
        public readonly string $text = '',
        public readonly int $line = 0,
        public readonly string $view = '',
        public readonly int $loops = 0,
    ) {}

    public function isText(): bool
    {
        return $this->tag === self::TEXT;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->attrs);
    }

    /** The first of these attributes that is present, its value as written ('' for a bare one); null when none is. */
    public function attr(string ...$names): ?string
    {
        foreach ($names as $name) {
            if (array_key_exists($name, $this->attrs)) {
                $value = $this->attrs[$name];

                return $value === true ? '' : $value;
            }
        }

        return null;
    }

    /** @return string[] */
    public function classes(): array
    {
        $class = $this->attr('class');

        return $class === null ? [] : array_values(array_filter(preg_split('/\s+/', strtolower($class)) ?: []));
    }

    public function hasClass(string ...$names): bool
    {
        return array_intersect($names, $this->classes()) !== [];
    }

    /** @return HtmlNode[] */
    public function elements(): array
    {
        return array_values(array_filter($this->children, static fn (HtmlNode $c): bool => ! $c->isText()));
    }

    /** Every descendant element, in document order. @return \Generator<HtmlNode> */
    public function descendants(): \Generator
    {
        foreach ($this->children as $child) {
            if ($child->isText()) {
                continue;
            }
            yield $child;
            yield from $child->descendants();
        }
    }

    public function isAncestorOf(HtmlNode $other): bool
    {
        for ($p = $other->parent; $p !== null; $p = $p->parent) {
            if ($p === $this) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text inside, marks kept, with the subtrees that are not text a person reads (a select's
     * options, a script) left out. `$skip` is a node to leave out too: the control a label wraps.
     */
    public function textContent(?HtmlNode $skip = null): string
    {
        $parts = [];
        $this->collectText($parts, $skip);

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    /** @param string[] $parts */
    private function collectText(array &$parts, ?HtmlNode $skip): void
    {
        foreach ($this->children as $child) {
            if ($child === $skip) {
                continue;
            }
            if ($child->isText()) {
                $parts[] = $child->text;

                continue;
            }
            if (in_array($child->tag, ['select', 'textarea', 'script', 'style', 'template', 'small', 'option'], true)) {
                continue;
            }
            $child->collectText($parts, $skip);
        }
    }
}
