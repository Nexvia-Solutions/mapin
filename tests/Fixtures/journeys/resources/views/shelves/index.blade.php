<h1>Shelves</h1>
@foreach($shelves as $shelf)
    <p>{{ $shelf->name }}: {{ $shelf->stock_level }}</p>
@endforeach
