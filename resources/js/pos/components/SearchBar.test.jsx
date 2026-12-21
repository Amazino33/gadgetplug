import { describe, expect, it, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, cleanup, fireEvent } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import SearchBar from './SearchBar';
import { resetSearchIndex } from '../lib/searchIndex';

// The rules this screen has to obey, written down as tests because reasoning
// about them was not enough — this box has broken three separate ways in
// production (results for the wrong query, products added that nobody chose,
// a list that would not go away), and every one of them lived in the
// interaction rather than in any single function.
//
// The cashier's contract:
//   - start typing, the list drops down
//   - NOTHING is added until they say which one, by tap or by arrow + Enter
//   - it works with no network at all

// The branch's best seller, so it heads a search for "samsung" (search ranks by sales).
const charger = { id: 1, name: 'Samsung 25W Charger', sku: 'SAM-25', barcode: '6001234567890', price: 5300, available_stock: 4, sold_30d: 30 };
const cable   = { id: 2, name: 'Samsung Cable',       sku: 'SAM-CB', barcode: '6009876543210', price: 1500, available_stock: 9 };
// Real shape of this catalogue: imports have left products on single-digit SKUs.
const battery = { id: 3, name: 'BATTERY BL-5C',       sku: '5',      barcode: null,            price: 1695, available_stock: 655 };
// Added in the admin panel after this till logged in, so it exists on the
// server but not in the device's catalogue.
const addedToday = { id: 4, name: 'Samsung A55 (added today)', sku: 'SAM-A55', barcode: '600555', price: 480000, available_stock: 3 };

let localCatalogue = [];

vi.mock('../lib/db', () => ({
    db: {
        products: {
            // What the search index reads: everything once, then results by id.
            toArray: async () => [...localCatalogue],
            bulkGet: async (ids) => ids.map((id) => localCatalogue.find((p) => p.id === id)),
            filter: (predicate) => ({
                limit: () => ({
                    toArray: async () => localCatalogue.filter(predicate),
                }),
            }),
            bulkPut: vi.fn(async () => {}),
            bulkDelete: vi.fn(async () => {}),
        },
    },
}));

vi.mock('../lib/api', () => ({
    default: { get: vi.fn() },
}));
// Each test brings its own catalogue; the index is built from it afresh.
beforeEach(() => resetSearchIndex());


// By default the server agrees with the device — same catalogue, same
// matching. Tests that care about them diverging (a product added since
// login, an unreachable server) say so explicitly.
const serverAgreesWithDevice = async (url, config) => {
    const q = (config?.params?.q ?? '').toLowerCase();

    return {
        data: localCatalogue.filter((p) =>
            String(p.barcode ?? '').toLowerCase() === q ||
            String(p.sku ?? '').toLowerCase() === q ||
            p.name.toLowerCase().includes(q)
        ),
    };
};

const type = (text) => userEvent.type(screen.getByRole('textbox'), text);

