@extends('fld.layouts.main')
@section('title', 'Edit book')
@section('content')
<form method="POST" action="{{ route('books.update', $id) }}">
    @csrf
    @method('PUT')
    <div class="form-group">
        <label>Title</label>
        <input type="text" name="title">
    </div>
    <input type="text" name="subtitle" id="subtitle">
</form>
@endsection
