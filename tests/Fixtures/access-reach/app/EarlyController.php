<?php

namespace ReachFixture;

use Illuminate\Support\Facades\Gate;

class EarlyController extends BaseController
{
    public function __construct()
    {
        abort_unless(Gate::allows('early.view'), 403);
    }

    public function index(): string
    {
        return 'early';
    }
}