beforeEach(async () => {
    localCatalogue = [charger, cable];
    vi.stubGlobal('navigator', { ...window.navigator, onLine: true });

    const api = (await import('../lib/api')).default;
    api.get.mockReset();
    api.get.mockImplementation(serverAgreesWithDevice);
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('the list', () => {
    it('drops down once there is something to search for', async () => {
        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');

        expect(await screen.findByText('Samsung 25W Charger')).toBeDefined();
        expect(screen.getByText('Samsung Cable')).toBeDefined();
    });

    it('says so when nothing matches, instead of showing nothing at all', async () => {
        // The regression that made it "worse": the panel was tied to having
        // results, so a search that found none rendered silence.
        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('nothing like this');

        expect(await screen.findByText(/No product matches/)).toBeDefined();
    });

    it('goes away once a product has been chosen', async () => {
        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');
        await userEvent.click(await screen.findByText('Samsung Cable'));

        await waitFor(() => expect(screen.queryByText('Samsung Cable')).toBeNull());
    });

    it('goes away when the cashier taps somewhere else', async () => {
        render(
            <div>
                <SearchBar vendorId={1} onSelect={vi.fn()} />
                <button type="button">Somewhere else</button>
            </div>
        );

        await type('samsung');
        expect(await screen.findByText('Samsung Cable')).toBeDefined();

        fireEvent.pointerDown(screen.getByText('Somewhere else'));

        await waitFor(() => expect(screen.queryByText('Samsung Cable')).toBeNull());
    });

    it('goes away on Escape', async () => {
        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');
        expect(await screen.findByText('Samsung Cable')).toBeDefined();

        await userEvent.keyboard('{Escape}');

        await waitFor(() => expect(screen.queryByText('Samsung Cable')).toBeNull());
    });
});

describe('nothing is chosen until the cashier says which one', () => {
    it('adds nothing while typing, however specific the text gets', async () => {
        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('Samsung 25W Charger');

        expect(await screen.findByText('Samsung 25W Charger')).toBeDefined();
        expect(onSelect).not.toHaveBeenCalled();
    });

    it('adds nothing on Enter when a single result is showing but nobody pointed at it', async () => {
        // A phone keyboard's Go key sends Enter. This is the exact keypress
        // that used to ring up a product on its own.
        const onSelect = vi.fn();
        localCatalogue = [cable];
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('cable');
        expect(await screen.findByText('Samsung Cable')).toBeDefined();

        await userEvent.keyboard('{Enter}');

        expect(onSelect).not.toHaveBeenCalled();
    });

    it('adds the row the cashier arrowed onto and pressed Enter on', async () => {
        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('samsung');
        expect(await screen.findByText('Samsung Cable')).toBeDefined();

        await userEvent.keyboard('{ArrowDown}{ArrowDown}{Enter}');

        expect(onSelect).toHaveBeenCalledTimes(1);
        expect(onSelect).toHaveBeenCalledWith(cable);
    });

    it('adds the row the cashier clicked', async () => {
        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('samsung');
        await userEvent.click(await screen.findByText('Samsung 25W Charger'));

        expect(onSelect).toHaveBeenCalledTimes(1);
        expect(onSelect).toHaveBeenCalledWith(charger);
    });

    it('adds nothing when a single digit happens to be a real product SKU', async () => {
        // Imports have left real products on SKUs like "5". Pressing 5 used
        // to hand the cashier that product and a quantity prompt.
        const onSelect = vi.fn();
        localCatalogue = [battery];
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('5');
        expect(await screen.findByText('BATTERY BL-5C')).toBeDefined();

        await userEvent.keyboard('{Enter}');

        expect(onSelect).not.toHaveBeenCalled();
    });

    it('adds nothing on Enter for a full barcode either — pointing at it is the only way in', async () => {
        // True of a bar with no onScan, which is what this whole file tests.
        // POS gives both of its bars one, and there a full barcode IS a scan
        // — see SearchBar.fastLoop.test.jsx for why that is narrow enough to
        // be safe when the reverted "barcode or SKU" rule was not.
        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('6009876543210');
        expect(await screen.findByText('Samsung Cable')).toBeDefined();

        await userEvent.keyboard('{Enter}');

        expect(onSelect).not.toHaveBeenCalled();
    });
});

describe('with no network', () => {
    it('still finds and adds a product from the local catalogue', async () => {
        vi.stubGlobal('navigator', { ...window.navigator, onLine: false });

        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('samsung');
        await userEvent.click(await screen.findByText('Samsung Cable'));

        expect(onSelect).toHaveBeenCalledWith(cable);
    });

    it('still asks the server even when the local catalogue answered, so a product added since login shows up', async () => {
        // The device's catalogue is only written at login. Skipping the
        // server whenever the cache had any match meant a product added
        // mid-shift was invisible to whoever had been logged in all day.
        const api = (await import('../lib/api')).default;
        api.get.mockClear();
        api.get.mockResolvedValueOnce({ data: [charger, cable, addedToday] });

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');

        expect(await screen.findByText('Samsung A55 (added today)')).toBeDefined();
        expect(api.get).toHaveBeenCalled();
    });

    it('keeps showing what the device knows when the server cannot be reached', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockClear();
        api.get.mockRejectedValueOnce(new Error('timeout of 5000ms exceeded'));

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');

        expect(await screen.findByText('Samsung Cable')).toBeDefined();
    });

    it('says nothing matched rather than hanging when the network is unreachable', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockRejectedValueOnce(new Error('timeout of 5000ms exceeded'));

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('nothing like this');

        expect(await screen.findByText(/No product matches/)).toBeDefined();
    });
});

