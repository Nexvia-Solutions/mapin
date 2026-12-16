<?php

declare(strict_types=1);

namespace AccessFixture;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BookController
{
    public function index(): mixed
    {
        $this->authorize('books.view');

        return view('ax.books.index');
    }

    public function show(int $id): mixed
    {
        if (! auth()->user()->can('books.view')) {
            abort(403);
        }

        return view('ax.books.show', ['id' => $id]);
    }

    public function store(Request $request): mixed
    {
        Gate::authorize('books.create');

        return redirect()->back();
    }

    public function update(Request $request, int $id): mixed
    {
        $this->guardEditor();

        return redirect()->back();
    }

    public function destroy(int $id): mixed
    {
        // Nothing asks who is calling.
        return redirect()->back();
    }

    public function export(): mixed
    {
        // Only a value: the answer is returned, nothing stops the request.
        $allowed = auth()->user()->can('books.export');

        return response()->json(['allowed' => $allowed]);
    }

    public function dynamic(Request $request): mixed
    {
        $this->authorize($request->input('ability'));

        return redirect()->back();
    }

    private function guardEditor(): void
    {
        abort_unless(auth()->user()->hasPermissionTo('books.edit'), 403);
    }

    public function reopen(): mixed
    {
        abort_unless($this->mayReopen(), 403);

        return redirect()->back();
    }

    public function peek(): mixed
    {
        $allowed = $this->mayReopen();

        return view('ax.books.index', ['allowed' => $allowed]);
    }

    private function mayReopen(): bool
    {
        return auth()->user()->can('books.reopen');
    }
}
