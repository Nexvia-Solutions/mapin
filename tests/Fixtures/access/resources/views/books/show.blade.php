<h1>Book</h1>
@can('books.edit')
    <a href="#">Edit</a>
@endcan
<p>{{ auth()->user()->hasRole('librarian') ? 'Lend' : '' }}</p>
