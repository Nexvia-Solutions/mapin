import axios from 'axios';

const BOOKS = '/books';
const LIST_URL = BOOKS;
const SAVE_OPTIONS = { method: 'POST' };

export function show(id) {
    return axios.get(`/books/${id}`);
}

export function rename(id, title) {
    return axios.put(`/books/${id}`, { title });
}

export function remove(id) {
    return fetch(`/books/${id}`, { method: 'DELETE' });
}

export function page(book, number) {
    return fetch(`/books/${book.id}/pages/${encodeURIComponent(number)}`);
}

export function list(page) {
    return fetch(`/books?page=${page}`, { headers: { Accept: 'application/json' } });
}

export function sorted() {
    return fetch('/books?sort=title');
}

export function listFromConstant() {
    return fetch(LIST_URL);
}

export function uploadCover(id, file) {
    return axios.post(`${BOOKS}/${id}/cover`, file);
}

export function fromElsewhere(base) {
    return fetch(`${base}/books`);
}

export function settingsTab(tab) {
    return fetch(`/settings/${tab}`);
}

export async function save(form, editingId) {
    const target = editingId
        ? `/books/${editingId}`
        : '/books';
    const method = editingId ? 'PUT' : 'POST';

    return fetch(target, {
        method,
        body: JSON.stringify(form),
    });
}

export function create(form) {
    return fetch('/books', {
        method: 'POST',
        body: JSON.stringify(normalize(trim(form))),
    });
}

export function createWithSharedOptions() {
    return fetch('/books', SAVE_OPTIONS);
}

export function featured(options) {
    return fetch('/books/featured', options);
}

export function unknownVerb(id, options) {
    return fetch(`/books/${id}`, options);
}

function normalize(form) {
    return form;
}

function trim(form) {
    return form;
}

export function saveWithMethodField(form, current) {
    const address = current ? `/books/${current.id}` : '/books';
    const isUpdate = !!current;
    const payload = isUpdate
        ? JSON.stringify({ ...form, _method: 'PUT' })
        : JSON.stringify(form);

    return fetch(address, { method: 'POST', body: payload });
}

export function removeWithMethodField(id) {
    return axios.post(`/books/${id}`, { _method: 'DELETE' });
}

export function storeWithPaymentMethod(id) {
    return axios.post('/books', { payment_method_id: id });
}
