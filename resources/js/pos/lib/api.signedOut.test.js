import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import api from './api';

// A till whose sign-in was ended on the server (password changed, or the owner
// signed the cashier out) must go back to the PIN screen rather than carry on
// ringing sales that can never upload. main.jsx listens for pos:signed-out.

function replyWith(status, data = {}) {
    api.defaults.adapter = (config) => Promise.reject(Object.assign(new Error(`HTTP ${status}`), {
        config,
        response: { status, data, headers: {}, config },
    }));
}

describe('a till signed out on the server', () => {
    let heard;
    const listener = (e) => heard.push(e.detail);

    beforeEach(() => {
        heard = [];
        window.addEventListener('pos:signed-out', listener);
        localStorage.setItem('pos_token', 'old-token');
    });

    afterEach(() => {
        window.removeEventListener('pos:signed-out', listener);
        localStorage.clear();
    });

    it('announces it on a 401 so the till returns to the PIN screen', async () => {
        replyWith(401, { message: 'Unauthenticated.' });

        await expect(api.post('/sync', { sales: [] })).rejects.toThrow();

        expect(heard).toHaveLength(1);
        expect(heard[0]).toMatch(/signed out of this till/);
    });

    it('leaves a wrong PIN at sign-in to the sign-in screen', async () => {
        replyWith(401, { message: 'Invalid PIN.' });

        await expect(api.post('/auth/login', { pin: '0000' })).rejects.toThrow();

        expect(heard).toHaveLength(0);
    });

    it('says nothing when the till was not signed in anyway', async () => {
        localStorage.removeItem('pos_token');
        replyWith(401);

        await expect(api.get('/products')).rejects.toThrow();

        expect(heard).toHaveLength(0);
    });

    it('ignores other refusals', async () => {
        replyWith(422, { message: 'Nope.' });

        await expect(api.post('/sync', { sales: [] })).rejects.toThrow();

        expect(heard).toHaveLength(0);
    });
});
