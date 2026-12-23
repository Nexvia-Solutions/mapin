import axios from 'axios';

export function showBook() {
    return axios.get('/books/7');
}

export function featuredBooks() {
    return axios.get('/books/featured');
}

export function removeBook() {
    return axios.delete('/books/7');
}

export function saveBook() {
    return axios.put('/books/7?silent=1');
}

export function uploadCover() {
    return axios.post('/books/7/cover');
}

export function readPage() {
    return fetch('/books/7/pages/12');
}

export function unknownSetting() {
    return axios.get('/settings/7');
}

export function unknownBookPart() {
    return axios.get('/books/7/nothing');
}

export function anyPage() {
    return axios.get('/garden');
}

export function bookLogo() {
    return axios.get('/books/logo.png');
}

export function exportList() {
    return axios.get('/exports/list.json');
}
