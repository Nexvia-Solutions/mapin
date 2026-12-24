<h1>Stock</h1>
<p>{{ $moves }} bins</p>
@foreach($bins as $bin)
    <p>{{ $bin->name }}: {{ $bin->shelf->stock_level }}</p>
@endforeach
