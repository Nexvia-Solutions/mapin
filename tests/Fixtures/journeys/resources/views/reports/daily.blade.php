<h1>Checked today</h1>
@foreach($rows as $row)
    <p>{{ $row->name }}: {{ $row->gross_weight }} ({{ $row->check_note }})</p>
@endforeach
