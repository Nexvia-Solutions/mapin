<?php

namespace ReactFixture;

class PlantController
{
    public function index()
    {
        return view('rx.plants.index');
    }

    public function help()
    {
        return view('rx.plants.help');
    }

    public function typed()
    {
        return view('rx.plants.typed');
    }

    public function data()
    {
        return response()->json([]);
    }

    public function show($id)
    {
        return response()->json(['id' => $id]);
    }

    public function store()
    {
        return response()->json(['ok' => true]);
    }

    public function destroy($id)
    {
        return response()->json(['ok' => true]);
    }

    public function notifyMail()
    {
        return response()->json(['ok' => true]);
    }

    public function notifySms()
    {
        return response()->json(['ok' => true]);
    }
}
