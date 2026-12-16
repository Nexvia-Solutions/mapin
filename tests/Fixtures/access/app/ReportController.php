<?php

declare(strict_types=1);

namespace AccessFixture;

class ReportController
{
    public function __invoke(): mixed
    {
        abort_unless(auth()->user()->hasRole('admin|librarian'), 403);
        abort_if(! userMay('reports.view'), 403);

        return view('ax.books.index');
    }

    public function publicStats(): mixed
    {
        return response()->json([]);
    }
}
