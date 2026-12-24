<?php

namespace JourneyFixture\Http;

use Illuminate\Http\Request;
use JourneyFixture\Models\Bin;
use JourneyFixture\Models\Crate;
use JourneyFixture\Models\Move;
use JourneyFixture\Models\Stamp;
use JourneyFixture\Services\Logbook;

/** Handlers that each make one journey answer hard to get right. */
class ProbeController
{
    // adjust() entered twice and refill() once: three ways into Logbook::record.
    public function three(Request $request, $id)
    {
        $bin = Bin::findOrFail($id);
        if ($request->boolean('first')) {
            $this->adjust($bin, 1);
        }
        if ($request->boolean('second')) {
            $this->adjust($bin, 2);
        }
        if ($request->boolean('refill')) {
            $this->refill($bin, 3);
        }

        return back();
    }

    // A flash with no condition holds for every way out after it.
    public function chained(Request $request, $id)
    {
        $bin = Bin::findOrFail($id);
        session()->flash('warning', 'Holds for both.');
        if ($request->boolean('a')) {
            return redirect()
                ->route('bins.show', $bin->id)
                ->with('success', 'Way A.');
        }

        return redirect()
            ->route('bins.index')
            ->with('success', 'Way B.');
    }

    // The same way out under two conditions.
    public function twice(Request $request, $id)
    {
        if ($request->boolean('x')) {
            return redirect()->route('bins.index')->with('error', 'Same text.');
        }
        Bin::findOrFail($id)->check(1, 'n');
        if ($request->boolean('y')) {
            return redirect()->route('bins.index')->with('error', 'Same text.');
        }

        return back();
    }

    // One route for the form (GET) and for what it sends (POST).
    public function redo(Request $request, $id)
    {
        $bin = Bin::findOrFail($id);
        if ($request->isMethod('get')) {
            return view('jr.bins.redo', compact('bin'));
        }
        $bin->check((float) $request->input('gross'), 'redo');

        return redirect()->route('bins.show', $bin->id);
    }

    // Two ways into a save whose hook calls one write from two places: four ways to it.
    public function relabel(Request $request, $id)
    {
        $crate = Crate::findOrFail($id);
        if ($request->boolean('front')) {
            $this->label($crate, 'front');
        } else {
            $this->label($crate, 'back');
        }

        return back();
    }

    // The same observer woken from two places, one in each branch.
    public function split(Request $request, $id)
    {
        if ($request->boolean('in')) {
            Move::create(['bin_id' => $id, 'quantity' => 1]);
        } else {
            Move::create(['bin_id' => $id, 'quantity' => -1]);
        }

        return back();
    }

    private function label(Crate $crate, string $label): void
    {
        $crate->label = $label;
        $crate->save();
    }

    private function adjust(Bin $bin, float $loss): void
    {
        app(Logbook::class)->record($bin, $loss, 'adjust');
    }

    private function refill(Bin $bin, float $amount): void
    {
        app(Logbook::class)->record($bin, $amount, 'refill');
    }

    // Stamp has no $fillable: its columns are only its casts, and a column only it writes still tells
    // a screen apart.
    public function stamp(Request $request, $id)
    {
        Stamp::create(['bin_id' => $id, 'stamp_code' => $request->input('code'), 'stamped_at' => now()]);

        return back();
    }
}
