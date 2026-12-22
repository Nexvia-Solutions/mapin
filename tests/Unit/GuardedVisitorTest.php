<?php

declare(strict_types=1);

use Mapin\Extract\Php\GuardedVisitor;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/** Reads every node up to the first string, and fails there. */
final class StopsOnStrings extends NodeVisitorAbstract
{
    /** @var list<string> */
    public array $seen = [];

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\Scalar\String_) {
            throw new RuntimeException('cannot read a string');
        }
        $this->seen[] = $node->getType();

        return null;
    }
}

/** @return Node[] */
function guardedStatements(string $code): array
{
    return (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
}

it('stops only the visitor that failed, and says where', function () {
    $stops = new StopsOnStrings;
    $guarded = new GuardedVisitor($stops);
    $counter = new class extends NodeVisitorAbstract
    {
        public int $count = 0;

        public function enterNode(Node $node): null
        {
            $this->count++;

            return null;
        }
    };
    $traverser = new NodeTraverser;
    $traverser->addVisitor($guarded);
    $traverser->addVisitor($counter);
    $traverser->traverse(guardedStatements("<?php\n\$a = 1;\n\$b = 'x';\n\$c = 2;\n"));

    // The other visitor read the whole file; the failing one stopped at the string on line 3.
    expect($counter->count)->toBe(12)
        ->and($stops->seen)->toBe(['Stmt_Expression', 'Expr_Assign', 'Expr_Variable', 'Scalar_Int', 'Stmt_Expression', 'Expr_Assign', 'Expr_Variable'])
        ->and($guarded->failedAt)->toBe(3)
        ->and($guarded->warning('app/Thing.php'))->toBe('app/Thing.php:3: StopsOnStrings stopped and the rest of the file was not read (RuntimeException: cannot read a string)');
});

it('reports nothing for a visitor that read the whole file', function () {
    $guarded = new GuardedVisitor(new StopsOnStrings);
    $traverser = new NodeTraverser;
    $traverser->addVisitor($guarded);
    $traverser->traverse(guardedStatements("<?php\n\$a = 1;\n"));

    expect($guarded->failure)->toBeNull()
        ->and($guarded->warning('app/Thing.php'))->toBeNull();
});
