import { useEffect, useLayoutEffect, useRef, useState } from 'react';

/**
 * A long list that draws only the rows on screen (and a few either side).
 * A supermarket's stock take has thousands of lines: drawing them all made
 * the app slow to open and every click redraw them all. Rows are a fixed
 * height, so where each one sits is simple arithmetic.
 */
export default function VirtualList({ items, rowHeight, renderRow, selectedIndex = -1, empty, className = '', label }) {
    const ref = useRef(null);
    const [scrollTop, setScrollTop] = useState(0);
    const [height, setHeight] = useState(600);
    const frame = useRef(0);

    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return undefined;
        const measure = () => setHeight(el.clientHeight || 600);
        measure();
        const ro = new ResizeObserver(measure);
        ro.observe(el);
        return () => ro.disconnect();
    }, []);

    // The chosen row is kept in view as the keyboard moves through the list.
    useEffect(() => {
        const el = ref.current;
        if (!el || selectedIndex < 0) return;
        const top = selectedIndex * rowHeight;
        if (top < el.scrollTop) el.scrollTop = top;
        else if (top + rowHeight > el.scrollTop + el.clientHeight) el.scrollTop = top + rowHeight - el.clientHeight;
    }, [selectedIndex, rowHeight]);

    // A shorter list (a search, another tab) starts from the top.
    useEffect(() => {
        const el = ref.current;
        if (el && el.scrollTop > items.length * rowHeight) { el.scrollTop = 0; setScrollTop(0); }
    }, [items.length, rowHeight]);

    const onScroll = (e) => {
        const top = e.currentTarget.scrollTop;
        cancelAnimationFrame(frame.current);
        frame.current = requestAnimationFrame(() => setScrollTop(top));
    };

    const overscan = 8;
    const start = Math.max(0, Math.floor(scrollTop / rowHeight) - overscan);
    const end = Math.min(items.length, Math.ceil((scrollTop + height) / rowHeight) + overscan);

    return (
        <ul ref={ref} onScroll={onScroll} role="listbox" aria-label={label} className={`min-h-0 flex-1 overflow-y-auto ${className}`}>
            {items.length === 0 && empty}
            {start > 0 && <li aria-hidden="true" style={{ height: start * rowHeight }} />}
            {items.slice(start, end).map((item, i) => renderRow(item, start + i))}
            {end < items.length && <li aria-hidden="true" style={{ height: (items.length - end) * rowHeight }} />}
        </ul>
    );
}
