import { useEffect, useState } from 'react';
import api from '../lib/api';
import { db } from '../lib/db';
import { customerKey, customersAsOf } from '../lib/customers';

/**
 * What a customer owes, for the cashier to judge by. Never a gate.
 *
 * The figure on the device shows at once; the server's replaces it when it
 * answers. `asOf` says how old the device's is, and is null once the server
 * has spoken. `owed` is null when nothing is known at all.
 */
export function useCustomerBalance(vendorId, customer) {
    const [balance, setBalance] = useState({ owed: null, asOf: null });
    const key = customerKey(customer);

    useEffect(() => {
        let live = true;
        let answered = false;

        setBalance({ owed: null, asOf: null });
        if (!key) return undefined;

        db.tillCustomers.get(key)
            .then((row) => {
                if (live && !answered && row) setBalance({ owed: Number(row.amount_owed ?? 0), asOf: customersAsOf(vendorId) });
            })
            .catch(() => { /* no storage: the server's, or nothing */ });

        if (customer.id && navigator.onLine) {
            api.get(`/customers/${customer.id}/outstanding`, { params: { vendor_id: vendorId } })
                .then(({ data }) => {
                    answered = true;
                    if (live) setBalance({ owed: Number(data.outstanding) || 0, asOf: null });
                })
                .catch(() => { /* the device's figure stays */ });
        }

        return () => { live = false; };
    }, [vendorId, key]); // eslint-disable-line react-hooks/exhaustive-deps

    return balance;
}
