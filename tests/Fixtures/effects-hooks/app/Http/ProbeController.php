<?php

namespace HooksFixture\Http;

use HooksFixture\Models\Account;
use HooksFixture\Models\Entry;
use HooksFixture\Models\Notice;
use Illuminate\Http\Request;

/** Cases where a first reading of conditions and columns went wrong. */
class ProbeController
{
    public function leak(Entry $entry)
    {
        $entry->fill(['kind' => 'a'])->save();
        $entry->update(['note' => 'b']);
    }

    public function push(Request $request)
    {
        $entries = Entry::where('id', 1)->get();
        $entries->push(Entry::find(2));

        return $entries;
    }

    public function guards(Request $request, Entry $entry)
    {
        if ($request->a) {
            return 1;
        }
        if ($request->b) {
            return 1;
        }
        if ($request->c) {
            return 1;
        }
        if ($request->d) {
            return 1;
        }
        if ($request->e) {
            return 1;
        }
        $entry->delete();
    }

    public function main(Request $request, Entry $entry)
    {
        if ($request->odd) {
            Notice::create(['x' => 1]);
        }
        if ($request->a) {
            return 1;
        }
        if ($request->b) {
            return 1;
        }
        $entry->delete();
    }

    public function elseLeft(Request $request, Entry $entry)
    {
        if ($request->a) {
            return 1;
        } else {
            $x = 2;
        }
        $entry->delete();
    }

    public function closures(Request $request)
    {
        $f = function ($e) {
            $e->kind = 'x';
        };
        $g = function (Entry $e) {
            $e->saveQuietly();
        };
        $g(new Entry);
    }

    public function aborts(Request $request, Entry $entry)
    {
        abort_if($request->a, 403);
        abort_unless($request->b, 403);
        throw_if(! $request->c, new \RuntimeException('c'));
        $entry->delete();
    }

    public function savesForm(Entry $entry)
    {
        return view('hooks.probe.saves', ['entry' => $entry]);
    }

    public function saves(Request $request, Entry $entry)
    {
        Notice::create(['text' => 'opened']);
        abort_unless($request->user(), 403);
        abort_if($request->closed, 409);
        $entry->update(['note' => 'checked']);
        if ($request->kind === 'fee') {
            Account::create(['name' => 'fee']);
        }
    }

    public function branches(Request $request, Entry $entry)
    {
        abort_if($request->closed, 403);
        if ($request->a) {
            if ($request->b) {
                if ($request->c) {
                    if ($request->d) {
                        $entry->delete();
                        if ($request->e) {
                            $entry->update(['note' => 'e']);
                        }
                    }
                }
            }
        }
    }

    public function apart(Request $request, Entry $entry)
    {
        if ($request->bulk) {
            Entry::where('kind', 'a')->update(['note' => 'x']);
        }
        $entry->update(['note' => 'y']);
        if ($request->silent) {
            Entry::withoutEvents(function () use ($request) {
                Entry::create(['account_id' => $request->account, 'amount' => 0]);
            });
        }
        Entry::create(['account_id' => $request->account, 'amount' => 1]);
    }
}
