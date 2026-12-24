<h1>Clubs</h1>
@foreach($clubs as $club)
    <p>{{ $club->name }} {{ $club->perks->count() }}</p>
@endforeach
