import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';

vi.mock('../../shared/revealLine', () => ({ revealLine: vi.fn(), flashLine: vi.fn() }));

import Cart from './Cart';
import { flashLine, revealLine } from '../../shared/revealLine';

// A product just added is brought into view and flashes, however long the sale.

const line = (id) => ({
    id, name: `Product ${id}`, sku: `SKU-${id}`, price: 100, listPrice: 100, qty: 1,
    available_stock: 50, reserved: 0, units: [], unit_id: null, factor: 1, price_type: 'retail',
});

const items = Array.from({ length: 30 }, (_, i) => line(i + 1));
const noop = () => {};
const handlers = { onSelect: noop, onQtyChange: noop, onRemove: noop, onPriceEdit: noop };

// jsdom lays nothing out, so every element reports no boxes. Make the desktop
// rows the ones "on screen" — the phone cards stand for the hidden layout.
const realRects = Element.prototype.getClientRects;

beforeEach(() => {
    Element.prototype.getClientRects = function () {
        return this.classList.contains('cart-row') ? [{}] : [];
    };
});

afterEach(() => {
    Element.prototype.getClientRects = realRects;
    vi.clearAllMocks();
    cleanup();
});

describe('keeping the added line in view', () => {
    it('reveals and flashes the visible row of the line that was added', () => {
        render(<Cart items={items} selectedIdx={29} {...handlers} reveal={{ idx: 29, n: 1 }} />);

        expect(revealLine).toHaveBeenCalledTimes(1);
        const row = revealLine.mock.calls[0][0];
        expect(row.classList.contains('cart-row')).toBe(true);
        expect(row.textContent).toContain('Product 30');
        expect(flashLine).toHaveBeenCalledWith(row);
    });

    it('does it again when the same line is added to again', () => {
        const { rerender } = render(<Cart items={items} selectedIdx={4} {...handlers} reveal={{ idx: 4, n: 1 }} />);
        rerender(<Cart items={items} selectedIdx={4} {...handlers} reveal={{ idx: 4, n: 2 }} />);

        expect(revealLine).toHaveBeenCalledTimes(2);
        expect(revealLine.mock.calls[1][0].textContent).toContain('Product 5');
    });

    it('leaves the scroll alone for anything that is not an add', () => {
        const reveal = { idx: 4, n: 1 };
        const { rerender } = render(<Cart items={items} selectedIdx={null} {...handlers} />);
        expect(revealLine).not.toHaveBeenCalled();

        // Selecting a row or changing a quantity re-renders with the same reveal.
        rerender(<Cart items={items} selectedIdx={4} {...handlers} reveal={reveal} />);
        rerender(<Cart items={items} selectedIdx={7} {...handlers} reveal={reveal} />);
        expect(revealLine).toHaveBeenCalledTimes(1);
    });
});
