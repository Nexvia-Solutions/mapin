<h1>New order</h1>
<form method="POST" action="{{ route('orders.store') }}">
    @csrf
    <label for="customer">Customer</label>
    <input id="customer" name="customer_id">
    <button type="submit">Place order</button>
</form>
<form method="POST" action="{{ route('orders.destroy', 1) }}">
    @csrf
    @method('DELETE')
    <button type="submit">Delete order</button>
</form>
