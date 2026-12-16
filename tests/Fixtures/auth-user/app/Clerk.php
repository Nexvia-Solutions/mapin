<?php

namespace AuthUserFixture;

use Illuminate\Foundation\Auth\User;

class Clerk extends User
{
    public function canCloseDrawer(): bool
    {
        return $this->can('drawer.close');
    }
}
