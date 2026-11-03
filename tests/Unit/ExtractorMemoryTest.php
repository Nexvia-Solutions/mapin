<?php

declare(strict_types=1);

use Mapin\Extract\Contracts\ExtractionContext;
use Mapin\Extract\Contracts\SourceFile;
use Mapin\Extract\Php\PhpExtractor;
use PhpParser\Node\Expr\New_;
use PhpParser\NodeFinder;

/**
 * SPEC.md section 1.29: an AST is many times the size of its source, and PhpExtractor used to keep
 * every file's until the end of the build, which ran a --full of a 5,000-file project out of memory.
 * extract() now keeps only what the index needs, and statementsFor() parses a file again when the
 * resolve pass asks for it.
 */
function mapinWithTempPhpDir(callable $test): void
{
    $dir = sys_get_temp_dir().'/mapin-extractor-'.bin2hex(random_bytes(4));
    mkdir($dir);

    try {
        $test($dir);
    } finally {
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }
}

function mapinTempPhpFile(string $dir, string $name, string $source, string $lang = 'php'): SourceFile
{
    file_put_contents($dir.'/'.$name, $source);

    return new SourceFile($name, $dir.'/'.$name, $lang, md5($source));
}

it('does not keep a file\'s AST once extract() has returned', function () {
    mapinWithTempPhpDir(function (string $dir): void {
        $files = [];
        $bytes = 0;
        for ($i = 0; $i < 60; $i++) {
            $methods = '';
            for ($m = 0; $m < 40; $m++) {
                $methods .= "    public function method{$m}(int \$a, string \$b): array\n    {\n        \$x = \$this->helper(\$a) + strlen(\$b);\n\n        return ['a' => \$a, 'b' => \$b, 'x' => \$x, 'f' => fn (\$v) => \$v * 2];\n    }\n\n";
            }
            $source = "<?php\n\nnamespace App\\Gen;\n\nfinal class Generated{$i}\n{\n{$methods}    private function helper(int \$a): int\n    {\n        return \$a;\n    }\n}\n";
            $bytes += strlen($source);
            $files[] = mapinTempPhpFile($dir, "Generated{$i}.php", $source);
        }

        $extractor = new PhpExtractor;
        $ctx = new ExtractionContext($dir, booted: false);

        gc_collect_cycles();
        $before = memory_get_usage();
        foreach ($files as $file) {
            $extractor->extract($file, $ctx);
        }
        gc_collect_cycles();
        $kept = memory_get_usage() - $before;

        // The declarations and fragments that are kept come to about 7 times the source here; the
        // ASTs that used to be kept came to about 126 times. 20 sits well clear of both.
        expect($kept)->toBeLessThan($bytes * 20);
    });
});

it('parses a PHP file again with its names resolved', function () {
    mapinWithTempPhpDir(function (string $dir): void {
        $file = mapinTempPhpFile($dir, 'Thing.php', "<?php\n\nnamespace App;\n\nuse Foo\\Bar;\n\nclass Thing\n{\n    public function make(): Bar\n    {\n        return new Bar;\n    }\n}\n");

        $stmts = (new PhpExtractor)->statementsFor($file);

        expect($stmts)->not->toBeNull();
        $new = (new NodeFinder)->findFirstInstanceOf($stmts, New_::class);
        expect($new->class->toString())->toBe('Foo\\Bar');
    });
});

it('has no statements for a file that is not PHP or does not parse', function () {
    mapinWithTempPhpDir(function (string $dir): void {
        $extractor = new PhpExtractor;
        $broken = mapinTempPhpFile($dir, 'Broken.php', "<?php\n\nclass Broken {\n    public function oops(\n");
        $notPhp = mapinTempPhpFile($dir, 'README.md', "# Title\n", 'md');

        expect($extractor->statementsFor($broken))->toBeNull()
            ->and($extractor->statementsFor($notPhp))->toBeNull();
    });
});
