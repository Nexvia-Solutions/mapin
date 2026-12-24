<h1>{{ $bin->name }}</h1>
<p>Checked at {{ $bin->check_date }}</p>
@foreach($bin->moves as $move)
    <p>{{ $move->kind }}: {{ $move->amount }}</p>
@endforeach
