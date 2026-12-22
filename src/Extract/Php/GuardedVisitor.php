<?php

declare(strict_types=1);

namespace Mapin\Extract\Php;

use PhpParser\Node;
use PhpParser\NodeVisitor;

/**
 * Runs a visitor so that a failure on one file does not stop the build. The first error turns the
 * visitor off for the rest of that file and is kept, with the line it was reading, for the caller
 * to report as a warning of the file: a visitor that cannot read one construct used to throw out
 * of the traversal and take the whole build down with it.
 */
final class GuardedVisitor implements NodeVisitor
{
    public ?\Throwable $failure = null;

    public ?int $failedAt = null;

    public function __construct(public readonly NodeVisitor $inner) {}

    /** The warning for the file, or null when the visitor read all of it. */
    public function warning(string $relativePath): ?string
    {
        if ($this->failure === null) {
            return null;
        }
        $name = (new \ReflectionClass($this->inner))->getShortName();
        $where = $this->failedAt !== null ? $relativePath.':'.$this->failedAt : $relativePath;

        return "{$where}: {$name} stopped and the rest of the file was not read ("
            .get_class($this->failure).': '.$this->failure->getMessage().')';
    }

    /**
     * @param  Node[]  $nodes
     * @return Node[]|null
     */
    public function beforeTraverse(array $nodes): ?array
    {
        /** @var Node[]|null */
        return $this->guard(null, fn () => $this->inner->beforeTraverse($nodes));
    }

    /** @return int|Node|Node[]|null */
    public function enterNode(Node $node): int|Node|array|null
    {
        /** @var int|Node|Node[]|null */
        return $this->guard($node, fn () => $this->inner->enterNode($node));
    }

    /** @return int|Node|Node[]|null */
    public function leaveNode(Node $node): int|Node|array|null
    {
        /** @var int|Node|Node[]|null */
        return $this->guard($node, fn () => $this->inner->leaveNode($node));
    }

    /**
     * @param  Node[]  $nodes
     * @return Node[]|null
     */
    public function afterTraverse(array $nodes): ?array
    {
        /** @var Node[]|null */
        return $this->guard(null, fn () => $this->inner->afterTraverse($nodes));
    }

    private function guard(?Node $node, \Closure $call): mixed
    {
        if ($this->failure !== null) {
            return null;
        }
        try {
            return $call();
        } catch (\Throwable $e) {
            $this->failure = $e;
            $this->failedAt = $node?->getStartLine();

            return null;
        }
    }
}
