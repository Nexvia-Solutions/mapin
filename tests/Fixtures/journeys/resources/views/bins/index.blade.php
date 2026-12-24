<h1>Bins</h1>
@foreach($bins as $bin)
    <p>{{ $bin->name }}: {{ $bin->counted_total }}</p>
@endforeach
