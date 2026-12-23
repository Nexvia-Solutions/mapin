<?php

declare(strict_types=1);

use Mapin\Resolve\ControlFlow;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * The conditions each `mark()` call in a snippet runs under (SPEC.md section 4.8), as
 * "kind cond > kind cond", keyed by the call's first argument.
 *
 * @return array<string, string>
 */
function conditionsIn(string $body): array
{
    $stmts = (new ParserFactory)->createForNewestSupportedVersion()->parse("<?php\nclass C {\n    public function m(\$a, \$b, \$items) {\n".$body."\n    }\n}\n");
    $visitor = new class extends NodeVisitorAbstract
    {
        /** @var Node[] */
        public array $stack = [];

        /** @var array<string, string> */
        public array $found = [];

        public function enterNode(Node $node)
        {
            $this->stack[] = $node;
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && $node->name->toString() === 'mark') {
                $label = $node->getArgs()[0]->value;
                $this->found[$label instanceof Node\Scalar\String_ ? $label->value : '?'] = implode(' > ', array_map(
                    static fn (array $c): string => $c['kind'].' '.$c['cond'],
                    ControlFlow::conditions($this->stack),
                ));
            }

            return null;
        }

        public function leaveNode(Node $node)
        {
            array_pop($this->stack);

            return null;
        }
    };
    $traverser = new NodeTraverser;
    $traverser->addVisitor($visitor);
    $traverser->traverse($stmts);

    return $visitor->found;
}

it('reads if, elseif and else, and nothing for the condition itself', function () {
    expect(conditionsIn(<<<'PHP'
        mark('before');
        if (mark('in-cond') && $a > 1) {
            mark('then');
        } elseif ($b) {
            mark('elseif');
        } else {
            mark('else');
        }
        PHP))->toBe([
        'before' => '',
        'in-cond' => '',
        'then' => 'if mark(\'in-cond\') && $a > 1',
        'elseif' => 'if $b',
        'else' => 'else mark(\'in-cond\') && $a > 1',
    ]);
});

it('reads ternaries, short-circuits and the null coalescing operator', function () {
    expect(conditionsIn(<<<'PHP'
        $x = $a ? mark('yes') : mark('no');
        $a && mark('and');
        $b || mark('or');
        $c = $a ?? mark('default');
        PHP))->toBe([
        'yes' => 'if $a',
        'no' => 'else $a',
        'and' => 'if $a',
        'or' => 'else $b',
        'default' => 'if $a === null',
    ]);
});

it('reads match arms, switch cases, catch blocks and loops', function () {
    expect(conditionsIn(<<<'PHP'
        $x = match ($a) { 1, 2 => mark('arm'), default => mark('arm-default') };
        switch ($b) { case 'x': mark('case'); break; default: mark('case-default'); }
        try { mark('try'); } catch (\RuntimeException|\LogicException $e) { mark('catch'); } finally { mark('finally'); }
        foreach ($items as $item) { mark('foreach'); }
        while ($a) { mark('while'); }
        PHP))->toBe([
        'arm' => 'case 1, 2',
        'arm-default' => 'case default',
        'case' => "case 'x'",
        'case-default' => 'case default',
        'try' => '',
        'catch' => 'catch RuntimeException|LogicException',
        'finally' => '',
        'foreach' => 'loop $items',
        'while' => 'loop $a',
    ]);
});

it('reads a closure as the call it is given to', function () {
    expect(conditionsIn(<<<'PHP'
        $items->each(function ($i) { mark('each'); });
        array_map(fn ($i) => mark('array_map'), $items);
        $query->when($a, fn ($q) => mark('when'));
        $query->unless($b, fn ($q) => mark('unless'));
        DB::transaction(function () { mark('transaction'); });
        PHP))->toBe([
        'each' => 'loop $items',
        'array_map' => 'loop $items',
        'when' => 'if $a',
        'unless' => 'else $b',
        'transaction' => '',
    ]);
});

