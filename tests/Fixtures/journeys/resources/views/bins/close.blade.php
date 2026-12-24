<h1>Close {{ $bin->name }}</h1>
<form id="closeForm" method="POST" action="{{ route('bins.close', $bin->id) }}">
    @csrf
    <label for="counted">Counted</label>
    <input id="counted" name="counted">
    <label for="closing_note">Note</label>
    <input id="closing_note" name="closing_note" value="{{ old('closing_note') }}">
    <button type="submit">Close bin</button>
</form>
