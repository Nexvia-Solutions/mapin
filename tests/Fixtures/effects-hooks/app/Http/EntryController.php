<?php

namespace HooksFixture\Http;

use HooksFixture\Models\Account;
use HooksFixture\Models\Entry;
use HooksFixture\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EntryController
{
    public function store(Request $request)
    {
        if ($request->boolean('dry_run')) {
            return back()->with('info', 'Nothing was saved.');
        }
        $account = Account::find($request->input('account_id'));
        if (! $account) {
            return back()->with('error', 'Choose an account that exists.');
        }
        Entry::create(['account_id' => $account->id, 'amount' => $request->input('amount'), 'kind' => $request->input('kind')]);

        return back()->with('success', 'Saved.');
    }

    public function post(Request $request, Ledger $ledger)
    {
        $ledger->record((int) $request->input('account_id'), (float) $request->input('amount'), 'transfer');

        return back();
    }

    public function edit(Request $request, Entry $entry)
    {
        $entry->note = $request->input('note');
        $entry->amount = $request->input('amount');
        $entry->save();

        return back();
    }

    public function bump(Entry $entry)
    {
        // On the model: updating and updated, never saving or saved.
        $entry->increment('amount');

        return back();
    }

    public function quiet(Request $request, Entry $entry)
    {
        $entry->note = 'quiet';
        $entry->saveQuietly();
        Entry::withoutEvents(function () use ($request) {
            Entry::create(['account_id' => $request->input('account_id'), 'amount' => 0]);
        });

        return back();
    }

    public function bulk(Request $request, Account $account)
    {
        Entry::where('account_id', $account->id)->update(['note' => 'bulk']);
        Entry::whereKey($request->input('id'))->increment('amount');
        Entry::insert([['account_id' => $account->id, 'amount' => 1]]);
        Entry::upsert([['id' => 1, 'amount' => 2]], ['id'], ['amount']);
        DB::table('entries')->insert(['account_id' => $account->id, 'amount' => 3]);
        $account->entries()->update(['note' => 'through the relation']);
        $account->entries()->create(['amount' => 4]);
        $account->bump(5);

        return back();
    }

    public function destroy(Entry $entry)
    {
        $entry->delete();

        return back();
    }

    public function settle(Request $request)
    {
        $account = Account::where('id', $request->input('account_id'))->first();
        $account->settle();

        return back();
    }

    public function create()
    {
        return view('hooks.entries.create');
    }
}
