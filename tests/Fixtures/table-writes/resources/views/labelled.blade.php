<h1>Labelled</h1>
@foreach($stores as $store)
    <p>{{ $store->labels->count() }}</p>
@endforeach
