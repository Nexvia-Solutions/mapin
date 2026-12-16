@extends('fld.layouts.main')
@section('title', 'Books')
@section('content')
<form method="GET" action="{{ route('books.index') }}">
    <input type="search" name="q" placeholder="{{ __('books.placeholders.search') }}">
    <button type="submit" class="btn btn-primary">{{ __('books.actions.search') }}</button>
</form>
<a href="{{ route('books.create') }}" class="btn btn-success"><i class="fa fa-plus"></i> {{ __('books.actions.new') }}</a>
<a href="{{ route('books.index') }}">Plain link, not an action</a>
@endsection
