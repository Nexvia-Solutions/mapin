<?php

declare(strict_types=1);

namespace FieldsFixture;

class BookController
{
    public function index(): mixed
    {
        return view('fld.books.index');
    }

    public function create(): mixed
    {
        return view('fld.books.create', ['genres' => [], 'i' => 1]);
    }

    public function edit(int $id): mixed
    {
        return view('fld.books.edit', ['id' => $id]);
    }

    public function store(): mixed
    {
        return redirect()->route('books.index');
    }

    public function update(int $id): mixed
    {
        return redirect()->route('books.index');
    }

    public function import(): mixed
    {
        return redirect()->route('books.index');
    }
}