describe('the server keeps the figures fresh without slowing anything down', () => {
    it('Enter acts on what is on screen, without waiting for the server', async () => {
        const api = (await import('../lib/api')).default;
        // A server that never answers — the connection a cashier is
        // sometimes standing on.
        api.get.mockImplementation(() => new Promise(() => {}));

        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('samsung cable');
        await screen.findByText('Samsung Cable');
        await userEvent.keyboard('{ArrowDown}{Enter}');

        expect(onSelect).toHaveBeenCalledWith(cable);
    });

    it('replaces a stale stock figure in place, and the highlight stays on the same product', async () => {
        const api = (await import('../lib/api')).default;
        // Restocked since this till last reloaded, and ordered differently.
        const restockedCable = { ...cable, available_stock: 40 };
        api.get.mockResolvedValue({ data: [restockedCable, charger] });

        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('samsung');
        await screen.findByText('Samsung Cable');
        await userEvent.keyboard('{ArrowDown}{ArrowDown}'); // onto the cable, row 2 locally

        expect(await screen.findByText('40 left')).toBeDefined();

        await userEvent.keyboard('{Enter}');

        expect(onSelect).toHaveBeenCalledWith(restockedCable);
    });

    it('writes the fresh figures to the device, and marks what the server no longer sells instead of pulling the row away', async () => {
        const { db } = await import('../lib/db');
        db.products.bulkPut.mockClear();
        db.products.bulkDelete.mockClear();

        const api = (await import('../lib/api')).default;
        // The charger sold out since login; only the cable comes back.
        api.get.mockResolvedValue({ data: [cable] });

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');

        await waitFor(() => expect(db.products.bulkDelete).toHaveBeenCalledWith([charger.id]));
        expect(db.products.bulkPut).toHaveBeenCalledWith([cable]);
        // Still on screen, in the same row, but plainly not for sale.
        expect(await screen.findByText('No longer available')).toBeDefined();
        expect(screen.getAllByRole('button')[0].textContent).toContain('Samsung 25W Charger');
    });

    it('never moves a row: a differently ordered answer keeps the list as the cashier read it', async () => {
        const api = (await import('../lib/api')).default;
        // Same two products, the other way round, the cable restocked.
        api.get.mockResolvedValue({ data: [{ ...cable, available_stock: 40 }, charger] });

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');
        await screen.findByText('Samsung Cable');
        const before = screen.getAllByRole('button').map((b) => b.textContent.split('₦')[0]);

        expect(await screen.findByText('40 left')).toBeDefined();
        const after = screen.getAllByRole('button').map((b) => b.textContent.split('₦')[0]);

        expect(after).toEqual(before);
    });

    it('puts what only the server knew underneath, never above, what is already showing', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockResolvedValue({ data: [addedToday, charger, cable] });

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');
        await screen.findByText('Samsung A55 (added today)');

        const rows = screen.getAllByRole('button').map((b) => b.textContent);
        expect(rows[0]).toContain('Samsung 25W Charger');
        expect(rows[rows.length - 1]).toContain('Samsung A55 (added today)');
    });

    it('a row marked no longer available cannot be added, by tap or by Enter', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockResolvedValue({ data: [cable] }); // the charger sold out

        const onSelect = vi.fn();
        render(<SearchBar vendorId={1} onSelect={onSelect} />);

        await type('samsung');
        await screen.findByText('No longer available');

        await userEvent.click(screen.getByText('Samsung 25W Charger'));
        await userEvent.keyboard('{ArrowDown}{Enter}');

        expect(onSelect).not.toHaveBeenCalled();
    });

    it('a late answer does not reopen the list after a product has been picked', async () => {
        const api = (await import('../lib/api')).default;
        let answer;
        api.get.mockImplementation(() => new Promise((resolve) => { answer = resolve; }));

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');
        await screen.findByText('Samsung Cable');
        // The question is already on its way to the server when the cashier picks.
        await waitFor(() => expect(answer).toBeDefined());
        await userEvent.click(screen.getByText('Samsung Cable'));

        answer({ data: [charger, cable] });
        await new Promise((r) => setTimeout(r, 20));

        expect(screen.queryByText('Samsung 25W Charger')).toBeNull();
    });
});

