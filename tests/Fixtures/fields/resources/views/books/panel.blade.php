@extends('fld.layouts.main')
@section('title', 'Book panel')
@section('content')
<div class="card">
    <div class="card-header">Book panel</div>
    <button type="button" class="btn btn-primary" id="btn-archive" onclick="archive()" data-url="{{ route('books.archive', $id) }}">Archive</button>
    <button type="button" class="btn btn-success" id="btn-prices" data-url="{{ route('books.update', ':id') }}" data-url-prices="{{ route('books.prices.sync', ':id') }}">Save prices</button>
    <button type="button" class="btn btn-success" id="btn-save" data-url="{{ $edit ? route('books.update', $id) : route('books.store') }}">Save</button>
    <a href="#" class="btn btn-light" id="btn-import" data-href="{{ url('/books/import') }}">Import</a>
    <button type="button" class="btn btn-danger" id="btn-delete" data-action="{{ url('/books').'/'.$id }}" data-method="DELETE">Delete</button>
    <button type="button" class="btn btn-danger" id="btn-remove" data-action="{{ url('/books').'/'.$id }}">Remove</button>
    <button type="button" class="btn" id="btn-cover" data-url="/img/cover.png">Cover</button>
    <button type="button" class="btn" id="btn-gone" data-url="{{ route('books.gone') }}">Gone</button>
    <a href="{{ route('books.index') }}" class="btn" id="btn-back" data-url="{{ route('books.store') }}">Back</a>
    <div class="loader" data-url="{{ route('books.index') }}"></div>
</div>
@endsection
