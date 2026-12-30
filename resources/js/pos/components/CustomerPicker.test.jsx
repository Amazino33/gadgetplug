import 'fake-indexeddb/auto';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import api from '../lib/api';
import { db } from '../lib/db';
import { useKeyboard } from '../hooks/useKeyboard';
import CustomerPicker from './CustomerPicker';

vi.mock('../lib/api', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }));

const person = (id, name, phone, extra = {}) => ({ key: `s:${id}`, id, vendor_id: 2, client_ref: null, name, phone, email: null, visits: 0, total_spent: 0, amount_owed: 0, credit_limit: null, created_at: '2026-01-05T09:00:00Z', last_visit_at: null, pending: 0, ...extra });
const setOnline = (value) => Object.defineProperty(navigator, 'onLine', { configurable: true, value });

beforeEach(async () => {
    localStorage.clear();
    localStorage.setItem('pos_token', 't');
    localStorage.setItem('pos_vendor_id', '2');
    localStorage.setItem('pos_customers_sync:2', JSON.stringify({ cursor: 1767085200 }));
    localStorage.setItem('pos_recent_customers:2', JSON.stringify(['s:3']));
    vi.clearAllMocks();
    api.get.mockRejectedValue(new Error('Network Error'));
    setOnline(false);
    await db.tillCustomers.clear();
    await db.tillCustomers.bulkPut([
        person(1, 'Ada Obi', '08031234567', { amount_owed: 5000, total_spent: 20000, visits: 4, credit_limit: 50000 }),
        person(2, 'Bola Ade', '08050000001', { total_spent: 90000 }),
        person(3, 'Chidi Eze', '08070000001'),
        person(9, 'Rival Person', '08031230000', { vendor_id: 7 }),
    ]);
});
afterEach(() => { cleanup(); setOnline(true); });

const open = async (props = {}) => {
    const onSelect = vi.fn();
    const onClose = vi.fn();
    render(<CustomerPicker vendorId={2} current={null} onSelect={onSelect} onClose={onClose} {...props} />);
    await screen.findByText('Bola Ade');
    return { onSelect, onClose };
};
const names = () => screen.getAllByRole('option').map((o) => o.querySelector('span span').textContent);
const ok = () => screen.getByRole('button', { name: 'OK' });