describe('a scan the device does not know yet', () => {
    // An alternative barcode added in the admin panel after this till last
    // reloaded its catalogue. The server knows it; the device does not.
    const mentos = {
        id: 9, name: 'Mentos 87.5g', sku: '3519', barcode: '8935001726999', price: 600, available_stock: 20,
        barcodes: [{ barcode: '8935001726999', unit_id: null }, { barcode: '8935001726166', unit_id: null }],
    };

    it('asks the server before calling it unknown, and rings it up', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockImplementation(async (url, config) => ({
            data: config?.params?.q === '8935001726166' ? [mentos] : [],
        }));

        const onScan = vi.fn();
        render(<SearchBar vendorId={1} onSelect={vi.fn()} onScan={onScan} />);

        await type('8935001726166{Enter}');

        await waitFor(() => expect(onScan).toHaveBeenCalledWith(expect.objectContaining({ id: 9 })));
        expect(screen.queryByText(/No product for barcode/)).toBeNull();
    });

    it('still says unknown when the server does not know it either', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockResolvedValue({ data: [] });

        const onScan = vi.fn();
        render(<SearchBar vendorId={1} onSelect={vi.fn()} onScan={onScan} />);

        await type('5550001112223{Enter}');

        expect(await screen.findByText(/No product for barcode 5550001112223/)).toBeDefined();
        expect(onScan).not.toHaveBeenCalled();
    });
});

describe('a scan the shop knows but cannot sell here', () => {
    it('names the product and says why instead of "No product"', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockImplementation(async (url) => (url === '/products/why-not-sellable'
            ? { data: { found: true, name: 'Mentos 87.5g', reason: 'it is not published (it is a draft, archived or scheduled). Set its Status to Published.' } }
            : { data: [] }));

        const onScan = vi.fn();
        render(<SearchBar vendorId={1} onSelect={vi.fn()} onScan={onScan} />);

        await type('8935001726999{Enter}');

        expect(await screen.findByText(/can't be sold here: it is not published/)).toBeDefined();
        expect(screen.getByText('Mentos 87.5g')).toBeDefined();
        expect(onScan).not.toHaveBeenCalled();
    });
});

describe('a name search for a product at another branch', () => {
    // Zeelink, 21/12/2026: a cashier signed in to Zeelink Phones searched for
    // earphones homed at Zeelink Accesories, saw "No product matches", and the
    // product was created three times.
    it('says which branch it is at and which one this till is signed in to', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockImplementation(async (url) => (url === '/products/elsewhere'
            ? { data: { here: 'Zeelink Phones', products: [{ id: 9, name: 'B5 frezzil earphone', branch: 'Zeelink Accesories' }] } }
            : { data: [] }));

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('frezzil');

        expect(await screen.findByText(/Found at another branch/)).toBeDefined();
        expect(screen.getByText('Zeelink Accesories')).toBeDefined();
        expect(screen.getByText(/No product matches "frezzil" at Zeelink Phones/)).toBeDefined();
        expect(screen.getByText(/signed in to Zeelink Phones/)).toBeDefined();
    });

    it('says only "no product matches" when no branch has it either', async () => {
        const api = (await import('../lib/api')).default;
        api.get.mockImplementation(async (url) => (url === '/products/elsewhere'
            ? { data: { here: 'Zeelink Phones', products: [] } }
            : { data: [] }));

        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('nothing like this');

        expect(await screen.findByText(/No product matches/)).toBeDefined();
        await waitFor(() => expect(api.get).toHaveBeenCalledWith('/products/elsewhere', expect.anything()));
        expect(screen.queryByText(/Found at another branch/)).toBeNull();
    });

    it('does not ask about other branches when something here matched', async () => {
        const api = (await import('../lib/api')).default;
        render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

        await type('samsung');

        expect(await screen.findByText('Samsung 25W Charger')).toBeDefined();
        await waitFor(() => expect(api.get).toHaveBeenCalledWith('/products/search', expect.anything()));
        expect(api.get).not.toHaveBeenCalledWith('/products/elsewhere', expect.anything());
    });
});

describe('the list follows the arrow keys', () => {
    it('scrolls the highlighted row into view', async () => {
        const scrolled = [];
        const original = Element.prototype.scrollIntoView;
        Element.prototype.scrollIntoView = function () { scrolled.push(this); };

        try {
            render(<SearchBar vendorId={1} onSelect={vi.fn()} />);

            await type('samsung');
            await screen.findByText('Samsung Cable');
            await userEvent.keyboard('{ArrowDown}{ArrowDown}');

            await waitFor(() => expect(scrolled.at(-1)?.textContent).toContain('Samsung Cable'));
        } finally {
            Element.prototype.scrollIntoView = original;
        }
    });
});
