<?php

namespace ChainsFixture\Http;

use ChainsFixture\Models\Account;
use ChainsFixture\Services\Picker;
use Illuminate\Http\Request;

class SweepController
{
    public function sweep(Request $request, Picker $picker)
    {
        $account = Account::findOrFail($request->account);
        foreach ($account->openEntries()->get() as $open) {
            $open->update(['note' => 'open']);
        }
        $found = null;
        $picker->pick($found, (int) $request->id);
        $found->update(['note' => 'picked']);
    }
}
