import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, cleanup } from '@testing-library/react';

const product = { id: 1, name: 'Item 111', barcode: '111', sku: null, base_unit: 'Piece', price: 500, cost_price: 300, track_serial: false, scanned_unit_id: null, units: [{ id: 101, name: 'Piece', factor: 1, is_base: true }] };

vi.mock('../lib/api', () => ({
    default: {
        get: vi.fn(async (url) => {
            if (url === '/suppliers') return { data: { suppliers: [{ id: 9, name: 'Dangote', phone: null, balance: 0 }] } };
            if (url === '/catalogue') return { data: [product] };
            return { data: { products: [] } };
        }),
        post: vi.fn(async (url, body) => ({ data: { purchase: { id: body.id ?? 77, reference: 'PUR-0077' } } })),
        delete: vi.fn(async () => ({ data: { deleted: true } })),
    },
    errorMessage: () => 'error',
    fieldErrors: () => ({}),
}));

import Terminal from './Terminal';
import api from '../lib/api';

const draft = (extra = {}) => ({
    id: 5, reference: 'PUR-0005', awaiting_approval: false, recorded_by: 'Ada', supplier_id: 9,
    invoice_number: null, purchased_on: null, notes: null,
    lines: [{ product, product_unit_id: null, unit_qty: null, quantity: 3, unit_cost: 300, selling_price: 500, unit_prices: null, serials: [] }],
    ...extra,
});

const terminal = (props = {}) => (
    <Terminal active resume={null} onResumed={() => {}} onSaved={() => {}} {...props} />
);

describe('Throwing a purchase away', () => {
    beforeEach(() => { vi.clearAllMocks(); localStorage.clear(); window.confirm = vi.fn(() => true); });
    afterEach(() => { cleanup(); localStorage.clear(); delete window.confirm; });

    it('clearing a saved draft deletes it from Purchase History too', async () => {
        render(terminal({ resume: draft() }));
        await screen.findAllByText(/Continuing draft PUR-0005/);

        screen.getAllByRole('button', { name: 'Clear purchase' })[0].click();

        expect(window.confirm).toHaveBeenCalledWith('Clear this purchase and delete draft PUR-0005?');
        await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/purchases/5'));
        expect(screen.queryByText('Item 111')).toBeNull();
    });

    it('clearing a submission under review only puts it down: it still waits for approval', async () => {
        render(terminal({ resume: draft({ awaiting_approval: true }) }));
        await screen.findAllByText(/Reviewing PUR-0005/);

        screen.getAllByRole('button', { name: 'Clear purchase' })[0].click();

        expect(window.confirm).toHaveBeenCalledWith('Clear every line from this purchase?');
        await waitFor(() => expect(screen.queryByText('Item 111')).toBeNull());
        expect(api.delete).not.toHaveBeenCalled();
    });

    it('lets go of a purchase rejected or deleted in History while it is open here', async () => {
        const { rerender } = render(terminal({ resume: draft({ awaiting_approval: true }) }));
        await screen.findAllByText(/Reviewing PUR-0005/);

        // Another purchase closed: nothing changes.
        rerender(terminal({ gone: { id: 99, at: 1 } }));
        expect(screen.getAllByText('Item 111').length).toBeGreaterThan(0);

        rerender(terminal({ gone: { id: 5, at: 2 } }));
        await waitFor(() => expect(screen.queryByText('Item 111')).toBeNull());
        expect(await screen.findByText(/PUR-0005 was closed in Purchase History/)).toBeTruthy();
    });
});
