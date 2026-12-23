<?php

declare(strict_types=1);

namespace Mapin\Functional\Script;

use Peast\Syntax\Node\Node;

/**
 * The text of a parsed script, to show a node as it is written (a condition, a handler). Peast
 * gives positions in characters, and a file of fifteen thousand lines with accents in it cannot be
 * cut with `mb_substr` from its start for every condition: the text is kept by line, and a node is
 * cut out of its own lines by line and column.
 */
final class ScriptSource
{
    /** @var string[] */
    private readonly array $lines;

    public function __construct(string $source)
    {
        $this->lines = explode("\n", $source);
    }

    /**
     * The node's source on one line, whitespace collapsed, cut at `$max` characters.
     *
     * @param  mixed  $node  a node, also one typed by an interface of the parser (an Expression)
     */
    public function text(mixed $node, int $max = 160): string
    {
        if (! $node instanceof Node) {
            return '';
        }
        $loc = $node->getLocation();
        $start = $loc->getStart();
        $end = $loc->getEnd();
        $first = $start->getLine() - 1;
        $last = $end->getLine() - 1;
        if (! isset($this->lines[$first], $this->lines[$last])) {
            return '';
        }
        if ($first === $last) {
            $text = mb_substr($this->lines[$first], $start->getColumn(), $end->getColumn() - $start->getColumn(), 'UTF-8');
        } else {
            $parts = [mb_substr($this->lines[$first], $start->getColumn(), null, 'UTF-8')];
            for ($i = $first + 1; $i < $last && count($parts) < 40; $i++) {
                $parts[] = $this->lines[$i];
            }
            $parts[] = mb_substr($this->lines[$last], 0, $end->getColumn(), 'UTF-8');
            $text = implode(' ', $parts);
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text, 'UTF-8') > $max ? rtrim(mb_substr($text, 0, $max - 3, 'UTF-8')).'...' : $text;
    }

    public static function line(mixed $node): int
    {
        return $node instanceof Node ? $node->getLocation()->getStart()->getLine() : 0;
    }

    public static function endLine(mixed $node): int
    {
        return $node instanceof Node ? $node->getLocation()->getEnd()->getLine() : 0;
    }
}
