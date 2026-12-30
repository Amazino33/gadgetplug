import 'fake-indexeddb/auto';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import api from '../lib/api';
import { db } from '../lib/db';
import ActionGrid from './ActionGrid';
import RecordDebtModal from './RecordDebtModal';
import SplitPaymentModal from './SplitPaymentModal';

vi.mock('../lib/api', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }));

const person = (id, name, phone, extra = {}) => ({ key: `s:${id}`, id, vendor_id: 2, client_ref: null, name, phone, email: null, visits: 0, total_spent: 0, amount_owed: 0, credit_limit: null, pending: 0, ...extra });
const setOnline = (value) => Object.defineProperty(navigator, 'onLine', { configurable: true, value });
const NEEDS = "Add the customer's name and phone to record a debt.";

beforeEach(async () => {
    localStorage.clear();
    localStorage.setItem('pos_token', 't');
    localStorage.setItem('pos_vendor_id', '2');
    localStorage.setItem('pos_customers_sync:2', JSON.stringify({ cursor: 1767085200 }));
    vi.clearAllMocks();
    api.get.mockRejectedValue(new Error('Network Error'));
    setOnline(false);
    await db.tillCustomers.clear();
    await db.tillCustomers.bulkPut([
        person(1, 'Ada Obi', '08031234567', { amount_owed: 5000 }),
        person(5, 'Halima', null),
        person(9, 'Rival Person', '08031230000', { vendor_id: 7 }),
    ]);
});
afterEach(() => { cleanup(); setOnline(true); });

const open = (Window, props = {}) => {
    const onComplete = vi.fn();
    const onClose = vi.fn();
    render(<Window total={1000} cart={[]} vendorId={2} customer={null} allowDebt onComplete={onComplete} onClose={onClose} {...props} />);
    return { onComplete, onClose };
};
const button = (name) => screen.getByRole('button', { name });
const box = (name) => screen.getByLabelText(`${name} amount`);

