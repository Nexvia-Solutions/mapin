<?php

declare(strict_types=1);

namespace AccessFixture;

class LoanController extends BaseDeskController
{
    private const AREA = 'loans';

    public function __construct()
    {
        $this->middleware('can:loans.manage')->only(['store', 'renew']);
        $this->middleware('loans.audit')->except('index');
    }

    public function index(): mixed
    {
        return view('ax.books.index');
    }

    public function store(): mixed
    {
        return redirect()->back();
    }

    public function renew(): mixed
    {
        return redirect()->back();
    }

    public function destroy(): mixed
    {
        $this->requireAccess();

        return redirect()->back();
    }

    private function requireAccess(): void
    {
        abort_unless(auth()->user()->hasModuleAccess(self::AREA) && auth()->user()->canPerformAction(static::AREA, 'delete'), 403);
    }
}
