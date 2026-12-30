import 'fake-indexeddb/auto';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import api from '../lib/api';
import { db } from '../lib/db';
import { useKeyboard } from '../hooks/useKeyboard';
import CustomerPicker from './CustomerPicker';

vi.mock('../lib/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));

const person = (id, name, phone, extra = {}) => ({ id, vendor_id: 2, name, phone, email: null, total_spent: 0, total_transactions: 0, ...extra });
const ada = person(1, 'Ada Obi', '08031234567', { total_spent: 20000, total_transactions: 4 });
const bola = person(2, 'Bola Ade', '0805 000 0001', { total_spent: 90000, email: 'bola@example.test' });
const zed = person(40, 'Zed Late', '+2348099999999');
const lost = Object.assign(new Error('Network Error'), { isAxiosError: true });

/** A server holding these people, or no connection at all. */
const server = (people) => api.get.mockImplementation(async (url, { params } = {}) => {
    if (!people) throw lost;
    if (url.includes('/outstanding')) return { data: { outstanding: 2500 } };
    const q = (params.q ?? '').toLowerCase();

    return { data: people.filter((p) => !q ? p.id < 40 : [p.name, p.phone, p.email].some((v) => String(v ?? '').toLowerCase().includes(q))) };
});

beforeEach(async () => {
    vi.clearAllMocks();
    await db.customers.clear();
    await db.customers.bulkPut([ada, bola, person(9, 'Rival Person', '08031230000', { vendor_id: 7 })]);
    server([ada, bola, zed]);
});
afterEach(cleanup);

const open = async (props = {}) => {
    const onSelect = vi.fn();
    const onClose = vi.fn();
    render(<CustomerPicker vendorId={2} current={null} onSelect={onSelect} onClose={onClose} {...props} />);
    await screen.findByText('Bola Ade');

    return { onSelect, onClose };
};
const names = () => screen.getAllByRole('option').map((o) => o.querySelector('span span').textContent);
const ok = () => screen.getByRole('button', { name: 'OK' });
const side = () => within(screen.getByLabelText('Selected customer'));

describe('the customer picker', () => {
    it('opens on Walk-in and this shop\'s customers, with nobody chosen', async () => {
        await open();

        expect(names()).toEqual(['Walk-in customer', 'Bola Ade', 'Ada Obi']);
        expect(screen.getByText('Customer not selected')).toBeTruthy();
        expect(ok().disabled).toBe(true);
        expect(document.activeElement).toBe(screen.getByLabelText('Name'));
    });

    it('finds and attaches from the keyboard, only on the second Enter', async () => {
        const { onSelect } = await open();
        await userEvent.keyboard('ada{Enter}');

        expect(onSelect).not.toHaveBeenCalled();
        await waitFor(() => expect(side().getByText('₦2,500.00')).toBeTruthy());
        await userEvent.keyboard('{Enter}');
        expect(onSelect.mock.calls[0][0]).toMatchObject({ id: 1, name: 'Ada Obi' });
    });

    it.each([['0805000'], ['+234805'], ['2348050']])('finds a phone typed as %s', async (typed) => {
        await open();
        await userEvent.type(screen.getByLabelText('Phone number'), typed);
        expect(names()).toEqual(['Walk-in customer', 'Bola Ade']);
    });

    it('takes a number typed in the Name box as a phone, and adds it as one', async () => {
        await open();
        await userEvent.keyboard('0805000');
        expect(names()).toEqual(['Walk-in customer', 'Bola Ade']);

        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        expect(side().getByLabelText('Name').value).toBe('');
        expect(side().getByLabelText('Phone number').value).toBe('0805000');
    });

    it('finds somebody the till does not hold by asking the server', async () => {
        await open();
        await userEvent.type(screen.getByLabelText('Name'), 'zed');
        await waitFor(() => expect(names()).toEqual(['Walk-in customer', 'Zed Late']));
    });

    it('says it is searching until the server has answered, then that nobody matches', async () => {
        await open();
        await userEvent.type(screen.getByLabelText('Name'), 'nobody');
        expect(screen.getByText('Searching…')).toBeTruthy();
        await screen.findByText('No customer matches. You can add them as new.');
        expect(screen.queryByText('Searching…')).toBeNull();
    });

    it('works from the saved customers with no signal, and says so', async () => {
        server(null);
        const { onSelect } = await open();
        await screen.findByText('Offline — showing saved customers');
        expect(screen.queryByText('Rival Person')).toBeNull();

        await userEvent.keyboard('ada{Enter}{Enter}');
        expect(onSelect.mock.calls[0][0]).toMatchObject({ id: 1 });
    });

    it('Walk-in clears the customer; Cancel and Esc change nothing', async () => {
        const { onSelect, onClose } = await open({ current: ada });
        await userEvent.keyboard('{Escape}');
        await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        expect(onClose).toHaveBeenCalledTimes(2);
        expect(onSelect).not.toHaveBeenCalled();

        await userEvent.click(screen.getByText('Walk-in customer'));
        await userEvent.click(ok());
        expect(onSelect).toHaveBeenCalledWith(null);
    });

    it('adds someone new on the right, filled in from the search', async () => {
        api.post.mockResolvedValue({ data: { id: 50, name: 'Dayo', phone: '08090000001', email: null } });
        const { onSelect } = await open();
        await userEvent.keyboard('Dayo');
        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        expect(side().getByLabelText('Name').value).toBe('Dayo');
        await userEvent.type(side().getByLabelText('Phone number'), '08090000001{Enter}');
        await waitFor(() => expect(document.activeElement).toBe(ok()));
        await userEvent.keyboard('{Enter}');

        expect(onSelect.mock.calls[0][0]).toMatchObject({ id: 50, name: 'Dayo' });
        expect(await db.customers.get(50)).toBeTruthy();
    });

    it('a number already saved another way picks its owner', async () => {
        await open();
        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        await userEvent.type(side().getByLabelText('Name'), 'Someone');
        await userEvent.type(side().getByLabelText('Phone number'), '08099999999{Enter}');

        await side().findByText('This number is already saved as Zed Late.');
        expect(api.post).not.toHaveBeenCalled();
    });

    it('says a new customer needs a connection', async () => {
        server(null);
        await open();
        await userEvent.click(screen.getByRole('button', { name: /Add new customer/ }));
        api.post.mockRejectedValue(lost);
        await userEvent.type(side().getByLabelText('Name'), 'Dayo{Enter}');
        expect((await side().findByRole('alert')).textContent).toMatch(/No connection/);
    });

    it('keeps the till\'s own shortcuts from firing behind it', async () => {
        const takeMoney = vi.fn();
        const Till = () => { useKeyboard({ F12: takeMoney }); return null; };
        render(<Till />);
        await open();
        await userEvent.keyboard('{F12}');
        expect(takeMoney).not.toHaveBeenCalled();
    });
});