describe('Split payment', () => {
    it('cash over the total is change, recorded as the cash given', async () => {
        const { onComplete } = open(SplitPaymentModal);
        await userEvent.click(screen.getByText('Cash'));
        await userEvent.keyboard('800{Enter}');
        expect(screen.getByText('Remaining').nextSibling.textContent).toBe('₦200.00');
        expect(onComplete).not.toHaveBeenCalled();

        await userEvent.clear(box('Cash'));
        await userEvent.type(box('Cash'), '1500');
        expect(screen.getByText('Change to give').nextSibling.textContent).toBe('₦500.00');
        await userEvent.keyboard('{Enter}');
        expect(onComplete).toHaveBeenCalledWith({ paymentMethod: 'cash', amountTendered: 1500, payments: null, buyer: null });
    });

    it('gives change from the cash part when the rest was paid another way', async () => {
        const { onComplete } = open(SplitPaymentModal);
        await userEvent.type(box('POS'), '600');
        await userEvent.type(box('Cash'), '500');
        expect(screen.getByText('Change to give').nextSibling.textContent).toBe('₦100.00');
        await userEvent.click(button('Complete sale'));
        expect(onComplete).toHaveBeenCalledWith({
            paymentMethod: 'split', amountTendered: 1100, buyer: null,
            payments: [{ method: 'cash', amount: 500 }, { method: 'card', amount: 600 }],
        });
    });

    it.each([
        ['more change than the cash given', { POS: '1200', Cash: '100' }],
        ['a barcode scanned into the cash box', { Cash: '6151100030012' }],
        ['change to somebody leaving a debt', { Debt: '600', Cash: '500' }],
    ])('is too much, not change: %s', async (_, amounts) => {
        const { onComplete } = open(SplitPaymentModal, { customer: person(1, 'Ada Obi', '08031234567') });
        for (const [name, value] of Object.entries(amounts)) fireEvent.change(box(name), { target: { value } });
        expect(screen.getByText('Too much by')).toBeTruthy();
        fireEvent.keyDown(window, { key: 'Enter' });
        expect(onComplete).not.toHaveBeenCalled();
    });

    it('Enter on Cancel cancels, and a held Enter does nothing', async () => {
        const { onComplete, onClose } = open(SplitPaymentModal);
        await userEvent.click(screen.getByText('POS'));
        fireEvent.keyDown(window, { key: 'Enter', repeat: true });
        button('Cancel').focus();
        fireEvent.keyDown(document.activeElement, { key: 'Enter' });
        expect(onClose).toHaveBeenCalledTimes(1);
        expect(onComplete).not.toHaveBeenCalled();
    });

    it('cash and POS, with no customer', async () => {
        const { onComplete } = open(SplitPaymentModal);
        const remaining = () => screen.getByText('Remaining').nextSibling.textContent;
        expect(remaining()).toBe('₦1,000.00');
        expect(button('Complete sale').disabled).toBe(true);

        await userEvent.click(box('Cash'));
        await userEvent.keyboard('400');
        expect(remaining()).toBe('₦600.00');
        expect(button('Complete sale').disabled).toBe(true);

        // Tapping an empty method puts what is left on it.
        await userEvent.click(screen.getByText('POS'));
        expect(box('POS').value).toBe('600');
        expect(remaining()).toBe('₦0.00');

        await userEvent.click(button('Complete sale'));
        expect(onComplete).toHaveBeenCalledWith({
            paymentMethod: 'split', amountTendered: 1000, buyer: null,
            payments: [{ method: 'cash', amount: 400 }, { method: 'card', amount: 600 }],
        });
    });

    it('will not complete over the total, and a filled amount can be changed', async () => {
        const { onComplete } = open(SplitPaymentModal);
        await userEvent.click(screen.getByText('Transfer'));
        // At once: a fast cashier is already typing.
        expect([box('Transfer').selectionStart, box('Transfer').selectionEnd]).toEqual([0, 4]);
        await userEvent.keyboard('1200{Enter}');
        expect(box('Transfer').value).toBe('1200');
        expect(screen.getByText('Too much by').nextSibling.textContent).toBe('₦200.00');
        expect(onComplete).not.toHaveBeenCalled();
    });

    it('adds up in kobo', async () => {
        const { onComplete } = open(SplitPaymentModal, { total: 0.3 });
        fireEvent.change(box('Cash'), { target: { value: '0.1' } });
        await userEvent.click(screen.getByText('POS'));
        expect(box('POS').value).toBe('0.20');
        await userEvent.keyboard('{Enter}');
        expect(onComplete).toHaveBeenCalled();
    });

    it('one method for everything is an ordinary sale', async () => {
        const { onComplete } = open(SplitPaymentModal);
        await userEvent.click(screen.getByText('POS'));
        await userEvent.keyboard('{Enter}');
        expect(onComplete).toHaveBeenCalledWith({ paymentMethod: 'card', amountTendered: 1000, payments: null, buyer: null });
    });

    it('asks for a customer once some of it is a debt, then takes it', async () => {
        const { onComplete, onClose } = open(SplitPaymentModal);
        fireEvent.change(box('Cash'), { target: { value: '400' } });
        expect(screen.queryByText(NEEDS)).toBeNull();
        await userEvent.click(screen.getByText('Debt'));

        expect(screen.getByText(NEEDS)).toBeTruthy();
        expect(button('Complete sale').disabled).toBe(true);
        await userEvent.keyboard('{Enter}');
        expect(onComplete).not.toHaveBeenCalled();

        await userEvent.click(button('Add customer'));
        await userEvent.click(await screen.findByRole('option', { name: /Ada Obi/ }));
        await userEvent.click(button('OK'));
        expect((await screen.findByText(/Already owing ₦5,000.00/)).textContent).toContain('₦5,600.00');
        expect(onClose).not.toHaveBeenCalled();

        await userEvent.click(button('Complete sale'));
        expect(onComplete).toHaveBeenCalledWith(expect.objectContaining({
            paymentMethod: 'split', buyer: expect.objectContaining({ id: 1, name: 'Ada Obi' }),
            payments: [{ method: 'cash', amount: 400 }, { method: 'debt', amount: 600 }],
        }));
    });

    it('has no Debt line in a shop that does not give credit', () => {
        open(SplitPaymentModal, { allowDebt: false });
        expect(screen.queryByLabelText('Debt amount')).toBeNull();
        expect(box('Transfer')).toBeTruthy();
    });

    it('Escape in the customer picker leaves the payment open', async () => {
        const { onClose } = open(SplitPaymentModal);
        await userEvent.keyboard('{F6}');
        await screen.findByRole('dialog');
        await userEvent.keyboard('{Escape}');
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(onClose).not.toHaveBeenCalled();
    });
});

