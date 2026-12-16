@extends('fld.layouts.main')
@section('title', 'New book')
@section('content')
{{-- a comment with <input name="in_comment"> inside --}}
<form method="POST" action="{{ route('books.store') }}" id="bookForm">
    @csrf
    <ul class="nav nav-tabs">
        <li><a class="nav-link active" data-toggle="tab" href="#tab-main">{{ __('books.tabs.main') }}</a></li>
        <li><a class="nav-link" data-toggle="tab" href="#tab-price">Pricing</a></li>
    </ul>
    <div class="tab-content">
        <div class="tab-pane active" id="tab-main">
            <div class="form-group">
                <label for="title">{{ __('books.fields.title') }} <span class="text-danger">*</span></label>
                <input type="text" id="title" name="title" class="form-control" required placeholder="{{ __('books.placeholders.title') }}">
                <small class="form-text">{{ __('books.help.title') }}</small>
            </div>
            <label>Author <input name="author" type="text" data-help="Full name, as printed"></label>
            <select name="genre_id" id="genre_id" aria-label="Genre">
                <option value="">Choose one</option>
                <option value="1">Novel</option>
                <option value="2">Poetry</option>
                @foreach ($genres as $g)
                    <option value="{{ $g->id }}">{{ $g->name }}</option>
                @endforeach
            </select>
            <fieldset>
                <legend>Format</legend>
                <label><input type="radio" name="format" value="paper"> Paper</label>
                <label><input type="radio" name="format" value="ebook"> E-book</label>
            </fieldset>
            <div class="form-group">
                <label>Loose label</label>
                <input type="text" name="loose">
            </div>
        </div>
        <div class="tab-pane" id="tab-price">
            @include('fld.partials.money', ['name' => 'price', 'label' => 'Price'])
            <x-form.control-group>
                <x-form.control-group.label>{{ __('books.fields.stock') }}</x-form.control-group.label>
                <x-form.control-group.control type="number" name="stock" rules="required|min:0" />
            </x-form.control-group>
            <x-input name="isbn" label="ISBN" placeholder="978-..." required />
            <x-form.select name="language" :label="__('books.fields.language')" />
            <x-fancy-widget name="mystery" />
            <input type="checkbox" name="in_stock" id="in_stock"><label for="in_stock">In stock</label>
            <input type="text" name="notes_{{ $i }}" aria-label="Note">
        </div>
    </div>
    <button type="submit" class="btn btn-primary">{{ __('books.actions.save') }}</button>
    <a href="{{ route('books.index') }}" class="btn btn-secondary">Cancel</a>
    <button type="button" class="btn" onclick="preview()">Preview</button>
    <button type="button" class="close" data-dismiss="modal">x</button>
</form>
<form action="{{ url('/books/import') }}" method="POST"><input type="file" name="csv" aria-label="CSV file"></form>
@endsection
@push('script')
<script>document.write('<input name="from_js">')</script>
@endpush
