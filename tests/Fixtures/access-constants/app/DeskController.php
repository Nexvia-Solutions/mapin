<?php

declare(strict_types=1);

namespace ConstantsFixture;

use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Request;

class DeskController extends BaseDesk implements DeskRules
{
    public function index(): mixed
    {
        abort_unless(auth()->user()->hasRole(Roles::STAFF), 403);

        return view('cx.desk');
    }

    public function store(): mixed
    {
        abort_unless(auth()->user()->hasRole(array_merge(Roles::STAFF, ['auditor'])), 403);

        return redirect('/desk');
    }

    public function update(): mixed
    {
        $this->authorize(Roles::EDIT);

        return redirect('/desk');
    }

    public function export(): mixed
    {
        Gate::authorize(Ability::Export->value);
        abort_unless(auth()->user()->can(Ability::Archive), 403);

        return redirect('/desk');
    }

    public function inherited(): mixed
    {
        $this->authorize(self::AUDIT);
        $this->authorize(static::DESK);

        return redirect('/desk');
    }

    public function unreadable(): mixed
    {
        $this->authorize(Shade::Red);
        $this->authorize(Roles::MISSING);
        $this->authorize(Roles::LEVEL);
        $this->authorize(Request::METHOD_GET);

        return redirect('/desk');
    }
}
