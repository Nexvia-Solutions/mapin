@extends('rx.layouts.app')

@section('content')
    <h1>Watering help</h1>
    {{-- The tips used to be drawn by OldTips.jsx --}}
    <div id="help-app"></div>
    <script>
        // Same reading of the soil sensor as in Sensor.jsx
        window.__help = 'https://example.test/help';
    </script>
@endsection
