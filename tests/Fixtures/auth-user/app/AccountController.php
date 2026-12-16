<?php

namespace AuthUserFixture;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AccountController
{
    public function helper(): bool
    {
        return auth()->user()->canSeeLedger();
    }

    public function fromRequest(Request $request): bool
    {
        return $request->user()->canSeeLedger();
    }

    public function facade(): bool
    {
        return Auth::user()->canSeeLedger();
    }

    public function stored(): bool
    {
        $member = auth()->user();

        return $member->canSeeLedger();
    }

    public function clerk(Request $request): bool
    {
        return Auth::guard('clerks')->user()->canCloseDrawer()
            && auth('clerks')->user()->canCloseDrawer()
            && $request->user('clerks')->canCloseDrawer();
    }

    public function anyGuard(string $guard): bool
    {
        return Auth::guard($guard)->user()->canCloseDrawer();
    }
}
