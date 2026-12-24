<h1>{{ $bin->name }}</h1>
<p>Closed at {{ $bin->closed_at }}</p>
@foreach($bin->moves as $move)
    <p>{{ $move->kind }}: {{ $move->amount }}</p>
@endforeach
