@extends('fld.layouts.main')
@section('title', 'Bulk edit')
@section('content')
<v-bulk-edit></v-bulk-edit>
@endsection
@pushOnce('scripts')
<script type="text/x-template" id="v-bulk-edit-template">
    <form method="POST" action="{{ route('books.import') }}">
        @csrf
        <label for="bulk-price">New price</label>
        <input id="bulk-price" name="price" type="number" required>
        <label>Reason <input name="reason"></label>
        <p v-if="errors.price">@{{ errors.price }}</p>
        <button type="submit">Apply</button>
    </form>
</script>
<script type="text/html" id="v-bulk-row-template">
    <input name="row_note" aria-label="Row note">
</script>
<script type="text/x-handlebars-template">
    <input name="tag" aria-label="Tag">
</script>
<script type="module">
    const row = '<input name="from_module">';
</script>
<script>
    document.write('<input name="from_plain_script">');
</script>
<script type="application/json">{"html": "<input name='from_json'>"}</script>
@endPushOnce
