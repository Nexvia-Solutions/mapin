import axios from 'axios';
import { http } from './http/client';
import { offlineHttp } from './http/offline';

const local = axios.create();
const visited = new Map();

export function store(book) {
    return http.post('/books', book);
}

export function cached(id) {
    return offlineHttp.get(`/books/${id}`);
}

export function drop(id) {
    return local.delete(`/books/${id}`);
}

export function seen() {
    // A Map keyed by path is not an HTTP client.
    return visited.get('/books');
}

export function reload(target) {
    return fetch(target);
}

export function other() {
    const target = '/books';

    return target;
}
