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

    public function loops(Request $request)
    {
        $entries = Entry::whereIn('id', $request->ids)->where('amount', '>', 0)->orderBy('id')->lockForUpdate()->get();
        foreach ($entries as $entry) {
            if ($entry->kind === 'draft') {
                $posted = $this->post($entry);
                $entry = $posted;
            }
            $entry->update(['note' => 'untyped']);
        }
        foreach ($entries as $typed) {
            if ($typed->kind === 'draft') {
                $typed = $this->postTyped($typed);
            }
            $typed->update(['note' => 'typed']);
        }
        $more = Entry::where('account_id', 1)
            ->where(function ($q) {
                $q->where('kind', 'a')->orWhere('kind', 'b');
            })
            ->whereNotIn('id', $request->ids)
            ->where('kind', '!=', 'void')
            ->where('amount', '>', 0)
            ->where('note', '!=', '')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();
        foreach ($more as $extra) {
            $extra->update(['note' => 'long chain']);
        }
        $account = Account::findOrFail($request->account);
        foreach ($account->openEntries()->where('amount', '>', 0)->get() as $open) {
            $open->update(['note' => 'open']);
        }
        foreach ($account->newestOpenEntries()->get() as $newest) {
            $newest->update(['note' => 'newest']);
        }
        foreach ($account->entriesOrNothing(true)->get() as $either) {
            $either->update(['note' => 'either']);
        }
        $found = null;
        $this->pick($found, (int) $request->id);
        $found->update(['note' => 'picked']);
    }

    private function pick(?Entry &$found, int $id): void
    {
        $found = Entry::find($id);
    }

    private function post(Entry $draft)
    {
        return Entry::create(['kind' => 'posted', 'amount' => $draft->amount]);
    }

    private function postTyped(Entry $draft): Entry
    {
        return Entry::create(['kind' => 'posted', 'amount' => $draft->amount]);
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
