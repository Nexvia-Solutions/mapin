<?php

declare(strict_types=1);

use ConstantsFixture\DeskController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Mapin\Store\SqliteStore;

/*
 * SPEC.md section 4.6: an ability written as a class constant or a backed enum case of another
 * class (`Roles::ADMIN`, `Ability::Export->value`) is read as the string it holds, through the
 * constants the build keeps for every project class. Fixtures in tests/Fixtures/access-constants.
 */
beforeEach(function () {
    File::copyDirectory(__DIR__.'/../Fixtures/access-constants/app', $this->app->basePath('app/ConstantsFixture'));
    File::copyDirectory(__DIR__.'/../Fixtures/access-constants/resources/views', $this->app->basePath('resources/views/cx'));
    config(['mapin.paths' => ['app/ConstantsFixture', 'resources/views/cx'], 'mapin.auto_paths' => false]);

    Route::get('/desk', [DeskController::class, 'index'])->name('desk.index');
    Route::post('/desk', [DeskController::class, 'store'])->name('desk.store');
});

afterEach(function () {
    File::deleteDirectory($this->app->basePath('app/ConstantsFixture'));
    File::deleteDirectory($this->app->basePath('resources/views/cx'));
    @unlink(config('mapin.storage'));
});

/** @return string[] "edge type -> target key" of every access edge leaving one node */
function constantChecksOf(string $fromKey): array
{
    $stmt = (new SqliteStore(config('mapin.storage')))->pdo()->prepare(
        "SELECT DISTINCT e.type || ' -> ' || t.key FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
         WHERE f.key = ? AND e.type IN ('checks_permission', 'checks_role') ORDER BY 1",
    );
    $stmt->execute([$fromKey]);

    return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

function constantDesk(string $method): string
{
    return 'method:ConstantsFixture\DeskController::'.$method;
}

it('reads a constant of another class, an array of them with self:: inside, and an array_merge of those', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(constantChecksOf(constantDesk('index')))->toBe(['checks_role -> role:Admin', 'checks_role -> role:admin', 'checks_role -> role:clerk'])
        ->and(constantChecksOf(constantDesk('store')))->toBe(['checks_role -> role:Admin', 'checks_role -> role:admin', 'checks_role -> role:auditor', 'checks_role -> role:clerk']);
});

it('reads a concatenation of constants and a backed enum case, with ->value or alone', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(constantChecksOf(constantDesk('update')))->toBe(['checks_permission -> permission:loans.edit'])
        ->and(constantChecksOf(constantDesk('export')))->toBe(['checks_permission -> permission:books.archive', 'checks_permission -> permission:books.export']);
});

it('finds a constant the class inherits from its parent or an interface', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(constantChecksOf(constantDesk('inherited')))->toBe(['checks_permission -> permission:desk.audit', 'checks_permission -> permission:desk.open']);
});

it('keeps as dynamic what it cannot read: a pure enum case, a missing constant, a number and a vendor class constant', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $exprs = (new SqliteStore(config('mapin.storage')))->pdo()->query(
        "SELECT json_extract(e.meta, '$.expr') FROM edges e JOIN nodes f ON f.id = e.from_id JOIN nodes t ON t.id = e.to_id
         WHERE f.key = '".constantDesk('unreadable')."' AND t.key = 'permission:(dynamic)' ORDER BY e.line",
    )->fetchAll(PDO::FETCH_COLUMN);

    expect(constantChecksOf(constantDesk('unreadable')))->toBe(['checks_permission -> permission:(dynamic)'])
        ->and($exprs)->toBe(['\ConstantsFixture\Shade::Red', '\ConstantsFixture\Roles::MISSING', '\ConstantsFixture\Roles::LEVEL', '\Symfony\Component\HttpFoundation\Request::METHOD_GET']);
});

it('reads them in a Blade template too', function () {
    Artisan::call('mapin:build', ['--full' => true]);

    expect(constantChecksOf('file:resources/views/cx/desk.blade.php'))->toBe(['checks_permission -> permission:books.export', 'checks_role -> role:admin']);
});

it('keeps reading them when an incremental build re-reads only the caller', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    File::append($this->app->basePath('app/ConstantsFixture/DeskController.php'), "\n");

    Artisan::call('mapin:build');

    expect(constantChecksOf(constantDesk('index')))->toBe(['checks_role -> role:Admin', 'checks_role -> role:admin', 'checks_role -> role:clerk']);
});

it('reads the caller again when the class that declares the constant changes it', function () {
    Artisan::call('mapin:build', ['--full' => true]);
    $roles = $this->app->basePath('app/ConstantsFixture/Roles.php');
    File::put($roles, str_replace("ADMIN = 'admin'", "ADMIN = 'administrator'", File::get($roles)));

    Artisan::call('mapin:build');

    expect(constantChecksOf(constantDesk('index')))->toBe(['checks_role -> role:Admin', 'checks_role -> role:administrator', 'checks_role -> role:clerk'])
        ->and(constantChecksOf('file:resources/views/cx/desk.blade.php'))->toContain('checks_role -> role:administrator');
});
