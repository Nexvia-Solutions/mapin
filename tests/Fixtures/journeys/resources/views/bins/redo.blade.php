<h1>Redo {{ $bin->name }}</h1>
<form method="POST" action="{{ route('bins.redo', $bin->id) }}">
    @csrf
    <label for="gross">Gross weight</label>
    <input id="gross" name="gross">
    <button type="submit">Redo</button>
</form>
