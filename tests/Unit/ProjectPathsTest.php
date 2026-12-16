<?php

declare(strict_types=1);

use Mapin\Extract\Blade\ViewRoots;
use Mapin\Support\ProjectPaths;

function projectPathsTestRoot(array $composer, array $dirs): string
{
    $root = sys_get_temp_dir().'/mapin-project-paths-'.bin2hex(random_bytes(6));
    mkdir($root);
    file_put_contents($root.'/composer.json', json_encode($composer));
    foreach ($dirs as $dir) {
        mkdir($root.'/'.$dir, 0777, true);
    }

    return $root;
}

it('reads the code the root composer.json autoloads, leaving out what is not the running app', function () {
    $root = projectPathsTestRoot([
        'autoload' => [
            'psr-4' => [
                'App\\' => 'app/',
                'Acme\\Admin\\' => 'packages/Acme/Admin/src',
                'Acme\\Shop\\' => ['./packages/Acme/Shop/src/', 'packages/Acme/Shop/legacy'],
                'Database\\Factories\\' => 'database/factories/',
                'Root\\' => '',
                'Gone\\' => 'packages/Gone/src',
            ],
            'classmap' => ['database/seeds', 'lib/Legacy'],
            'files' => ['bootstrap/helpers.php'],
        ],
        'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/', 'Dev\\' => 'dev/']],
    ], ['app', 'packages/Acme/Admin/src', 'packages/Acme/Shop/src', 'packages/Acme/Shop/legacy', 'database/factories', 'database/seeds', 'lib/Legacy', 'bootstrap', 'dev', 'tests']);
    file_put_contents($root.'/bootstrap/helpers.php', '<?php');

    expect(ProjectPaths::fromComposer($root))->toBe([
        'app',
        'packages/Acme/Admin/src',
        'packages/Acme/Shop/src',
        'packages/Acme/Shop/legacy',
        'lib/Legacy',
        'bootstrap/helpers.php',
    ]);
});

it('returns nothing when there is no composer.json to read', function () {
    expect(ProjectPaths::fromComposer(sys_get_temp_dir().'/mapin-no-such-dir-'.bin2hex(random_bytes(4))))->toBe([]);
});

it('adds only what the configured paths do not already cover', function () {
    expect(ProjectPaths::merge(
        ['app', 'routes', 'resources/views', 'docs'],
        ['app', 'app/Models', 'packages/Acme/Admin/src', 'packages/Acme/Admin/src/Resources/views', 'resources/views/vendor/admin', 'packages/Acme', 'vendor/acme/x'],
    ))->toBe(['app', 'routes', 'resources/views', 'docs', 'packages/Acme']);
});

it('keeps a configured path even where a candidate would be skipped', function () {
    expect(ProjectPaths::merge(['app', 'database/migrations'], ['database/factories']))->toBe(['app', 'database/migrations']);
});

it('names a view by the deepest root it sits under', function () {
    $roots = ViewRoots::sorted([
        'resources/views' => '',
        'resources/views/vendor/admin' => 'admin::',
        'packages/Acme/Admin/src/Resources/views' => 'admin::',
    ]);

    expect(ViewRoots::nameFor('resources/views/orders/index.blade.php', $roots))->toBe('orders.index')
        ->and(ViewRoots::nameFor('resources/views/vendor/admin/catalog/index.blade.php', $roots))->toBe('admin::catalog.index')
        ->and(ViewRoots::nameFor('packages/Acme/Admin/src/Resources/views/catalog/index.blade.php', $roots))->toBe('admin::catalog.index')
        ->and(ViewRoots::nameFor('modules/Blog/views/post.blade.php', $roots))->toBe('modules.Blog.views.post')
        ->and(ViewRoots::nameFor('resources/views/orders/index.blade.php', ViewRoots::DEFAULT))->toBe('orders.index');
});

it('reads the view finder, leaving out what sits outside the project', function () {
    $root = projectPathsTestRoot([], ['resources/views', 'resources/views/vendor/admin', 'packages/Acme/Admin/views', 'packages/Acme/Blog/views']);
    $outside = sys_get_temp_dir().'/mapin-outside-'.bin2hex(random_bytes(4));
    mkdir($outside);
    $finder = new class($root, $outside)
    {
        public function __construct(private string $root, private string $outside) {}

        public function getPaths(): array
        {
            return [$this->root.'/resources/views'];
        }

        public function getHints(): array
        {
            return [
                'blog' => [$this->root.'/packages/Acme/Blog/views'],
                'admin' => [$this->root.'/resources/views/vendor/admin', $this->root.'/packages/Acme/Admin/views'],
                'mail' => [$this->outside],
                'alias' => [$this->root.'/packages/Acme/Blog/views'],
            ];
        }
    };

    expect(ViewRoots::fromFinder($finder, $root))->toBe([
        'resources/views/vendor/admin' => 'admin::',
        'packages/Acme/Admin/views' => 'admin::',
        'packages/Acme/Blog/views' => 'alias::',
        'resources/views' => '',
    ]);
});
