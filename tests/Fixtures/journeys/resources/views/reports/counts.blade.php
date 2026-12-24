@foreach($bins as $bin)
    <p>{{ $bin->name }}: {{ $bin->moves_count }}</p>
@endforeach
