<h1>Check {{ $bin->name }}</h1>
<form id="checkForm" method="POST" action="{{ route('bins.check', $bin->id) }}">
    @csrf
    <label for="gross">Gross weight</label>
    <input id="gross" name="gross">
    <label for="check_note">Note</label>
    <input id="check_note" name="check_note" value="{{ old('check_note') }}">
    <button type="submit">Check bin</button>
</form>