it('keeps the innermost conditions, outermost first, and cuts long ones', function () {
    $long = str_repeat('$a->veryLongPropertyName && ', 5).'$b';
    $found = conditionsIn(<<<PHP
        if (\$z) { if (\$a) { foreach (\$items as \$i) { if (\$b) { try { x(); } catch (\\Exception \$e) { mark('deep'); } } } } }
        if ({$long}) { mark('long'); }
        PHP);

    // Five branches: the four innermost stay (MAX_BRANCHES).
    expect($found['deep'])->toBe('if $a > loop $items > if $b > catch Exception')
        ->and(mb_strlen(substr($found['long'], 3)))->toBe(ControlFlow::MAX_TEXT)
        ->and($found['long'])->toEndWith('…');
});

it('reads what an if that always leaves says about the rest of its block', function () {
    expect(conditionsIn(<<<'PHP'
        if ($a === 'transfer') {
            mark('transfer');
            return;
        }
        if (! $b) {
            throw new RuntimeException('no b');
        }
        mark('after-both');
        foreach ($items as $item) {
            if ($item->skip) {
                continue;
            }
            mark('kept-item');
        }
        mark('after-loop');
        PHP))->toBe([
        'transfer' => "if \$a === 'transfer'",
        // The `!` is read as what it negates.
        'after-both' => "else \$a === 'transfer' > if \$b",
        // Four conditions: the outermost one is left out (MAX).
        'kept-item' => 'if $b > loop $items > else $item->skip',
        'after-loop' => "else \$a === 'transfer' > if \$b",
    ]);
});

it('reads an else that leaves, every branch of an elseif chain, and nothing from an if that may not leave', function () {
    expect(conditionsIn(<<<'PHP'
        if ($a) {
            mark('a');
        } else {
            abort(404);
        }
        mark('after-else-leaves');
        PHP))->toBe(['a' => 'if $a', 'after-else-leaves' => 'if $a'])
        ->and(conditionsIn(<<<'PHP'
        if ($a) {
            return 1;
        } elseif ($b) {
            exit;
        }
        mark('after-chain');
        if ($a > 2) {
            $x = 1;
        }
        mark('after-plain-if');
        PHP))->toBe(['after-chain' => 'else $a > else $b', 'after-plain-if' => 'else $a > else $b']);
});

it('marks what runs inside withoutEvents() as quiet, whatever the number of conditions', function () {
    expect(conditionsIn(<<<'PHP'
        Order::withoutEvents(function () use ($a, $b, $items) {
            foreach ($items as $item) {
                if ($a) {
                    if ($b) {
                        mark('deep');
                    }
                }
            }
        });
        PHP))->toBe(['deep' => 'quiet withoutEvents > loop $items > if $a > if $b']);
});

it('cuts the guards before the branch a call is on', function () {
    expect(conditionsIn(<<<'PHP'
        if ($a === 'transfer') {
            if (! $b) {
                return;
            }
            if ($items) {
                return;
            }
            try {
                if ($a > 2) {
                    return;
                }
                mark('transfer-write');
            } finally {
            }
        }
        PHP))->toBe(['transfer-write' => "if \$a === 'transfer' > else \$items > else \$a > 2"]);
});

it('marks a guard, and fits conditions with guards cut first and quiet kept', function () {
    $if = ['kind' => 'if', 'cond' => '$a'];
    $loop = ['kind' => 'loop', 'cond' => '$items'];
    $guard = static fn (string $cond): array => ['kind' => 'else', 'cond' => $cond, 'guard' => true];
    $quiet = ['kind' => 'quiet', 'cond' => 'withoutEvents'];

    $case = ['kind' => 'case', 'cond' => '1'];
    $b = ['kind' => 'if', 'cond' => '$b'];
    $c = ['kind' => 'if', 'cond' => '$c'];

    expect(ControlFlow::fit([$guard('$x'), $if, $guard('$y'), $loop, $guard('$z')], 3))->toBe([[$if, $loop, $guard('$z')], 0, 2])
        ->and(ControlFlow::fit([$quiet, $if, $loop, $b, $case, $c], 3, 'outer'))
        ->toBe([[$quiet, $if, $loop, $b, $case], 1, 0]);
});

