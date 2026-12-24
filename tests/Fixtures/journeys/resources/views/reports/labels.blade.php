<h1>{{ __('moves') }}</h1>
@foreach($bins as $bin)
    <p>{{ $bin->name }}</p>
@endforeach
