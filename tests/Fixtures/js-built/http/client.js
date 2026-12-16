import axios from 'axios';

export const http = axios.create({ timeout: 10000 });

http.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
