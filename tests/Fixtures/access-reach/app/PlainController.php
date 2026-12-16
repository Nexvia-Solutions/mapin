<?php

namespace ReachFixture;

use Illuminate\Support\Facades\Gate;

class PlainController
{
    public function __construct()
    {
        abort_unless(Gate::allows('plain.view'), 403);
    }

    public function index(): string
    {
        return 'plain';
    }
}
