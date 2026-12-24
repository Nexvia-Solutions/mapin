<h1>Tags</h1>
@foreach($tags as $tag)
    <p>{{ $tag->name }} {{ $tag->stores_count }}</p>
@endforeach
