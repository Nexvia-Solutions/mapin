import axios from 'axios';

export function testRemovesTheBook() {
    return axios.delete('/books/7');
}
