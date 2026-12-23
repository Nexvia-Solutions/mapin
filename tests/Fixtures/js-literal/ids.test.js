import axios from 'axios';

export function testShowsTheBook() {
    return axios.get('/books/7');
}
