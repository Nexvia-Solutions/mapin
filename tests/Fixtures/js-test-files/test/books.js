import axios from 'axios';

export function removeTheBook() {
    return axios.delete('/books/7');
}
