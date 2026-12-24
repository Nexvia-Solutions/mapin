<?php

namespace TableWritesFixture\Http;

use Illuminate\Support\Facades\DB;
use TableWritesFixture\Models\Club;
use TableWritesFixture\Models\Store;
use TableWritesFixture\Models\Tag;

/** Screens that load a relation from either model, one that queries the pivot, one that does not see it. */
class PivotListController
{
    public function tagged()
    {
        return view('tw.tagged', ['stores' => Store::with('tags')->get()]);
    }

    public function tagCloud()
    {
        return view('tw.tag-cloud', ['tags' => Tag::withCount('stores')->get()]);
    }

    public function rawTags()
    {
        return view('tw.raw-tags', ['rows' => DB::table('store_tag')->get()]);
    }

    public function storeTags(Store $store)
    {
        return view('tw.store-tags', ['ids' => $store->tagIds()]);
    }

    public function stores()
    {
        return view('tw.stores', ['rows' => Store::all()]);
    }

    public function clubs()
    {
        return view('tw.clubs', ['clubs' => Club::with('perks')->get()]);
    }

    public function labelled()
    {
        return view('tw.labelled', ['stores' => Store::with('labels')->get()]);
    }
}
