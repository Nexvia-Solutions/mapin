<h1>New entry</h1>
<form method="POST" action="{{ route('entries.post') }}">
    @csrf
    <label for="account">Account</label>
    <input id="account" name="account_id">
    <label for="amount">Amount</label>
    <input id="amount" name="amount">
    <button type="submit">Post entry</button>
</form>
