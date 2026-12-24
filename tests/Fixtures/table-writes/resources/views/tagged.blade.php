<h1>Tagged</h1>
@foreach($stores as $store)
    @foreach($store->tags as $tag)
        <p>{{ $tag->name }} {{ $tag->pivot->weight }}</p>
    @endforeach
@endforeach
