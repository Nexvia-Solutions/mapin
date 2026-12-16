<?php

declare(strict_types=1);

namespace AccessFixture;

use Illuminate\Support\Facades\Gate;

class AccessRules
{
    public function boot(): void
    {
        Gate::define('books.view', fn ($user) => true);
        Gate::define('books.orphan', fn ($user) => false);
    }
}
