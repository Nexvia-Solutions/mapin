<h1>Stamp dates</h1>
@foreach($stamps as $stamp)
    <p>{{ $stamp->stamped_at }}</p>
@endforeach
