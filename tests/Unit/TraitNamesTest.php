<?php

declare(strict_types=1);

use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Contracts\SourceFile;
use Mapin\Extract\Php\PhpExtractor;
use Mapin\Graph\EdgeType;

/*
 * The names of the traits a class uses are read before NameResolver reaches them, so the declaration
 * pass resolves them itself against the file's imports, a group import included. The source is a
 * string here: a fixture file with a group import would be split by the code style fixer.
 */
it('resolves every trait name against the imports, a group import and an alias included', function () {
    $dir = sys_get_temp_dir().'/mapin-traits-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $source = <<<'PHP'
        <?php

        namespace App\Http;

        use App\Traits\{Audits, Stamps as Marks};
        use App\Concerns\Guards;

        class Desk
        {
            use Audits, Marks, Guards, Local, \Vendor\Pkg\Qualified, Sub\Nested;
        }
        PHP;
    file_put_contents($dir.'/Desk.php', $source);

    try {
        $fragment = (new PhpExtractor)->extract(new SourceFile('Desk.php', $dir.'/Desk.php', 'php', md5($source)), new ExtractionContext($dir, booted: false));
    } finally {
        unlink($dir.'/Desk.php');
        rmdir($dir);
    }

    $class = array_values(array_filter($fragment->nodes, static fn ($node): bool => $node->key === 'class:App\Http\Desk'))[0];
    $edges = array_map(static fn ($edge): string => $edge->toKey, array_values(array_filter($fragment->edges, static fn ($edge): bool => $edge->type === EdgeType::UsesTrait)));
    $expected = ['App\Traits\Audits', 'App\Traits\Stamps', 'App\Concerns\Guards', 'App\Http\Local', 'Vendor\Pkg\Qualified', 'App\Http\Sub\Nested'];

    expect($class->meta['traits'])->toBe($expected)
        ->and($edges)->toBe(array_map(static fn (string $trait): string => 'class:'.$trait, $expected));
});
