<?php

namespace AuthUserFixture;

use Illuminate\Routing\Controller;

class PanelController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $member = $request->user();
            if (! $member || ! $member->canSeeLedger()) {
                abort(403);
            }

            return $next($request);
        });
    }

    public function index(): string
    {
        return 'panel';
    }
}
