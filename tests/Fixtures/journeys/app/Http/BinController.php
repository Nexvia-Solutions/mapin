<?php

namespace JourneyFixture\Http;

use Illuminate\Http\Request;
use JourneyFixture\Models\Bin;
use JourneyFixture\Services\Logbook;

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

    public function checkForm($id)
    {
        $bin = Bin::findOrFail($id);

        return view('jr.bins.check', compact('bin'));
    }

    public function check(Request $request, $id)
    {
        $bin = Bin::findOrFail($id);
        if ($bin->status === 'checked') {
            return redirect()->route('bins.show', $bin->id)->with('warning', 'This bin is checked already: open the bin again to weigh it.');
        }
        try {
            $bin->check((float) $request->input('gross'), (string) $request->input('check_note'));
            if ($request->boolean('adjust')) {
                $this->adjust($bin, (float) $request->input('loss'));
            }
            if ($request->boolean('refill')) {
                $this->refill($bin, (float) $request->input('refill'));
            }
        } catch (\Exception $e) {
            return back()->with('error', 'Could not check the bin, try again: '.$e->getMessage());
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Bin checked.']);
        }

        return redirect()->route('bins.show', $bin->id)->with('success', 'Bin checked.');
    }

    public function summary()
    {
        return response()->json(Bin::where('status', 'open')->get(['name', 'gross_weight']));
    }

    public function dashboard()
    {
        return view('jr.dashboard');
    }

    private function adjust(Bin $bin, float $loss): void
    {
        app(Logbook::class)->record($bin, $loss, 'adjust');
    }

    private function refill(Bin $bin, float $amount): void
    {
        if ($amount > 0) {
            app(Logbook::class)->record($bin, $amount, 'refill');
        }
    }
}
