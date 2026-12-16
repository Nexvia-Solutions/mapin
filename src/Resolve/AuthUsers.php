<?php

declare(strict_types=1);

namespace Mapin\Resolve;

use Mapin\Extract\SymbolIndex;

/**
 * The application's user model, by guard: what `auth()->user()`, `Auth::user()` and
 * `$request->user()` return, which the framework only types as the `Authenticatable` contract (or
 * not at all). Read from the booted app's `auth` config; without a boot, `App\Models\User` when
 * the project declares it, at a lower confidence, and no guard but the default (SPEC.md 3.3).
 */
final class AuthUsers
{
    /** The model of the configured guard: what the framework returns, unless code logs a user in by hand. */
    public const BOOTED_CONFIDENCE = 0.8;

    /** No boot: the conventional name, which an app may not use for its users. */
    public const GUESSED_CONFIDENCE = 0.6;

    public const GUESSED_MODEL = 'App\Models\User';

    /** @param array<string, string> $guards lowercase guard name => user model */
    public function __construct(
        public readonly ?string $default,
        public readonly array $guards,
        public readonly float $confidence,
    ) {}

    public static function none(): self
    {
        return new self(null, [], 0.0);
    }

    /** @param array<string, mixed> $auth `config('auth')` */
    public static function fromConfig(array $auth): self
    {
        $providers = is_array($auth['providers'] ?? null) ? $auth['providers'] : [];
        $modelOf = static function (mixed $provider) use ($providers): ?string {
            $model = is_string($provider) && is_array($providers[$provider] ?? null) ? ($providers[$provider]['model'] ?? null) : null;

            return is_string($model) && $model !== '' ? ltrim($model, '\\') : null;
        };

        $guards = [];
        foreach (is_array($auth['guards'] ?? null) ? $auth['guards'] : [] as $name => $guard) {
            $model = is_array($guard) ? $modelOf($guard['provider'] ?? null) : null;
            if ($model !== null) {
                $guards[strtolower((string) $name)] = $model;
            }
        }
        $defaultGuard = $auth['defaults']['guard'] ?? null;
        $default = (is_string($defaultGuard) ? ($guards[strtolower($defaultGuard)] ?? null) : null) ?? $modelOf('users');

        return new self($default, $guards, self::BOOTED_CONFIDENCE);
    }

    public static function guessed(SymbolIndex $index): self
    {
        return $index->get(self::GUESSED_MODEL)?->project === true
            ? new self(self::GUESSED_MODEL, [], self::GUESSED_CONFIDENCE)
            : self::none();
    }

    /** The user model for a guard named in the code, or the default one when the code names none. */
    public function modelFor(?string $guard): ?string
    {
        return $guard === null ? $this->default : ($this->guards[strtolower($guard)] ?? null);
    }
}
