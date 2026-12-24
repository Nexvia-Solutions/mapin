<h1>Closed today</h1>
@foreach($rows as $row)
    <p>{{ $row->name }}: {{ $row->counted_total }}</p>
@endforeach