describe('the picker, with no signal', () => {
    it('opens on Walk-in, then recent, then top spenders, and never another shop\'s', async () => {
        await open();

        expect(names()).toEqual(['Walk-in customer', 'Chidi Eze', 'Bola Ade', 'Ada Obi']);
        expect(screen.getByText('Offline — showing saved customers')).toBeTruthy();
        expect(screen.getByText('Customer not selected')).toBeTruthy();
        expect(screen.getByText('Owes ₦5,000.00')).toBeTruthy();
        expect(ok().disabled).toBe(true);
        expect(document.activeElement).toBe(screen.getByLabelText('Name'));
        expect(screen.queryByText('Rival Person')).toBeNull();
    });

    it('finds by part of a name and part of a phone, then attaches only on OK', async () => {
        const { onSelect } = await open();

        await userEvent.type(screen.getByLabelText('Name'), 'ob');
        await userEvent.type(screen.getByLabelText('Phone number'), '+234803');
        expect(names()).toEqual(['Walk-in customer', 'Ada Obi']);

        await userEvent.click(screen.getByRole('option', { name: /Ada Obi/ }));
        const side = within(screen.getByLabelText('Selected customer'));
        expect(await side.findByText('₦5,000.00')).toBeTruthy();
        expect(side.getByText(/^as of /)).toBeTruthy();
        expect(side.getByText('₦50,000.00')).toBeTruthy();
        expect(onSelect).not.toHaveBeenCalled();

        await userEvent.click(ok());
        expect(onSelect).toHaveBeenCalledWith({ id: 1, client_ref: null, vendor_id: 2, name: 'Ada Obi', phone: '08031234567', email: null });
        expect(api.get).not.toHaveBeenCalled();
    });

    it('never shows another shop\'s customer, even for their exact number', async () => {
        await open();
        await userEvent.type(screen.getByLabelText('Phone number'), '08031230000');
        expect(names()).toEqual(['Walk-in customer']);
    });

    it('works from the keyboard alone', async () => {
        const { onSelect, onClose } = await open();

        await userEvent.keyboard('ade{Enter}');
        expect(onSelect).not.toHaveBeenCalled();
        await userEvent.keyboard('{Enter}');
        expect(onSelect.mock.calls[0][0].name).toBe('Bola Ade');

        await userEvent.clear(screen.getByLabelText('Name'));
        await userEvent.keyboard('{ArrowDown}{ArrowDown}{ArrowDown}{ArrowUp}{Enter}{Enter}');
        expect(onSelect.mock.calls[1][0].name).toBe('Chidi Eze');

        await userEvent.tab();
        expect(document.activeElement).toBe(screen.getByLabelText('Phone number'));
        await userEvent.keyboard('{Escape}');
        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('Enter after typing someone unknown does not confirm the customer already there', async () => {
        const { onSelect } = await open({ current: { id: 1, name: 'Ada Obi' } });
        await userEvent.keyboard('zzz{Enter}');
        expect(onSelect).not.toHaveBeenCalled();
    });

    it('Walk-in takes the customer off; Cancel changes nothing', async () => {
        const { onSelect, onClose } = await open({ current: { id: 1, name: 'Ada Obi', phone: '08031234567' } });

        await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        expect(onClose).toHaveBeenCalled();
        expect(onSelect).not.toHaveBeenCalled();

        await userEvent.click(screen.getByRole('option', { name: /Walk-in/ }));
        await userEvent.click(ok());
        expect(onSelect).toHaveBeenLastCalledWith(null);

        await userEvent.click(screen.getByRole('option', { name: /Ada Obi/ }));
        await userEvent.click(screen.getByRole('button', { name: 'Remove from sale' }));
        expect(onSelect).toHaveBeenLastCalledWith(null);
        expect(onSelect).toHaveBeenCalledTimes(2);
    });

    it('adds someone new in the right side, filled in from what was typed', async () => {
        const { onSelect } = await open();

        await userEvent.type(screen.getByLabelText('Name'), 'Dayo');
        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        const form = within(screen.getByLabelText('Selected customer'));
        expect(form.getByLabelText('Name').value).toBe('Dayo');
        expect(document.activeElement).toBe(form.getByLabelText('Phone number'));

        await userEvent.keyboard('0809{Enter}');
        expect((await form.findByRole('alert')).textContent).toContain('11-digit');

        await userEvent.clear(form.getByLabelText('Phone number'));
        await userEvent.type(form.getByLabelText('Phone number'), '+234 809 000 0001{Enter}');
        await waitFor(() => expect(document.activeElement).toBe(ok()));
        expect(form.getByText('Dayo')).toBeTruthy();

        await userEvent.keyboard('{Enter}');
        expect(onSelect.mock.calls[0][0]).toMatchObject({ id: null, name: 'Dayo', phone: '08090000001' });
        expect(onSelect.mock.calls[0][0].client_ref).toMatch(/^[A-Za-z0-9]{16}$/);
        expect(await db.tillCustomers.where('vendor_id').equals(2).count()).toBe(4);
    });

    it('takes a number typed in the Name box as a phone, and adds it as one', async () => {
        await open();
        await userEvent.keyboard('+234803');
        expect(names()).toEqual(['Walk-in customer', 'Ada Obi']);

        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        const form = within(screen.getByLabelText('Selected customer'));
        expect(form.getByLabelText('Name').value).toBe('');
        expect(form.getByLabelText('Phone number').value).toBe('+234803');
    });

    it('a number that exists in another format selects its owner instead', async () => {
        const { onSelect } = await open();

        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        const form = within(screen.getByLabelText('Selected customer'));
        await userEvent.type(form.getByLabelText('Name'), 'Someone');
        await userEvent.type(form.getByLabelText('Phone number'), '2348031234567{Enter}');

        expect(await screen.findByText('This number is already saved as Ada Obi.')).toBeTruthy();
        await userEvent.click(ok());
        expect(onSelect.mock.calls[0][0].id).toBe(1);
        expect(await db.tillCustomers.count()).toBe(4);
    });

    it('keeps every key from the till behind it: F12 takes the money there', async () => {
        const behind = vi.fn();
        const Till = () => { useKeyboard({ F12: behind, F8: behind, Enter: behind, Escape: behind }, [], { allowInInput: true }); return null; };
        render(<Till />);
        const { onClose } = await open();

        for (const key of ['F12', 'F8', 'Enter', 'Escape']) fireEvent.keyDown(document.activeElement, { key });

        expect(behind).not.toHaveBeenCalled();
        expect(onClose).toHaveBeenCalledTimes(1);
    });
});

it('with a connection, shows what the server says they owe', async () => {
    setOnline(true);
    api.get.mockImplementation(async (url) => {
        if (url === '/customers/1/outstanding') return { data: { outstanding: 7500 } };
        throw new Error('Network Error');
    });
    await open();
    await userEvent.click(screen.getByRole('option', { name: /Ada Obi/ }));

    expect(await screen.findByText('₦7,500.00')).toBeTruthy();
    expect(screen.queryByText(/^as of /)).toBeNull();
    expect(screen.queryByText('Offline — showing saved customers')).toBeNull();
});
