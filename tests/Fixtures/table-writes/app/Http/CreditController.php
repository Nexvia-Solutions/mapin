<?php

namespace TableWritesFixture\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use TableWritesFixture\Models\Account;

/** Writes through the query builder, and one write through the model. */
class CreditController
{
    public function grant(int $id)
    {
        DB::table('accounts')->where('id', $id)->update(['credit' => 10, 'credit_note' => 'granted']);

        return redirect()->route('lists.accounts');
    }

    public function bulk(Request $request)
    {
        $rows = $request->input('rows', []);
        DB::table('accounts')->insert($rows);

        return back();
    }

    public function merge(Request $request)
    {
        $extra = $request->input('extra', []);
        DB::table('accounts')->updateOrInsert(['code' => $request->input('code')], ['balance' => 0, ...$extra]);

        return back();
    }

    public function bump(int $id)
    {
        DB::table('accounts')->where('id', $id)->increment('visits');

        return back();
    }

    public function central(int $id)
    {
        DB::connection('central')->table('members')->where('id', $id)->update(['tier' => 'gold']);

        return back();
    }

    public function local(int $id)
    {
        DB::table('members')->where('id', $id)->update(['tier' => 'silver']);

        return back();
    }

    public function dynamic(Request $request)
    {
        DB::connection($request->input('store'))->table('accounts')->where('id', 1)->delete();

        return back();
    }

    public function regions(Request $request)
    {
        DB::connection('central')->table('regions')->insert(['name' => $request->input('name')]);

        return back();
    }

    public function plans()
    {
        DB::connection('central')->table('plans')->upsert([['code' => 'basic', 'price' => 10]], ['code'], ['price']);

        return back();
    }

    public function branches()
    {
        DB::table('branches')->update(['open' => true]);

        return back();
    }

    public function memos()
    {
        DB::table('memos')->update(['pinned' => true]);

        return back();
    }

    public function rename(Request $request, int $id)
    {
        $account = Account::findOrFail($id);
        $account->name = $request->input('name');
        $account->save();

        return back();
    }
}
