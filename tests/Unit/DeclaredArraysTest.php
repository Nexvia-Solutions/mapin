<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Mapin\Functional\Declared\DeclaredRows;
use Mapin\Functional\Declared\LiteralArrayFile;

/** @return array<string, ?string> key => parent key */
function declaredTree(array $rows): array
{
    $keyById = array_column($rows, 'key', 'id');
    $tree = [];
    foreach ($rows as $row) {
        $tree[(string) $row['key']] = $row['parent'] !== null ? $keyById[$row['parent']] : null;
    }

    return $tree;
}

it('reads a file that returns literal arrays without running it', function () {
    $menu = LiteralArrayFile::read(__DIR__.'/../Fixtures/declared/navigation.php');

    expect($menu[0])->toBe(['key' => 'sales', 'name' => 'shop.menu.sales', 'route' => 'orders.index', 'sort' => 2, 'icon' => 'cart'])
        ->and($menu[2]['name'])->toBe('Sales report')          // a concatenation of literals
        ->and($menu[3]['name'])->toBe('shop.menu.dashboard')   // __('key') is read as its key
        ->and($menu[4]['route'])->toBeNull();                  // config(...) is not run
});

it('answers null for a file that is missing, broken or returns no array', function () {
    $dir = sys_get_temp_dir().'/mapin-declared-'.getmypid();
    @mkdir($dir);
    file_put_contents($dir.'/broken.php', '<?php return [');
    file_put_contents($dir.'/scalar.php', '<?php return 5;');

    expect(LiteralArrayFile::read($dir.'/missing.php'))->toBeNull()
        ->and(LiteralArrayFile::read($dir.'/broken.php'))->toBeNull()
        ->and(LiteralArrayFile::read($dir.'/scalar.php'))->toBeNull();

    array_map('unlink', glob($dir.'/*.php') ?: []);
    @rmdir($dir);
});

it('takes the parent from the longest dotted prefix that is another row', function () {
    $rows = DeclaredRows::read(['config' => 'acl'], new Repository(['acl' => [
        ['key' => 'catalog'], ['key' => 'catalog.products.edit'], ['key' => 'catalog.products'], ['key' => 'reports.sales'],
    ]]), '/');

    expect(declaredTree($rows))->toBe(['catalog' => null, 'catalog.products.edit' => 'catalog.products', 'catalog.products' => 'catalog', 'reports.sales' => null]);
});

it('takes the parent from a field, from nesting, or not at all when the mapping says so', function () {
    $config = new Repository([
        'flat' => [['id' => 'a'], ['id' => 'b', 'under' => 'a'], ['id' => 'c', 'under' => 'c']],
        'nested' => ['tools' => ['label' => 'Tools', 'items' => [['label' => 'Import', 'items' => [['key' => 'csv']]]]]],
        'dots' => [['key' => 'a'], ['key' => 'a.b']],
    ]);

    expect(declaredTree(DeclaredRows::read(['config' => 'flat', 'key' => 'id', 'parent' => 'under'], $config, '/')))->toBe(['a' => null, 'b' => 'a', 'c' => null])
        ->and(DeclaredRows::read(['config' => 'nested', 'children' => 'items'], $config, '/'))->sequence(
            fn ($r) => $r->key->toBe('tools')->parent->toBeNull(),
            fn ($r) => $r->key->toBeNull()->parent->toBe(0),
            fn ($r) => $r->key->toBe('csv')->parent->toBe(1),
        )
        ->and(declaredTree(DeclaredRows::read(['config' => 'dots', 'parent' => null], $config, '/')))->toBe(['a' => null, 'a.b' => null]);
});

it('reads the files when the config key is missing or empty, merging them in path order', function () {
    $root = realpath(__DIR__.'/../Fixtures');
    $rows = DeclaredRows::read(['config' => 'menu.admin', 'files' => ['declared/navigation.php', 'declared/permissions.php']], new Repository(['menu' => ['admin' => []]]), (string) $root);

    expect(count($rows))->toBe(9)->and($rows[0]['key'])->toBe('sales')->and($rows[5]['key'])->toBe('sales');
});

it('does not read files outside the project', function () {
    expect(DeclaredRows::read(['files' => ['../Fixtures/declared/*.php', '/etc/*.php']], null, __DIR__))->toBe([]);
});

it('does not follow a link inside the project to a file outside it', function () {
    $base = sys_get_temp_dir().'/mapin-declared-links-'.getmypid();
    @mkdir($base.'/project/config', 0777, true);
    @mkdir($base.'/outside', 0777, true);
    file_put_contents($base.'/outside/secret.php', "<?php return [['key' => 'outside']];");
    file_put_contents($base.'/project/config/menu.php', "<?php return [['key' => 'inside']];");
    @symlink($base.'/outside/secret.php', $base.'/project/config/linked.php');
    @symlink($base.'/outside', $base.'/project/shared');

    $rows = DeclaredRows::read(['files' => ['config/*.php', 'shared/*.php']], null, $base.'/project');

    expect(array_column($rows, 'key'))->toBe(['inside']);

    @unlink($base.'/project/config/linked.php');
    @unlink($base.'/project/shared');
    array_map('unlink', [$base.'/outside/secret.php', $base.'/project/config/menu.php']);
    @rmdir($base.'/outside');
    @rmdir($base.'/project/config');
    @rmdir($base.'/project');
    @rmdir($base);
});
