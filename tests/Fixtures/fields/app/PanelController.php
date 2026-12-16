<?php

declare(strict_types=1);

namespace FieldsFixture;

/** A screen whose buttons send their requests from JavaScript and name the URL in a data attribute. */
class PanelController
{
    public function show(int $id): mixed
    {
        return view('fld.books.panel', ['id' => $id, 'edit' => true]);
    }

    public function archive(int $id): mixed
    {
        return response()->json(['ok' => true]);
    }

    public function syncPrices(int $id): mixed
    {
        return response()->json(['ok' => true]);
    }

    public function destroy(int $id): mixed
    {
        return response()->json(['ok' => true]);
    }
}
