<?php

namespace JourneyFixture\Http;

use Illuminate\Http\Request;
use JourneyFixture\Models\Bin;
use JourneyFixture\Services\Ledger;

class BinController
{
    public function index()
    {
        $bins = Bin::orderBy('name')->get();

        return view('jr.bins.index', compact('bins'));
    }

    public function show($id)
    {
        $bin = Bin::with('moves')->findOrFail($id);

        return view('jr.bins.show', compact('bin'));
    }

    public function closeForm($id)
    {
        $bin = Bin::findOrFail($id);

        return view('jr.bins.close', compact('bin'));
    }

    public function close(Request $request, $id)
    {
        $bin = Bin::findOrFail($id);
        if ($bin->status === 'closed') {
            return redirect()->route('bins.show', $bin->id)->with('warning', 'This bin is closed already: open the bin again to count it.');
        }
        try {
            $bin->close((float) $request->input('counted'), (string) $request->input('closing_note'));
            if ($request->boolean('adjust')) {
                $this->adjust($bin, (float) $request->input('difference'));
            }
            if ($request->boolean('refill')) {
                $this->refill($bin, (float) $request->input('refill'));
            }
        } catch (\Exception $e) {
            return back()->with('error', 'Could not close the bin, try again: '.$e->getMessage());
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Bin closed.']);
        }

        return redirect()->route('bins.show', $bin->id)->with('success', 'Bin closed.');
    }

    public function summary()
    {
        return response()->json(Bin::where('status', 'open')->get(['name', 'counted_total']));
    }

    public function dashboard()
    {
        return view('jr.dashboard');
    }

    private function adjust(Bin $bin, float $difference): void
    {
        app(Ledger::class)->record($bin, $difference, 'adjust');
    }

    private function refill(Bin $bin, float $amount): void
    {
        if ($amount > 0) {
            app(Ledger::class)->record($bin, $amount, 'refill');
        }
    }
}
