<h1>Recount {{ $bin->name }}</h1>
<form method="POST" action="{{ route('bins.recount', $bin->id) }}">
    @csrf
    <label for="counted">Counted</label>
    <input id="counted" name="counted">
    <button type="submit">Recount</button>
</form>
