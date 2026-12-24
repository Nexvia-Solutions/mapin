<?php

namespace TableWritesFixture\Http;

use Illuminate\Support\Facades\DB;
use TableWritesFixture\Models\Account;
use TableWritesFixture\Models\ArchivedAccount;
use TableWritesFixture\Models\Branch;
use TableWritesFixture\Models\Member;
use TableWritesFixture\Models\Memo;
use TableWritesFixture\Models\Plan;
use TableWritesFixture\Models\Region;

/** One screen per way of reading each table. */
class ListController
{
    public function accounts()
    {
        return view('tw.accounts', ['rows' => Account::all()]);
    }

    public function archive()
    {
        return view('tw.archive', ['rows' => ArchivedAccount::all()]);
    }

    public function raw()
    {
        return view('tw.raw', ['rows' => DB::table('accounts')->get()]);
    }

    public function centralAccounts()
    {
        return view('tw.central-accounts', ['rows' => DB::connection('central')->table('accounts')->get()]);
    }

    public function members()
    {
        return view('tw.members', ['rows' => Member::all()]);
    }

    public function localMembers()
    {
        return view('tw.local-members', ['rows' => DB::table('members')->get()]);
    }

    public function regions()
    {
        return view('tw.regions', ['rows' => Region::all()]);
    }

    public function plans()
    {
        return view('tw.plans', ['rows' => Plan::all()]);
    }

    public function branches()
    {
        return view('tw.branches', ['rows' => Branch::all()]);
    }

    public function memos()
    {
        return view('tw.memos', ['rows' => Memo::all()]);
    }
}
