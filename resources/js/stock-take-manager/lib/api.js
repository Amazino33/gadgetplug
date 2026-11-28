import axios from 'axios';

export const CONFIG = window.STOCK_TAKE_MANAGER ?? {};

/** The manager app's endpoints, signed in by the page's session. */
const api = axios.create({
    baseURL: CONFIG.apiBase ?? '',
    headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
    },
    withCredentials: true,
    timeout: 60000,
});

/** The first thing worth telling a person about a failed request. */
export function errorMessage(error, fallback = 'Something went wrong. Try again.') {
    const body = error?.response?.data;

    if (body?.errors) {
        const first = Object.values(body.errors).flat()[0];
        if (first) return first;
    }

    if (error?.response?.status === 419) return 'This page has been open a long time. Reload it and try again.';
    if (error?.response?.status === 401) return 'You have been signed out. Reload the page to sign in again.';
    if (body?.message) return body.message;
    if (error?.code === 'ECONNABORTED' || !error?.response) return 'Could not reach the server. Check the connection.';

    return fallback;
}

export default api;
