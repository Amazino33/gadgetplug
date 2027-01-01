import 'fake-indexeddb/auto';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { db } from '../lib/db';
import StuckSalesModal from './StuckSalesModal';

const sale = (over = {}) => ({
    offline_id: 'a', synced: 0, sync_status: 'error', sync_code: 'insufficient_stock',
    sync_error: 'Insufficient stock for product: Peak Milk', cashier_id: 7, cashier_name: 'Ada', total: 1000,
    completed_at: '2026-12-29T10:00:00Z', items: [{ product_id: 1, product_name: 'Peak Milk', unit_price: 500, quantity: 2 }], ...over,
});

const show = async (rows, props = {}) => {
    await db.offlineSales.bulkAdd(rows);
    render(<StuckSalesModal sales={await db.offlineSales.toArray()} cashierId={7} onClose={() => {}} onRetried={async () => {}} onReturnToCart={() => {}} {...props} />);
};

beforeEach(async () => { await Promise.all([db.offlineSales.clear(), db.sales.clear(), db.products.clear()]); });
afterEach(cleanup);

describe('the stuck sales window', () => {
    it('retries them all at once and says how it went', async () => {
        const onRetried = vi.fn(async () => {
            // The server takes the first and refuses the second again.
            const [first, second] = await db.offlineSales.toArray();
            await db.offlineSales.update(first.id, { synced: 1 });
            await db.offlineSales.update(second.id, { sync_status: 'rejected' });
        });
        await show([sale(), sale({ offline_id: 'b' })], { onRetried });

        fireEvent.click(screen.getByText('Retry all'));

        await waitFor(() => expect(screen.getByRole('status').textContent).toBe('1 sale recorded. 1 sale still needs fixing.'));
        expect(onRetried).toHaveBeenCalledTimes(1);
    });

    it("says whose sale it is, and does not pretend to send another cashier's", async () => {
        await show([sale({ cashier_id: 9, cashier_name: 'Bola' })]);

        expect(screen.getByText(/by Bola/)).toBeTruthy();
        fireEvent.click(screen.getByText('Send when they sign in'));

        await waitFor(async () => expect((await db.offlineSales.toArray())[0]).toMatchObject({ retry_requested: 1, sync_status: 'error' }));
    });

    it('hands a sale back to the cart but keeps it on the till', async () => {
        const onReturnToCart = vi.fn();
        await show([sale()], { onReturnToCart });

        fireEvent.click(screen.getByText('Return to cart'));

        await waitFor(() => expect(onReturnToCart).toHaveBeenCalledWith(expect.objectContaining({ offlineId: 'a' })));
        expect(await db.offlineSales.count()).toBe(1);
    });

    it('will not return one over a sale in progress', async () => {
        await show([sale()], { cartEmpty: false });

        expect(screen.getByText('Return to cart').disabled).toBe(true);
    });
});
