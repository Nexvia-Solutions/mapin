<?php

namespace ReachFixture;

use Illuminate\Foundation\Auth\User;

class Member extends User
{
    /** @var string[] */
    public array $modules = [];

    public function hasLedgerAccess(string $module): bool
    {
        return $this->hasRole('ledger-admin') || in_array($module, $this->modules, true);
    }

    public function hasRole(string $role): bool
    {
        return $role === 'ledger-admin';
    }
}
