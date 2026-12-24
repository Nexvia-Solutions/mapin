<?php

namespace TableWritesFixture\Http;

use Illuminate\Http\Request;
use TableWritesFixture\Models\Club;
use TableWritesFixture\Models\Store;

/** Writes on the rows that join two models. */
class PivotController
{
    public function tag(Request $request, Store $store)
    {
        $store->tags()->attach($request->input('tag'), ['tagged_by' => 1, 'weight' => 2]);

        return back();
    }

    public function retag(Store $store)
    {
        $store->tags()->sync([1 => ['weight' => 1], 2 => ['weight' => 2, 'note' => 'top']]);

        return back();
    }

    public function retagAll(Request $request, Store $store)
    {
        $store->tags()->sync($request->input('tags', []));

        return back();
    }

    public function reweigh(Request $request, Store $store)
    {
        $store->tags()->updateExistingPivot($request->input('tag'), ['weight' => 3]);

        return back();
    }

    public function perk(Request $request, Club $club)
    {
        $club->perks()->attach($request->input('perk'));

        return back();
    }

    public function link(Store $store)
    {
        $store->members()->attach(5);

        return back();
    }

    public function unlabel(Store $store)
    {
        $store->labels()->detach();

        return back();
    }

    public function unstick(Store $store)
    {
        $store->stickers()->detach(3);

        return back();
    }

    public function group(Request $request, Store $store)
    {
        $store->groups()->attach($request->input('group'), ['role' => 'owner']);

        return back();
    }
}