it('reads abort_if(), abort_unless(), throw_if() and throw_unless() as guards', function () {
    expect(conditionsIn(<<<'PHP'
        abort_if($a, 403);
        mark('after-abort-if');
        abort_unless(! $b, 404);
        throw_unless($items, new RuntimeException('none'));
        mark('after-all');
        throw_if(...);
        mark('after-callable');
        PHP))->toBe([
        'after-abort-if' => 'else $a',
        // The `!` is read as what it negates, like after an if.
        'after-all' => 'else $a > else $b > if $items',
        // A first-class callable leaves on nothing.
        'after-callable' => 'else $a > else $b > if $items',
    ]);
});

it('reads an if that leaves with an else that does not, and the leading branches of a chain that leave', function () {
    expect(conditionsIn(<<<'PHP'
        if ($a) {
            return;
        } else {
            $x = 1;
        }
        mark('after-else');
        if ($b) {
            return;
        } elseif ($b > 2) {
            $x = 2;
        } elseif ($b > 3) {
            return;
        }
        mark('after-chain');
        PHP))->toBe([
        'after-else' => 'else $a',
        // Past the chain $b was false; the elseif after one that does not leave says nothing sure.
        'after-chain' => 'else $a > else $b',
    ]);
});

it('says how many branches and how many guards it cut, apart', function () {
    $stmts = (new ParserFactory)->createForNewestSupportedVersion()->parse(<<<'PHP'
        <?php
        class C { public function m($a, $b, $c, $items) {
            abort_if($a, 403);
            abort_if($b, 403);
            foreach ($items as $item) {
                if ($c) {
                    if ($item) {
                        mark();
                    }
                }
            }
        } }
        PHP);
    $stack = [];
    $find = static function (array $nodes) use (&$find, &$stack): ?array {
        foreach ($nodes as $node) {
            if (! $node instanceof Node) {
                continue;
            }
            $stack[] = $node;
            if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && $node->name->toString() === 'mark') {
                return $stack;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $found = $find(is_array($node->$name) ? $node->$name : [$node->$name]);
                if ($found !== null) {
                    return $found;
                }
            }
            array_pop($stack);
        }

        return null;
    };
    $read = ControlFlow::read($find($stmts));

    // Two guards and three branches: the two guards go first, and no branch is missing.
    expect(array_column($read['when'], 'cond'))->toBe(['$items', '$c', '$item'])
        ->and($read)->not->toHaveKey('when_more')
        ->and($read['when_more_guards'])->toBe(2)
        ->and(ControlFlow::read([]))->toBe([]);
});

it('cuts a branch only when the branches alone are more than four, also under MAX', function () {
    $c = static fn (string $cond, bool $guard = false): array => ['kind' => 'if', 'cond' => $cond, ...($guard ? ['guard' => true] : [])];

    // Four branches and a guard on an edge (MAX 3): the guard goes, the four branches stay.
    [$four, $branches, $guards] = ControlFlow::fit([$c('$g', true), $c('$a'), $c('$b'), $c('$c'), $c('$d')], ControlFlow::MAX);
    expect(array_column($four, 'cond'))->toBe(['$a', '$b', '$c', '$d'])
        ->and([$branches, $guards])->toBe([0, 1]);

    // Five branches: the outermost goes on an edge, the innermost on an effect.
    [$inner, $branches] = ControlFlow::fit([$c('$a'), $c('$b'), $c('$c'), $c('$d'), $c('$e')], ControlFlow::MAX);
    [$outer] = ControlFlow::fit([$c('$a'), $c('$b'), $c('$c'), $c('$d'), $c('$e')], 4, 'outer');
    expect(array_column($inner, 'cond'))->toBe(['$b', '$c', '$d', '$e'])
        ->and($branches)->toBe(1)
        ->and(array_column($outer, 'cond'))->toBe(['$a', '$b', '$c', '$d']);

    // Two branches and three guards keep MAX: the two branches and the innermost guard.
    [$mixed, $branches, $guards] = ControlFlow::fit([$c('$g1', true), $c('$g2', true), $c('$a'), $c('$g3', true), $c('$b')], ControlFlow::MAX);
    expect(array_column($mixed, 'cond'))->toBe(['$a', '$g3', '$b'])
        ->and([$branches, $guards])->toBe([0, 2]);
});
