import { useCallback, useEffect, useState } from 'react';
import { CUSTOMERS_CHANGED, customersOf, refreshCustomers } from '../lib/customers';

/** The shop's customers as this till has them; null until they are read. */
export function useTillCustomers(vendorId) {
    const [rows, setRows] = useState(null);
    const load = useCallback(() => customersOf(vendorId).then(setRows).catch(() => setRows([])), [vendorId]);

    useEffect(() => {
        load();
        refreshCustomers(vendorId);
        window.addEventListener(CUSTOMERS_CHANGED, load);

        return () => window.removeEventListener(CUSTOMERS_CHANGED, load);
    }, [load, vendorId]);

    return [rows, load];
}
