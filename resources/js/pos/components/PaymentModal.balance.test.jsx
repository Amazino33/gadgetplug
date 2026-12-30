import { beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import PaymentModal from './PaymentModal';
import api from '../lib/api';

const pay = (customer) => (
    <PaymentModal total={1000} cart={[]} customer={customer} subtotal={1000} discountAmount={0} vatAmount={0}
        onComplete={() => {}} onClose={() => {}} />
);

describe('what a customer already owes, on the payment screen', () => {
    beforeEach(() => { cleanup(); localStorage.setItem('pos_token', 'till-token'); });

    it('asks as the signed-in till, and shows the balance', async () => {
        const sent = vi.fn(async (config) => ({ data: { customer_id: 7, outstanding: '2500.00' }, status: 200, statusText: 'OK', headers: {}, config }));
        api.defaults.adapter = sent;
        render(pay({ id: 7, name: 'Ada' }));
        await userEvent.click(screen.getByRole('button', { name: /Debt/ }));

        await waitFor(() => expect(screen.getByText(/Already owing/).textContent).toMatch(/2,500.*3,500/));
        expect(sent.mock.calls[0][0].url).toBe('/customers/7/outstanding');
        expect(sent.mock.calls[0][0].headers.Authorization).toBe('Bearer till-token');
    });

    it('shows nothing, and still sells, when it cannot be reached', async () => {
        api.defaults.adapter = vi.fn(async () => { throw new Error('Network Error'); });
        render(pay({ id: 7, name: 'Ada' }));
        await userEvent.click(screen.getByRole('button', { name: /Debt/ }));

        expect(screen.queryByText(/Already owing/)).toBeNull();
        expect(screen.getByRole('button', { name: /Complete/ }).disabled).toBe(false);
    });

    it("never shows one customer's debt under another's name", async () => {
        api.defaults.adapter = vi.fn(async (config) => (config.url.includes('/7/')
            ? { data: { outstanding: 2500 }, status: 200, statusText: 'OK', headers: {}, config }
            : new Promise(() => {})));
        const { rerender } = render(pay({ id: 7, name: 'Ada' }));
        await userEvent.click(screen.getByRole('button', { name: /Debt/ }));
        await waitFor(() => expect(screen.getByText(/Already owing/)).toBeTruthy());
        rerender(pay({ id: 8, name: 'Bola' }));
        await waitFor(() => expect(screen.queryByText(/Already owing/)).toBeNull());
    });
});
