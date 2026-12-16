<?php

namespace ReachFixture;

use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Gate;

class StaticController extends BaseController implements HasMiddleware
{
    /** @return array<int, string> */
    public static function middleware(): array
    {
        return [];
    }

    public function __construct()
    {
        abort_unless(Gate::allows('static.view'), 403);
    }

    public function index(): string
    {
        return 'static';
    }
}
