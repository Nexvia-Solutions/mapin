<h1>Check an entry</h1>
<form method="POST" action="{{ route('probe.saves', $entry) }}">
    @csrf
    <label for="kind">Kind</label>
    <input id="kind" name="kind">
    <button type="submit">Check entry</button>
</form>
