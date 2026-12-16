<?php

declare(strict_types=1);

use Mapin\Extract\ClassMeta;
use Mapin\Extract\SymbolIndex;
use Mapin\Resolve\AuthUsers;

it('reads the user model of every guard and the default one from the auth config', function () {
    $users = AuthUsers::fromConfig([
        'defaults' => ['guard' => 'Web'],
        'guards' => [
            'web' => ['driver' => 'session', 'provider' => 'users'],
            'api' => ['driver' => 'token', 'provider' => 'tokens'],
            'clerks' => ['driver' => 'session', 'provider' => 'clerks'],
        ],
        'providers' => [
            'users' => ['driver' => 'eloquent', 'model' => '\Shop\Member'],
            'tokens' => ['driver' => 'database', 'table' => 'tokens'],
            'clerks' => ['driver' => 'eloquent', 'model' => 'Shop\Clerk'],
        ],
    ]);

    expect($users->default)->toBe('Shop\Member')
        ->and($users->modelFor('CLERKS'))->toBe('Shop\Clerk')
        ->and($users->modelFor('api'))->toBeNull()
        ->and($users->confidence)->toBe(AuthUsers::BOOTED_CONFIDENCE);
});

it('falls back to the users provider when the default guard has no model', function () {
    $users = AuthUsers::fromConfig([
        'defaults' => ['guard' => 'missing'],
        'providers' => ['users' => ['driver' => 'eloquent', 'model' => 'Shop\Member']],
    ]);

    expect($users->default)->toBe('Shop\Member');
});

it('guesses App\Models\User without a boot, only when the project declares it', function () {
    $index = new SymbolIndex;
    expect(AuthUsers::guessed($index)->default)->toBeNull();

    $index->addClass(new ClassMeta('App\Models\User', 'class', 'app/Models/User.php', 1, null, project: true));
    $guessed = AuthUsers::guessed($index);

    expect($guessed->default)->toBe('App\Models\User')
        ->and($guessed->modelFor('admin'))->toBeNull()
        ->and($guessed->confidence)->toBe(AuthUsers::GUESSED_CONFIDENCE);
});
