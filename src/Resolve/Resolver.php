<?php

declare(strict_types=1);

namespace Mapin\Resolve;

use Mapin\Access\AccessCheckDetector;
use Mapin\Extract\Contracts\UnresolvedRow;
use Mapin\Extract\Php\GuardedVisitor;
use Mapin\Extract\SymbolIndex;
use Mapin\Graph\Edge;
use Mapin\Graph\Node;
use PhpParser\Node as AstNode;
use PhpParser\NodeTraverser;

/**
 * Runs the second extraction pass (ReferenceVisitor) over one file's already-parsed, already
 * name-resolved AST, using the complete SymbolIndex built from every class in the build.
 */
final class Resolver
{
    /** @param array<string,string> $routeKeysByName route name => "route:METHOD /uri" */
    public function __construct(
        private readonly SymbolIndex $index,
        private readonly array $routeKeysByName = [],
        private readonly AccessCheckDetector $access = new AccessCheckDetector,
        private readonly AuthUsers $authUsers = new AuthUsers(null, [], 0.0),
    ) {}

    /**
     * @param  AstNode[]  $stmts
     *                            What a file references. A visitor that fails on the file does not stop the build: what it
     *                            read up to there is kept, and `warnings` says where it stopped.
     * @return array{edges: Edge[], unresolved: UnresolvedRow[], extraNodes: Node[], warnings: string[]}
     */
    public function resolveFile(string $relativePath, array $stmts): array
    {
        $visitor = new ReferenceVisitor($this->index, $relativePath, $this->routeKeysByName, $this->access, $this->authUsers);
        $guarded = new GuardedVisitor($visitor);
        $traverser = new NodeTraverser;
        $traverser->addVisitor($guarded);
        $traverser->traverse($stmts);
        $warning = $guarded->warning($relativePath);

        return [
            'edges' => self::merged($visitor->edges),
            'unresolved' => $visitor->unresolved,
            'extraNodes' => array_values($visitor->extraNodes),
            'warnings' => $warning !== null ? [$warning] : [],
        ];
    }

    /**
     * Two references on one line to the same target are one edge in the store (its unique key is
     * type, from, to, file and line), and the store keeps the last one's meta. That lost the write
     * of `Order::where(...)->update(...)`: the `update` and the `where` reach the same class on the
     * same line, and only `where` was kept. The edges are merged here instead: the last one's meta,
     * as before, plus `members`, every member named on that line in the order they were met, plus
     * the first `on` any of them had (a call on a query builder or a relation), plus the `via` and
     * `columns` of every write on it.
     *
     * @param  Edge[]  $edges
     * @return Edge[]
     */
    private static function merged(array $edges): array
    {
        $at = [];
        $out = [];
        foreach ($edges as $edge) {
            if ($edge->line === null) {
                $out[] = $edge;

                continue;
            }
            $key = $edge->type->value."\0".$edge->fromKey."\0".$edge->toKey."\0".$edge->line;
            if (! isset($at[$key])) {
                $at[$key] = count($out);
                $out[] = $edge;

                continue;
            }
            $previous = $out[$at[$key]];
            $members = $previous->meta['members'] ?? (isset($previous->meta['member']) ? [$previous->meta['member']] : []);
            if (isset($edge->meta['member']) && ! in_array($edge->meta['member'], $members, true)) {
                $members[] = $edge->meta['member'];
            }
            $meta = $edge->meta;
            if (count($members) > 1) {
                $meta['members'] = $members;
            }
            // Callable (only a Closure made, SPEC.md 4.5) only when every reference on the line is.
            unset($meta['callable']);
            if (($previous->meta['callable'] ?? false) && ($edge->meta['callable'] ?? false)) {
                $meta['callable'] = true;
            }
            if (! isset($meta['on']) && isset($previous->meta['on'])) {
                $meta['on'] = $previous->meta['on'];
            }
            // How each write on the line was called and the columns it names (ReferenceVisitor::writeMeta()).
            foreach (['via', 'columns', 'pivot_columns', 'pivot_columns_unknown'] as $byMember) {
                if (isset($previous->meta[$byMember]) || isset($edge->meta[$byMember])) {
                    $meta[$byMember] = [...(array) ($previous->meta[$byMember] ?? []), ...(array) ($edge->meta[$byMember] ?? [])];
                }
            }
            $out[$at[$key]] = new Edge(
                $edge->type,
                $edge->fromKey,
                $edge->toKey,
                $edge->file,
                $edge->line,
                $edge->resolution,
                $edge->confidence,
                $meta,
                array_values(array_unique([...$previous->dependsOn, ...$edge->dependsOn])),
            );
        }

        return $out;
    }
}