describe('Record debt', () => {
    const save = () => button('Save as debt · ₦1,000.00');

    it('finds a customer by phone and saves the whole sale to them', async () => {
        const { onComplete } = open(RecordDebtModal);
        expect(save().disabled).toBe(true);

        await userEvent.type(screen.getByLabelText('Search customer'), '0803');
        await screen.findByRole('option', { name: /Ada Obi/ });
        expect(screen.queryByText('Rival Person')).toBeNull();
        await userEvent.keyboard('{Enter}');
        expect(onComplete).not.toHaveBeenCalled();
        expect(await screen.findByText(/Already owing/)).toBeTruthy();

        await waitFor(() => expect(document.activeElement).toBe(save()));
        await userEvent.keyboard('{Enter}');
        expect(onComplete).toHaveBeenCalledTimes(1);
        expect(onComplete).toHaveBeenCalledWith({ paymentMethod: 'debt', amountTendered: 0, payments: null, buyer: expect.objectContaining({ id: 1 }) });
    });

    it('adds someone new in the same box, with no signal', async () => {
        const { onComplete } = open(RecordDebtModal);
        await userEvent.type(screen.getByLabelText('Search customer'), 'Dayo');
        await userEvent.click(button('+ Add new customer'));
        expect(screen.getByLabelText('Name').value).toBe('Dayo');
        expect(screen.queryByLabelText(/Email/)).toBeNull();
        await userEvent.type(screen.getByLabelText('Phone number'), '08090000001{Enter}');

        await waitFor(() => expect(save().disabled).toBe(false));
        await userEvent.click(save());
        const { buyer } = onComplete.mock.calls[0][0];
        expect(buyer).toMatchObject({ id: null, name: 'Dayo', phone: '08090000001' });
        expect(buyer.client_ref).toMatch(/^[A-Za-z0-9]{16}$/);
        expect(api.post).not.toHaveBeenCalled();
    });

    it('lists every customer of this shop, with no signal, a page at a time', async () => {
        await db.tillCustomers.bulkPut(Array.from({ length: 120 }, (_, i) => person(100 + i, `Person ${String(i).padStart(3, '0')}`, '08070000000')));
        open(RecordDebtModal);
        expect(screen.queryByRole('option')).toBeNull();

        await userEvent.click(button('View all customers'));
        await screen.findByText('All customers · 122');
        expect(screen.getAllByRole('option')).toHaveLength(100);
        expect(screen.getAllByRole('option')[0].textContent).toContain('Ada Obi');
        expect(screen.queryByText('Rival Person')).toBeNull();

        await userEvent.click(button('Show more (22 left)'));
        await userEvent.click(screen.getByRole('option', { name: /Person 119/ }));
        await waitFor(() => expect(save().disabled).toBe(false));
    });

    it('uses the customer who already has the number', async () => {
        open(RecordDebtModal);
        await userEvent.click(button('+ Add new customer'));
        await userEvent.type(screen.getByLabelText('Name'), 'Someone');
        await userEvent.type(screen.getByLabelText('Phone number'), '2348031234567{Enter}');
        expect(await screen.findByText('This number is already saved as Ada Obi.')).toBeTruthy();
    });

    it.each([
        ['no phone', { id: 5, vendor_id: 2, name: 'Halima', phone: null }],
        ['a phone that is no number', { id: 5, vendor_id: 2, name: 'Halima', phone: 'n/a' }],
    ])('will not save to a customer with %s until it is filled in', async (_, customer) => {
        api.patch.mockRejectedValue(new Error('Network Error'));
        const { onComplete } = open(RecordDebtModal, { customer });
        expect(screen.getByText(NEEDS)).toBeTruthy();
        expect(save().disabled).toBe(true);

        const phone = screen.getByLabelText('Phone number');
        await userEvent.clear(phone);
        await userEvent.type(phone, '08060000005{Enter}');
        await waitFor(() => expect(save().disabled).toBe(false));
        await userEvent.click(save());
        expect(onComplete.mock.calls[0][0].buyer).toMatchObject({ id: 5, phone: '08060000005' });
    });

    it('starts with whoever is already on the sale', () => {
        open(RecordDebtModal, { customer: { id: 1, vendor_id: 2, name: 'Ada Obi', phone: '08031234567' } });
        expect(save().disabled).toBe(false);
    });

    it('cancelling completes nothing', async () => {
        const { onComplete, onClose } = open(RecordDebtModal);
        await userEvent.click(button('Cancel'));
        expect(onClose).toHaveBeenCalled();
        expect(onComplete).not.toHaveBeenCalled();
    });
});

describe('the buttons', () => {
    const grid = (props) => render(<ActionGrid cartEmpty={false} {...props} />);
    const area = () => within(screen.getByText('Tender').parentElement);

    it('are both off with an empty cart', () => {
        grid({ cartEmpty: true });
        expect(area().getAllByRole('button').map((b) => b.disabled)).toEqual([true, true, true, true, true]);
    });

    it('Split payment stands alone where credit is off', () => {
        grid({ allowDebt: false });
        expect(area().queryByRole('button', { name: /Record debt/ })).toBeNull();
        expect(area().getByRole('button', { name: /Split payment/ })).toBeTruthy();
    });
});
