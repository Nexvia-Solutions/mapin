<?php

namespace AuthUserFixture;

use Illuminate\Foundation\Auth\User;

class Member extends User
{
    public function canSeeLedger(): bool
    {
        return $this->can('ledger.view');
    }
}
