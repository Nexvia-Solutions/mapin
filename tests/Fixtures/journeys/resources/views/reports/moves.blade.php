@foreach($bins as $bin)
    <h2>{{ $bin->name }}</h2>
    @foreach($bin->moves as $move)
        <p>{{ $move->kind }}</p>
    @endforeach
@endforeach
