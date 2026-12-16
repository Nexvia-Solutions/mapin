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

    public function mayAudit(): bool
    {
        if ($this->hasRole('auditor')) {
            return true;
        }

        return false;
    }

    public function hasRole(string $role): bool
    {
        return $role === 'ledger-admin';
    }
}
