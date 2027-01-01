import { useState, useRef, useEffect, useCallback } from 'react';
import { describeRefresh, refreshWait, REFRESH_NOTE_MS, TILL_REFRESH_EVENT } from '../lib/tillRefresh';
import { useKeyboard } from '../hooks/useKeyboard';
import { useSync } from '../hooks/useSync';
import { fmt, generateOfflineId } from '../lib/format';
import { createCheckoutId } from '../lib/checkoutId';
import { newPublicToken } from '../lib/publicToken';
import { cartFloorTotal } from '../lib/cartFloor';
import { addToCart, roomFor } from '../lib/cartAdd';
import { findUnit, lineFields, prepareLine } from '../lib/units';
import { belowCostLines } from '../lib/belowCost';
import { formatQty, halfUnitPrice, hasHalf, lineNet } from '../lib/halves';
import {
    cacheServerList, cachedServerList, heldSalesVersion, holdLocally,
    mergedHeldSales, newClientRef, queueRemoval, syncHeldSales, takeLocalHold, unreachable,
} from '../lib/heldSales';
import { shouldRedirectTypingToSearch } from '../lib/typeAhead';
import { db } from '../lib/db';
import { pruneOldSales, putBackOrphanedReturns, putBackReturnedSale, recordSale, settleReturnedSale } from '../lib/salesHistory';
import { announceShift, cachedSession, closeShift } from '../lib/shift';
import api from '../lib/api';
import { formatShopDate, serverNow } from '../lib/clock';
import Cart from '../components/Cart';
import SearchBar from '../components/SearchBar';
import SuspendedSalesModal from '../components/SuspendedSalesModal';
import BarcodeScanner from '../components/BarcodeScanner';
import ActionGrid from '../components/ActionGrid';
import SplitPaymentModal from '../components/SplitPaymentModal';
import RecordDebtModal from '../components/RecordDebtModal';
import CustomerPicker from '../components/CustomerPicker';
import { noteCustomerSale, saleCustomerPayload } from '../lib/customers';
import DiscountModal from '../components/DiscountModal';
import QuantityModal from '../components/QuantityModal';
import PriceModal from '../components/PriceModal';
import ReturnModal from '../components/ReturnModal';
import ZReportModal from '../components/ZReportModal';
import CashUpModal from '../components/CashUpModal';
import ExpenseModal from '../components/ExpenseModal';
import DebtRepaymentModal from '../components/DebtRepaymentModal';
import ReceiptModal from '../components/ReceiptModal';
import StuckSalesModal from '../components/StuckSalesModal';
import SalesHistoryModal from '../components/SalesHistoryModal';
import SalesHistoryScreen from '../components/SalesHistoryScreen';
import PickingsModal from '../components/PickingsModal';
import CashSubmitModal from '../components/CashSubmitModal';
import ProcurementsModal from '../components/ProcurementsModal';

const CONFIG = window.POS_CONFIG ?? {};

/** The windows that take payment. Cash, POS and Transfer need none: one tap records the sale. */
const PAYMENT_WINDOWS = ['split', 'recordDebt'];

// Small button used inside the mobile "More" sheet
const SheetBtn = ({ label, onClick, disabled = false, color = 'gray' }) => {
    const colors = {
        gray:   'bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300',
        green:  'bg-green-50 dark:bg-green-950 text-green-700 dark:text-green-400',
        orange: 'bg-orange-50 dark:bg-orange-950 text-orange-600 dark:text-orange-400',
        red:    'bg-red-50 dark:bg-red-950 text-red-600 dark:text-red-400',
        blue:   'bg-blue-50 dark:bg-blue-950 text-blue-600 dark:text-blue-400',
    };
    return (
        <button
            onClick={onClick}
            disabled={disabled}
            className={`py-3 rounded-xl text-xs font-bold transition-all active:scale-95
                ${colors[color]} ${disabled ? 'opacity-40 cursor-not-allowed' : 'cursor-pointer'}`}
        >
            {label}
        </button>
    );
};

const TopMenu = ({ setModal, panelUrl, pendingProcurementsCount }) => {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (menuRef.current && !menuRef.current.contains(e.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const handleAction = (action) => {
        setOpen(false);
        if (action === 'dashboard') {
            window.location.href = panelUrl;
        } else {
            setModal(action);
        }
    };

    return (
        <div className="relative" ref={menuRef}>
            <button 
                onClick={() => setOpen(!open)}
                className={`relative flex items-center gap-1.5 text-xs font-medium px-2 py-1.5 rounded-lg transition-colors ${open ? 'bg-gray-100 dark:bg-gray-800 text-gray-900 dark:text-gray-100' : 'text-gray-500 dark:text-gray-400 hover:text-[#068B03]'}`}
            >
                {pendingProcurementsCount > 0 && (
                    <span className="absolute top-1 right-1 w-2 h-2 rounded-full bg-red-500 border border-white dark:border-gray-900"></span>
                )}
                <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 6h16M4 12h16M4 18h16" />
                </svg>
                Menu
            </button>

            {open && (
                <div className="absolute right-0 mt-2 w-48 bg-white dark:bg-gray-800 rounded-xl shadow-xl border border-gray-100 dark:border-gray-700 py-1.5 z-50">
                    <div className="px-3 py-1.5 text-[10px] font-bold text-gray-400 uppercase tracking-widest">General</div>
                    {panelUrl && (
                        <button onClick={() => handleAction('dashboard')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                            <svg className="w-4 h-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" /></svg>
                            Dashboard
                        </button>
                    )}
                    <button onClick={() => handleAction('salesHistory')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                        <svg className="w-4 h-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" /></svg>
                        My Sales
                    </button>

                    <div className="h-px bg-gray-100 dark:bg-gray-700 my-1.5"></div>
                    <div className="px-3 py-1.5 text-[10px] font-bold text-gray-400 uppercase tracking-widest">Shift & Admin</div>
                    
                    <button onClick={() => handleAction('expense')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                        Expense
                    </button>
                    <button onClick={() => handleAction('procurements')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2 justify-between">
                        <span>Receive Stock</span>
                        {pendingProcurementsCount > 0 && (
                            <span className="bg-red-100 text-red-600 dark:bg-red-900/40 dark:text-red-400 py-0.5 px-2 rounded-full text-[10px] font-bold">
                                {pendingProcurementsCount}
                            </span>
                        )}
                    </button>
                    <button onClick={() => handleAction('debtRepayment')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                        Debt Repayment
                    </button>
                    <button onClick={() => handleAction('submitCash')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                        Submit Cash
                    </button>
                    <button onClick={() => handleAction('zreport')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                        Z-Report
                    </button>
                    <button onClick={() => handleAction('cashup')} className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center gap-2">
                        End of Day
                    </button>
                </div>
            )}
        </div>
    );
};

/**
 * How often an open till re-reads the held sales and the procurement badge.
 * Every check boots the whole app on the server; every 20 seconds from every
 * till, all day, helped use up the shared hosting account (503s). A minute is
 * plenty for lists the cashier opens by hand, and each is re-read on any
 * change made here anyway.
 */
const PENDING_POLL_MS = 60_000;

/** Two arrows in a circle; turns while the till is refreshing. */
function RefreshIcon({ spinning = false, className = '' }) {
    return (
        <svg className={`${className} ${spinning ? 'animate-spin' : ''}`} fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
        </svg>
    );
}

export default function POS({ user, vendorId, storeId, shift, onShiftClosed, onLogout }) {
    const vendorSettings = JSON.parse(localStorage.getItem('pos_vendor_settings') ?? '{}');
    const VAT_ENABLED = vendorSettings.vat_enabled ?? true;
    const VAT_RATE    = vendorSettings.vat_rate    ?? 7.5;
    // Set by the vendor in Store Profile. A till that logged in before the
    // setting existed has no key, and keeps asking as it always did.
    const ASK_QUANTITY = vendorSettings.ask_quantity ?? true;
    // Whether a cashier may change a unit price. Off unless the vendor turned
    // it on in Store Profile — and the server holds to it whatever the till
    // sends, so this only decides what the screen offers.
    const ALLOW_PRICE_CHANGE = vendorSettings.allow_price_change ?? false;
    // On until the shop turns it off, and on a till that has not been told yet.
    const ALLOW_DEBT = vendorSettings.allow_debt ?? true;

    const [cart, setCart]                 = useState(() => {
        try { return JSON.parse(localStorage.getItem('pos_cart')) || []; } catch { return []; }
    });
    const [selectedIdx, setSelectedIdx]   = useState(null);
    // The line the last add touched, with a counter so the same line added
    // again is still news: the cart scrolls to it and flashes it.
    const [reveal, setReveal]             = useState(null);
    // Picked from the search box, not yet in the sale. Held here rather than
    // added so that Escape at the quantity box means nothing happened.
    const [pendingProduct, setPendingProduct] = useState(null);
    const [customer, setCustomer]         = useState(() => {
        try { return JSON.parse(localStorage.getItem('pos_customer')) || null; } catch { return null; }
    });
    // A discount restored without its signed approval was saved by a bundle
    // from before approvals were signed. The server would refuse the sale it
    // went out on, so it is dropped here and the manager asked again.
    const [cartDiscount, setCartDiscount] = useState(() => {
        const none = { amount: 0, type: 'fixed', approvedBy: null, approval: null };
        try {
            const saved = JSON.parse(localStorage.getItem('pos_cartDiscount'));
            return saved && saved.amount > 0 && saved.approval ? saved : none;
        } catch { return none; }
    });
    // Set when a refused sale is pulled back in, so the corrected sale is
    // recorded on the day the goods actually left rather than the day it was
    // put right. Null for an ordinary sale.
    const [recoveredAt, setRecoveredAt]   = useState(() => {
        try { return localStorage.getItem('pos_recoveredAt') || null; } catch { return null; }
    });
    // Which refused sale is in the cart. It stays on this till until the
    // corrected one is saved, and goes back on the stuck list if the cart is
    // emptied instead.
    const [recoveredFrom, setRecoveredFrom] = useState(() => {
        try { return localStorage.getItem('pos_recoveredFrom') || null; } catch { return null; }
    });
    const [session, setSession]           = useState(() => cachedSession());
    const [isOnline, setIsOnline]         = useState(navigator.onLine);
    const [modal, setModal]               = useState(null);
    const [lastSale, setLastSale]         = useState(null);
    const [saleError, setSaleError]       = useState(null);
    const [stuckSales, setStuckSales]     = useState([]);
    const [pendingSales, setPendingSales] = useState([]);
    const [pendingError, setPendingError] = useState(null);
    const [isReprintView, setIsReprintView] = useState(false);
    const [showMobileMore, setShowMobileMore] = useState(false);
    const [isDark, setIsDark] = useState(() => localStorage.getItem('darkMode') === 'true');

    const toggleDark = () => {
        const next = !isDark;
        setIsDark(next);
        localStorage.setItem('darkMode', String(next));
        document.documentElement.classList.toggle('dark', next);
    };

    useEffect(() => {
        localStorage.setItem('pos_cart', JSON.stringify(cart));
        localStorage.setItem('pos_customer', JSON.stringify(customer));
        localStorage.setItem('pos_cartDiscount', JSON.stringify(cartDiscount));
        if (recoveredAt) {
            localStorage.setItem('pos_recoveredAt', recoveredAt);
        } else {
            localStorage.removeItem('pos_recoveredAt');
        }
        if (recoveredFrom) {
            localStorage.setItem('pos_recoveredFrom', recoveredFrom);
        } else {
            localStorage.removeItem('pos_recoveredFrom');
        }
    }, [cart, customer, cartDiscount, recoveredAt, recoveredFrom]);

    const searchRef = useRef(null);

    const { syncNow, refreshStuck, checkCatalogue, catalogueLoading, updateReady } = useSync(vendorId, user?.id, setStuckSales);

    // Older than the retention window is not this till's business to hold.
    useEffect(() => {
        pruneOldSales().catch(() => {});
    }, []);

    useEffect(() => {
        const on  = () => setIsOnline(true);
        const off = () => setIsOnline(false);
        window.addEventListener('online', on);
        window.addEventListener('offline', off);
        return () => { window.removeEventListener('online', on); window.removeEventListener('offline', off); };
    }, []);

    // A till that started the day with no signal has no server session id yet,
    // so its sales cannot be stamped with one. This asks again once, when the
    // component has a shift but no session — the background sync keeps trying
    // regardless, and the sale queue does not depend on the answer.
    //
    // A remembered session from another day counts as none: the cache
    // outlives a cash-up, so the morning after, a till that opened offline
    // was still holding yesterday's closed session and never asked again.
    useEffect(() => {
        if (!shift) return;

        const sameDay = session && String(session.business_date ?? '').slice(0, 10) === shift.business_date;

        if (sameDay) return;

        announceShift(shift)
            .then((opened) => setSession(opened ?? cachedSession()))
            .catch(() => { /* still offline — the till sells regardless */ });
    }, [session, shift]);

    // ── Pending (suspended) sales ────────────────────────────────────
    // No slots, no popup: held sales are reached from the top bar. Polled so
    // a sale held on another till by the same cashier shows up here too.
    //
    // Nothing here waits for the server. Holding, resuming and discarding
    // happen on this till at once and are sent in the background (see
    // lib/heldSales). On mobile data each of them used to sit on a round trip,
    // and the list on another, while the customer waited.

    // The server's list, with anything held or taken off here and not yet
    // sent folded in, so the list matches what this till has done.
    const showPendingSales = useCallback(async (serverList) => {
        try {
            setPendingSales(await mergedHeldSales(vendorId, user?.id, serverList));
        } catch {
            setPendingSales(serverList);
        }
    }, [vendorId, user?.id]);

    // From the last list the server gave: no waiting.
    const showCachedPendingSales = useCallback(
        () => showPendingSales(cachedServerList(vendorId, user?.id)),
        [showPendingSales, vendorId, user?.id],
    );

    const loadPendingSales = useCallback(async () => {
        const asked = heldSalesVersion();

        try {
            const { data } = await api.get('/suspended', { params: { vendor_id: vendorId } });

            // Something was held, resumed or sent while this was on its way,
            // so the answer may still list a sale that is gone. The list
            // remembered here is already up to date.
            if (heldSalesVersion() !== asked) return showCachedPendingSales();

            cacheServerList(vendorId, user?.id, data);
            await showPendingSales(data);
        } catch {
            await showCachedPendingSales();
        }
    }, [vendorId, user?.id, showPendingSales, showCachedPendingSales]);

    // After a hold, resume or discard: show it now, send it, then refresh.
    const afterHeldSaleChange = useCallback(() => {
        showCachedPendingSales();
        syncHeldSales(vendorId, user?.id)
            .catch(() => { /* the regular sync tries again */ })
            .finally(() => loadPendingSales());
    }, [showCachedPendingSales, loadPendingSales, vendorId, user?.id]);

    const [pendingProcurementsCount, setPendingProcurementsCount] = useState(0);

    const loadPendingProcurementsCount = useCallback(async () => {
        try {
            const { data } = await api.get('/procurements', { params: { vendor_id: vendorId } });
            setPendingProcurementsCount(data.procurements?.length || 0);
        } catch { /* offline */ }
    }, [vendorId]);

    useEffect(() => {
        // The remembered list straight away; the live one when it arrives.
        showCachedPendingSales();
        loadPendingSales();
        loadPendingProcurementsCount();
        const refresh = () => { loadPendingSales(); loadPendingProcurementsCount(); };
        // Skipped while the till is off screen; caught up the moment it is back.
        const interval = setInterval(() => { if (document.visibilityState !== 'hidden') refresh(); }, PENDING_POLL_MS);
        const onVisible = () => { if (document.visibilityState === 'visible') refresh(); };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            clearInterval(interval);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [showCachedPendingSales, loadPendingSales, loadPendingProcurementsCount]);

    // ── Refresh button ──
    // Products, held sales and procurements now, without reloading the page:
    // the cart, the sale in progress and the screen all stay as they are.
    const [refreshing, setRefreshing] = useState(false);
    const [refreshNote, setRefreshNote] = useState(null);
    const lastRefreshRef = useRef(0);
    const noteTimerRef = useRef(null);

    const showRefreshNote = useCallback((text) => {
        setRefreshNote(text);
        clearTimeout(noteTimerRef.current);
        noteTimerRef.current = setTimeout(() => setRefreshNote(null), REFRESH_NOTE_MS);
    }, []);

    useEffect(() => () => clearTimeout(noteTimerRef.current), []);

    const refreshTill = async () => {
        if (refreshing) return;
        if (!navigator.onLine) { showRefreshNote("You're offline — the till updates itself when it's back."); return; }
        if (catalogueLoading) { showRefreshNote('Products are already updating…'); return; }
        if (refreshWait(lastRefreshRef.current) > 0) { showRefreshNote('Just checked — try again in a few seconds.'); return; }

        lastRefreshRef.current = Date.now();
        setRefreshing(true);
        setRefreshNote(null);

        try {
            // Sales waiting to go up go first, so the stock that comes back
            // already counts them.
            await syncNow().catch(() => {});
            const [catalogue] = await Promise.all([
                checkCatalogue(),
                Promise.resolve(loadPendingSales()).catch(() => {}),
                Promise.resolve(loadPendingProcurementsCount()).catch(() => {}),
            ]);
            window.dispatchEvent(new Event(TILL_REFRESH_EVENT));
            showRefreshNote(describeRefresh(catalogue));
        } finally {
            setRefreshing(false);
        }
    };

    // A refused sale brought back to be corrected that is no longer in the
    // cart by any route: cleared, voided, or its last line taken out. (Once it
    // has been rung again there is nothing left to put back.)
    useEffect(() => {
        if (cart.length > 0 || !recoveredFrom) return;

        setRecoveredFrom(null);
        setRecoveredAt(null);
        putBackReturnedSale(recoveredFrom)
            .then((back) => {
                if (!back) return;
                showRefreshNote('That sale is back on the stuck list.');
                return refreshStuck();
            })
            .catch(() => { /* put back when the till next opens */ });
    }, [cart, recoveredFrom]); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        putBackOrphanedReturns(recoveredFrom).then((n) => n > 0 && refreshStuck()).catch(() => {});
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const suspendCurrentSale = async () => {
        if (cartEmpty) return;
        setPendingError(null);

        // Held, it would be both here and on the stuck list, and rung twice.
        if (recoveredFrom) {
            showRefreshNote("A stuck sale can't be suspended. Finish it, or clear the cart to put it back.");
            return;
        }

        const payload = {
            customer_id: customer?.id ?? null,
            label:       customer?.name ?? null,
            cart_data:   { items: cart, customer },
            client_ref:  newClientRef(),
        };

        try {
            await holdLocally(vendorId, user?.id, payload);
        } catch {
            // This till's storage refused it (a private window, or full):
            // straight to the server instead, and wait for it.
            try {
                await api.post('/suspended', { vendor_id: vendorId, ...payload });
            } catch {
                setPendingError("Couldn't hold this sale — it has NOT been saved. Try again.");
                return;
            }
        }

        clearCart();
        afterHeldSaleChange();
    };

    const resumePendingSale = async (sale) => {
        if (!cartEmpty) return;
        setPendingError(null);

        // Resumed from the copy this till already has: a held sale never
        // changes, so it is the same cart the server would send back.
        try {
            if (sale.local) {
                await takeLocalHold(vendorId, user?.id, sale);
            } else {
                await queueRemoval(vendorId, user?.id, sale.id);
            }
        } catch {
            if (sale.local) {
                setPendingError("Couldn't resume this held sale — try again.");
                return;
            }

            // Storage refused: ask the server, as before.
            try {
                await api.post(`/suspended/${sale.id}/resume`, { vendor_id: vendorId });
            } catch (error) {
                setPendingError(unreachable(error)
                    ? "Couldn't resume this held sale — try again."
                    : 'This sale is no longer on hold.');
                loadPendingSales();
                return;
            }
        }

        setCart(sale.cart_data?.items || []);
        setCustomer(sale.cart_data?.customer || null);
        afterHeldSaleChange();
    };

    const clearPendingSale = async (id) => {
        setPendingError(null);

        const sale = pendingSales.find((s) => s.id === id);

        try {
            if (sale?.local) {
                await takeLocalHold(vendorId, user?.id, sale);
            } else {
                await queueRemoval(vendorId, user?.id, id);
            }
        } catch {
            if (sale?.local) {
                setPendingError("Couldn't discard this held sale — try again.");
                return;
            }

            try {
                await api.delete(`/suspended/${id}`, { data: { vendor_id: vendorId } });
            } catch (error) {
                if (unreachable(error) || error?.response?.status !== 404) {
                    setPendingError("Couldn't discard this held sale — try again.");
                    return;
                }
            }
        }

        afterHeldSaleChange();
    };

    // ── Cart operations ──────────────────────────────────────────────

    /**
     * Puts goods in the cart. The only function that does.
     *
     * Adding, never setting: a product already on the sale gains the quantity
     * rather than being replaced by it. Scanning the same charger three times
     * means three chargers, and asking for two of something already sitting
     * at four means six — which is what a cashier reaching for a second
     * handful means, and the opposite of what the quantity box does when it
     * is opened on an existing cart line to correct it.
     *
     * It used to seat the line here and open the quantity box afterwards, so
     * a cashier who picked the wrong product and pressed Escape was left with
     * it in the sale at qty 1 with nothing on screen to say so. Nothing enters
     * the cart now until a quantity is confirmed.
     */
    const addProduct = useCallback((product, qty = 1) => {
        setCart((prev) => {
            const { items, index } = addToCart(prev, product, qty, priceModeRef.current);
            setSelectedIdx(index);
            setReveal((r) => ({ idx: index, n: (r?.n ?? 0) + 1 }));
            return items;
        });

        // No focus call here on purpose. The effect below owns the caret and
        // already runs on every cart change — doing it here as well meant a
        // timer racing whatever modal was opening next for the keyboard.
    }, []);

    const askQuantityFor = useCallback((product) => {
        // Already in its selling unit, so the quantity box counts crates and
        // stops at the crates the shelf holds.
        setPendingProduct(prepareLine(product, priceModeRef.current));
        setModal('addQuantity');
    }, []);

    // Every way a product reaches the sale — picked from search, scanned in
    // the search box, scanned by the camera — comes through here, so the
    // vendor's "ask for quantity" setting means the same thing for all three.
    const pickProduct = useCallback((product) => {
        if (ASK_QUANTITY) askQuantityFor(product);
        else addProduct(product, 1);
    }, [ASK_QUANTITY, askQuantityFor, addProduct]);

    // ── Selling units ────────────────────────────────────────────────

    // Retail or wholesale for the whole cart. Each line can still be switched
    // on its own; this sets every line, and the lines added after it.
    const [priceMode, setPriceModeState] = useState('retail');
    const priceModeRef = useRef('retail');

    // Reprices one line in a unit and price type. The negotiated price and line
    // discount go: they were agreed for the old unit, not this one.
    const repriceLine = (prev, idx, unitId, priceType) => {
        const line = prev[idx];
        const unit = findUnit(line, unitId);

        if (! unit) return prev;

        const next = { ...line, ...lineFields(unit, priceType), lineDiscount: 0 };
        const room = roomFor(prev, next, idx);

        // Not even one of that unit fits on what the shelf holds.
        if (room < 1) return prev;

        next.qty = Math.min(next.qty, room);

        const items = [...prev];
        items[idx] = next;

        return items;
    };

    const changeLineUnit = (idx, unitId) => {
        setCart((prev) => repriceLine(prev, idx, unitId, prev[idx]?.requested_price_type ?? priceModeRef.current));
    };

    const changeLinePriceType = (idx, priceType) => {
        setCart((prev) => repriceLine(prev, idx, prev[idx]?.unit_id, priceType));
    };

    const setPriceMode = (priceType) => {
        priceModeRef.current = priceType;
        setPriceModeState(priceType);
        setCart((prev) => prev.reduce(
            (items, line, idx) => (line.unit_id != null ? repriceLine(items, idx, line.unit_id, priceType) : items),
            prev,
        ));
    };

    // Any cashier may change which unit a product goes in as. Saved on the
    // device at once so the next scan uses it, and on the server so every
    // other till does too after its next catalogue refresh.
    const setDefaultUnit = async (idx, unitId) => {
        const productId = cart[idx]?.id;

        if (productId == null) return;

        setCart((prev) => prev.map((line) => (line.id === productId ? { ...line, default_unit_id: unitId } : line)));

        try {
            await db.products.update(productId, { default_unit_id: unitId });
        } catch { /* the device copy is refreshed from the server soon anyway */ }

        try {
            await api.post(`/products/${productId}/default-unit`, { vendor_id: vendorId, unit_id: unitId });
        } catch { /* offline: this till keeps it; the others learn it when it next saves online */ }
    };

    const cancelPending = useCallback(() => {
        setPendingProduct(null);
        setModal(null);
    }, []);

    const confirmPending = useCallback((qty) => {
        // Zero is how the quantity box removes a cart line. Nothing to remove
        // here — this product was never added — so it just means "never mind".
        if (pendingProduct && qty >= 1) addProduct(pendingProduct, qty);
        cancelPending();
    }, [pendingProduct, addProduct, cancelPending]);

    // Haggling still starts from the quantity box rather than costing the
    // cashier a trip through the cart: the line goes in at the quantity
    // typed, and the price modal opens on it. addProduct has already pointed
    // selectedIdx at it by the time this renders.
    const negotiatePending = useCallback((qty) => {
        if (! pendingProduct) return;

        addProduct(pendingProduct, qty);
        setPendingProduct(null);
        setModal('price');
    }, [pendingProduct, addProduct]);

    const updateQty = (idx, qty) => {
        // Zero (or less) takes the line out. ½ is a real quantity for a shop
        // that sells halves; everyone else never reaches here with one.
        if (qty <= 0) { removeItem(idx); return; }
        setCart((prev) => {
            // Belt and braces, like the price floor below: the quantity box
            // and the + button already stop at the shelf.
            if (qty > roomFor(prev, prev[idx], idx)) return prev;

            const u = [...prev]; u[idx] = { ...u[idx], qty }; return u;
        });
    };

    const updatePrice = (idx, price) => {
        setCart((prev) => {
            const u = [...prev];
            const floor = u[idx].min_price ?? u[idx].listPrice ?? u[idx].price;
            // Belt and braces — PriceModal already blocks this, and the server
            // refuses it outright, but nothing here should be able to seat a
            // below-floor price in the cart in the first place.
            u[idx] = { ...u[idx], price: Math.max(price, floor) };
            return u;
        });
    };

    // A refused sale handed back to the till, from the stuck list or from
    // Sales history. Only ever offered on an empty cart: loading one sale over
    // another would lose whatever is on screen.
    const returnRefusedToCart = ({ lines, completedAt, customer: buyer, offlineId }) => {
        setCart(lines);
        setCustomer(buyer ?? null);
        setRecoveredAt(completedAt ?? null);
        setRecoveredFrom(offlineId);
        setSelectedIdx(null);
        setCartDiscount({ amount: 0, type: 'fixed', approvedBy: null, approval: null });
        setModal(null);
        syncNow();
    };

    const removeItem = (idx) => {
        setCart((prev) => prev.filter((_, i) => i !== idx));
        setSelectedIdx(null);
    };

    const handleCartSelect = (idx) => {
        setSelectedIdx(idx);
        if (window.innerWidth < 768) setModal('quantity');
    };

    const clearCart = () => {
        setCart([]);
        // The next customer starts at retail; wholesale is chosen per sale.
        priceModeRef.current = 'retail';
        setPriceModeState('retail');
        setRecoveredAt(null);
        setSelectedIdx(null);
        setCustomer(null);
        setCartDiscount({ amount: 0, type: 'fixed', approvedBy: null, approval: null });
    };

    // ── Totals ───────────────────────────────────────────────────────

    const subtotal       = cart.reduce((s, i) => s + lineNet(i), 0);

    // "3 products · 7 items": lines, and units as sold — 2 Packs is 2 items,
    // not the 24 pieces inside them. Nothing when the cart is empty.
    // Lines selling at or below cost: shown beside the pay buttons, since the
    // quick ones (CASH / POS / TFER, F7 / F11 / F12) skip the payment screen.
    const belowCostCount = belowCostLines(cart).length;

    const cartCountsText = cart.length === 0 ? '' : (() => {
        const items = cart.reduce((n, i) => n + (Number(i.qty) || 0), 0);

        return `${cart.length} ${cart.length === 1 ? 'product' : 'products'} · ${formatQty(items)} ${items === 1 ? 'item' : 'items'}`;
    })();

    // The least this cart may sell for, the same sum the server works out in
    // PosPriceFloor::guard(). Every line can sit exactly on its own floor and
    // still be dragged under it by a discount applied to the whole cart — which
    // the till used to allow and the server then refused. Offline that refusal
    // arrives long after the customer has gone, as a sale that can never sync.
    const cartFloor      = cartFloorTotal(cart);
    const discountAmount = cartDiscount.type === 'percentage'
        ? subtotal * (cartDiscount.amount / 100)
        : cartDiscount.amount;
    const vatAmount = VAT_ENABLED ? (subtotal - discountAmount) * (VAT_RATE / 100) : 0;
    const total     = subtotal - discountAmount + vatAmount;
    const cartEmpty = cart.length === 0;

    // ── Complete sale ────────────────────────────────────────────────

    // Guards one checkout from being rung up twice.
    //
    // A ref and not state: two taps a few milliseconds apart both run before
    // React has re-rendered, so both would read the same stale `false` from
    // state and both would submit. A ref updates synchronously, so the second
    // tap sees the first one's flag and stops.
    const submittingRef = useRef(false);
    const [submitting, setSubmitting] = useState(false);

    // The id that identifies THIS checkout to the server, held still across
    // repeated attempts at it. See lib/checkoutId for why that matters and what
    // it used to do instead.
    const checkoutRef = useRef(null);
    checkoutRef.current ??= createCheckoutId(generateOfflineId, newPublicToken);

    const completeSale = async (payment) => {
        if (submittingRef.current) return;

        submittingRef.current = true;
        setSubmitting(true);

        try {
            await submitSale(payment);
        } finally {
            submittingRef.current = false;
            setSubmitting(false);
        }
    };

    // `buyer` is whoever the payment window settled on, when it asked.
    const submitSale = async ({ paymentMethod, amountTendered, payments, buyer = customer }) => {
        const isSplit = paymentMethod === 'split';

        const payload = {
            offline_id:              checkoutRef.current.forAttempt(),
            // The customer's receipt address, minted here so the QR can be
            // printed before (or without) the server ever seeing the sale.
            public_token:            checkoutRef.current.tokenForAttempt(),
            vendor_id:               vendorId,
            // Where and by whom, fixed now rather than worked out whenever the
            // queue happens to sync — by then a different login may be on this
            // till. Null store only on a till signed in before branches were
            // recorded; the server then uses the till login's own branch.
            store_id:                storeId ?? null,
            cashier_id:              user.id,
            pos_session_id:          session?.id ?? null,
            customer_id:             buyer?.id ?? null,
            // Who that is, for one added here that the server has not met yet.
            customer:                saleCustomerPayload(buyer),
            items: cart.map((item) => ({
                product_id:      item.id,
                product_name:    item.name,
                product_sku:     item.sku ?? null,
                // Per unit sold — one crate's price on a crate line.
                unit_price:      item.price,
                // Always in base units (bottles). The server works this out
                // again from the unit itself; it is sent so an older server
                // and the receipt both read a sensible number.
                quantity:        item.qty * (item.factor || 1),
                discount_amount: item.lineDiscount || 0,
                total:           lineNet(item),
                product_unit_id: item.unit_id ?? null,
                unit_qty:        item.unit_id != null ? item.qty : null,
                unit_name:       item.unit_name ?? null,
                sold_unit_price: item.unit_id != null ? item.price : null,
                // What the half of a "1½ Crate" line was charged. Only sent
                // with a half in it; the server reprices it from the catalogue
                // unless price changes are on, and checks the floor either way.
                ...(hasHalf(item.qty) ? { half_unit_price: halfUnitPrice(item) } : {}),
                price_type:      item.price_type ?? 'retail',
            })),
            discount_amount:         discountAmount,
            discount_type:           cartDiscount.type,
            discount_scope:          'cart',
            discount_approved_by:    cartDiscount.approvedBy,
            // Always sent, null when there is no discount: its presence is how
            // the server tells this till from one built before approvals were
            // signed.
            discount_approval:       discountAmount > 0 ? (cartDiscount.approval ?? null) : null,
            vat_rate:                VAT_RATE,
            subtotal,
            vat_amount:              vatAmount,
            total,
            payment_method:          paymentMethod,
            amount_tendered:         amountTendered,
            change_given:            Math.max(0, amountTendered - total),
            payments:                isSplit ? payments : null,
            // A UTC instant on the server's clock, never this PC's: a till set
            // to the wrong time or timezone would otherwise file the sale
            // under the wrong day. The PC's own reading goes alongside, only
            // so a wrong clock can be traced afterwards.
            completed_at:            recoveredAt ?? serverNow().toISOString(),
            device_recorded_at:      new Date().toISOString(),
            // So the server stops listing the refused one as missing.
            replaces_offline_id:     recoveredFrom,
        };

        let savedSale = { ...payload };

        // What the device keeps but the server is never sent, because it
        // already knows it: the customer record rather than just an id, who
        // rang the sale, and whether VAT applied. The till needs all three to
        // reprint this receipt with no connection.
        const localOnly = {
            customer: buyer,
            cashier_name: user.name,
            vat_enabled:  VAT_ENABLED,
        };

        // Put everything in the sync queue for instant checkout, even when online.
        // The refused sale this one corrects goes in the same step, so the till
        // never holds both, nor neither.
        await db.transaction('rw', db.offlineSales, db.sales, async () => {
            await db.offlineSales.add({ ...payload, cashier_name: user.name, synced: 0 });
            await recordSale({ ...payload, ...localOnly }, user.id);
            await settleReturnedSale(recoveredFrom);
        });
        noteCustomerSale(vendorId, buyer, payload).catch(() => {});

        const receiptSale = {
            // Null until the sale syncs. The receipt is always built here, so
            // the id is no longer needed to print — the public_token below is
            // what puts the QR on the paper.
            id:                      savedSale.id ?? null,
            reference:               savedSale.reference ?? payload.offline_id,
            public_token:            payload.public_token,
            // The sale's own time, so a receipt reprinted later is stamped when
            // it was rung rather than when it was reprinted.
            completed_at:            payload.completed_at,
            // Printed on the receipt, and only knowable here — the modal has no
            // access to the signed-in user.
            cashier_name:            user.name,
            items:                   payload.items,
            subtotal,
            discount_amount:         discountAmount,
            vat_amount:              vatAmount,
            // The rate this sale was actually computed with, not a constant
            // baked into the receipt. The old receipt printed "VAT (7.5%)"
            // whatever the store charged, and printed it even with VAT off.
            vat_rate:                VAT_RATE,
            vat_enabled:             VAT_ENABLED,
            total,
            payment_method:          paymentMethod,
            amount_tendered:         amountTendered,
            change_given:            Math.max(0, amountTendered - total),
            payments:                isSplit ? payments : null,
            customer: buyer,
        };

        // This checkout is done, so the next customer starts a new one.
        checkoutRef.current.settled();

        // Queued rather than posted, so nudge the sync instead of waiting for
        // its next cycle — the cashier should not be left wondering.
        if (recoveredAt) {
            setRecoveredAt(null);
        }
        
        syncNow().catch(() => {});

        clearCart();
        setModal(null);
        setIsReprintView(false);
        setLastSale(receiptSale);
    };

    // ── Focus (desktop) ──────────────────────────────────────────────

    // Anything covering the till owns the keyboard while it is up.
    const tillIsCovered = Boolean(modal || lastSale || saleError || submitting || showMobileMore);

    // Never taken off a field someone is actually filling in — including the
    // search box itself, where this is a no-op anyway.
    const focusSearch = useCallback(() => {
        const tag = document.activeElement?.tagName;

        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(tag)) return;

        searchRef.current?.focus();
    }, []);

    // The caret belongs in the search box whenever nothing is covering the
    // till, so the next scan or product name just types. Owned here rather
    // than at each of the twenty-odd places that close something: a modal
    // added later cannot forget to hand focus back, because it never had to
    // remember. Runs on cart changes too — clicking a row or a bin icon puts
    // focus on that button, and the next thing the cashier does is type.
    //
    // Only the desktop search bar carries searchRef, and it is display:none
    // below md, so this is inert on a phone — where forcing focus would mean
    // an on-screen keyboard shoving the till off the screen after every tap.
    useEffect(() => {
        if (tillIsCovered) {
            // Hand the keyboard away the moment something covers the till.
            // A popup owns its own focus, but if it ever fails to take it,
            // the caret must not still be sitting in the search box behind —
            // that is how a typed quantity ends up as invisible text in the
            // product search instead. Only ever the search box, never
            // whatever the popup has just focused: a child's effect runs
            // before its parent's, so by here the popup already holds it.
            searchRef.current?.blur();

            return;
        }

        const t = setTimeout(focusSearch, 60);

        return () => clearTimeout(t);
    }, [tillIsCovered, cart, focusSearch]);

    // And if a keystroke does land on the page at large — focus lost to a
    // button, or a handheld scanner firing at whatever happens to be focused
    // — it is redirected into the search box rather than dropped. Focusing
    // during keydown lets the character itself land in the box.
    useEffect(() => {
        const onKeyDown = (e) => {
            if (! shouldRedirectTypingToSearch({
                key: e.key,
                ctrlKey: e.ctrlKey,
                metaKey: e.metaKey,
                altKey: e.altKey,
                activeTag: document.activeElement?.tagName,
                blocked: tillIsCovered,
            })) return;

            searchRef.current?.focus();
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [tillIsCovered]);

    // ── Keyboard shortcuts (desktop) ─────────────────────────────────

    // Function keys and Escape keep working while the cashier is typing —
    // they have to, now that the search box holds focus almost all the time.
    // Left on the default (ignored while a field has focus) they would have
    // gone quiet exactly when the till became keyboard-first.
    // While a payment window is up, only its own keys work: nothing may change
    // or clear the cart behind it.
    const paying = PAYMENT_WINDOWS.includes(modal);
    const canPay = !lastSale && !cartEmpty && !submitting && !modal;
    const pay = (name) => { if (canPay) setModal(name); };
    // The whole sale, paid exactly. Change is worked out in Split payment.
    const sell = (paymentMethod) => { if (canPay) completeSale({ paymentMethod, amountTendered: total, payments: null }); };

    useKeyboard({
        F2:     () => { if (!lastSale && !cartEmpty && !paying) setModal('discount'); },
        F3:     () => { if (!lastSale) searchRef.current?.focus(); },
        F4:     () => { if (!lastSale && selectedIdx !== null && !paying) setModal('quantity'); },
        // Was 'c'. A bare letter cannot be a shortcut on a till that puts
        // every letter into the search box — it would open this instead of
        // typing the first character of "cable".
        // In Split payment F6 is that window's own.
        F6:     () => { if (!lastSale && !paying) setModal('customer'); },
        F8:     () => { if (!lastSale && !paying) clearCart(); },
        // F7 and F11 were printed on the buttons but never bound to anything,
        // so the two fastest ways to take a card or transfer payment did
        // nothing at all when pressed.
        F7:     () => sell('bank_transfer'),
        F9:     () => { if (!lastSale && !cartEmpty && !paying) suspendCurrentSale(); },
        F10:    () => pay('split'),
        F11:    () => sell('card'),
        F12:    () => sell('cash'),
        Escape: () => { if (saleError) setSaleError(null); else if (lastSale) setLastSale(null); else if (showMobileMore) setShowMobileMore(false); else setModal(null); },
    }, [cart, selectedIdx, total, modal, lastSale, showMobileMore, saleError, submitting,
        // A sale is recorded straight from a key, so it must never be an older one.
        customer, cartDiscount, session, recoveredAt], { allowInInput: true });

    // Delete stays out of the search box on purpose — in there it is how you
    // fix a typo, not how you remove a line from the sale.
    useKeyboard({
        Delete: () => { if (!lastSale && !paying && selectedIdx !== null) removeItem(selectedIdx); },
    }, [cart, selectedIdx, lastSale, paying]);

    return (
        <div className="flex flex-col md:flex-row h-dvh bg-[#F9FAFB] dark:bg-gray-950 overflow-hidden select-none"
             style={{ fontFamily: 'Inter, sans-serif' }}>

            {/* ── Left/Top: Cart area ───────────────────────────────── */}
            <div className="flex flex-col flex-1 min-w-0 overflow-hidden">

                {/* ── Mobile header ──────────────────────────────── */}
                <div className="md:hidden bg-white dark:bg-gray-900 border-b border-gray-100 dark:border-gray-800 shrink-0">
                    <div className="flex items-center justify-between px-4 py-3">
                        <div className="flex items-center gap-2">
                            <span className={`w-2.5 h-2.5 rounded-full ${isOnline ? 'bg-green-500' : 'bg-orange-400'}`} />
                            <span className="text-sm font-semibold text-gray-800 dark:text-gray-100">{isOnline ? 'Online' : 'Offline'}</span>
                            <span className="text-sm text-gray-400 dark:text-gray-500">· {user.name.split(' ')[0]}</span>
                            {stuckSales.length > 0 && (
                                <button onClick={() => setModal('stuckSales')}
                                    className="ml-1 flex items-center gap-1 rounded-full bg-red-100 dark:bg-red-900/30 px-2 py-0.5 text-[11px] font-bold text-red-700 dark:text-red-400">
                                    ⚠ {stuckSales.length}
                                </button>
                            )}
                        </div>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={refreshTill}
                                disabled={refreshing}
                                className="w-10 h-10 flex items-center justify-center rounded-xl bg-gray-50 dark:bg-gray-800 text-gray-600 dark:text-gray-400 disabled:opacity-60"
                                aria-label="Refresh products and held sales"
                            >
                                <RefreshIcon spinning={refreshing} className="w-5 h-5" />
                            </button>
                            <button
                                onClick={toggleDark}
                                className="w-10 h-10 flex items-center justify-center rounded-xl bg-gray-50 dark:bg-gray-800 text-gray-600 dark:text-gray-400"
                                aria-label="Toggle dark mode"
                            >
                                {isDark ? (
                                    <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364-6.364l-.707.707M6.343 17.657l-.707.707m12.728 0l-.707-.707M6.343 6.343l-.707-.707M12 8a4 4 0 100 8 4 4 0 000-8z" />
                                    </svg>
                                ) : (
                                    <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
                                    </svg>
                                )}
                            </button>
                            <button
                                onClick={() => setShowMobileMore(true)}
                                className="w-10 h-10 flex items-center justify-center rounded-xl bg-gray-50 dark:bg-gray-800 text-gray-700 dark:text-gray-300"
                            >
                                <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 6h16M4 12h16M4 18h16" />
                                </svg>
                            </button>
                        </div>
                    </div>
                    <div className="px-4 pb-3 flex items-center gap-2">
                        {/* No autoHighlight on the phone. Its keyboard has no
                            Enter, it has Go, and Go is how the cashier puts
                            the keyboard away — see searchSelection.js for the
                            charger that got sold that way. A scan is still a
                            scan here: an exact barcode means one product and
                            cannot mean anything else. */}
                        <SearchBar
                            vendorId={vendorId}
                            onSelect={pickProduct}
                            onScan={pickProduct}
                            autoFocus={false}
                        />
                        <BarcodeScanner vendorId={vendorId} onProductFound={pickProduct} />
                    </div>
                </div>

                {/* ── Desktop header ──────────────────────────────── */}
                <div className="hidden md:flex items-center gap-2 px-4 py-3 bg-white dark:bg-gray-900 border-b border-gray-100 dark:border-gray-800 shrink-0">
                    {/* Capped rather than left to fill the bar. It was taking the
                        whole width for no benefit — a product search needs far
                        less than that — and the space is worth more spent on
                        getting held sales back in reach. */}
                    <div className="flex flex-1 max-w-md">
                        {/* The counter's till, on a real keyboard: the closest
                            match highlights itself so the loop is type →
                            Enter → quantity → Enter, with no arrow key in it
                            and no hand off the keyboard. */}
                        <SearchBar
                            ref={searchRef}
                            vendorId={vendorId}
                            onSelect={pickProduct}
                            onScan={pickProduct}
                            autoHighlight
                        />
                    </div>
                    <BarcodeScanner vendorId={vendorId} onProductFound={pickProduct} />
                    <button
                        onClick={() => setModal('suspendedSales')}
                        className={`flex items-center gap-1.5 shrink-0 rounded-xl border px-3 py-2.5 text-xs font-semibold transition-colors ${
                            pendingSales.length > 0
                                ? 'bg-orange-50 dark:bg-orange-950/40 border-orange-200 dark:border-orange-900 text-[#F97316] hover:bg-orange-100 dark:hover:bg-orange-950'
                                : 'bg-gray-50 dark:bg-gray-800 border-gray-200 dark:border-gray-700 text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-700'
                        }`}
                    >
                        <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                        Suspended
                        {pendingSales.length > 0 && (
                            <span className="min-w-4.5 h-4.5 px-1 rounded-full bg-[#F97316] text-white text-[10px] font-bold flex items-center justify-center">
                                {pendingSales.length}
                            </span>
                        )}
                    </button>
                    <button
                        type="button"
                        onClick={refreshTill}
                        disabled={refreshing}
                        title="Get the latest prices, products and held sales"
                        aria-label="Refresh products and held sales"
                        className="flex items-center gap-1.5 shrink-0 rounded-xl border px-3 py-2.5 text-xs font-semibold bg-gray-50 dark:bg-gray-800 border-gray-200 dark:border-gray-700 text-gray-500 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-60 transition-colors"
                    >
                        <RefreshIcon spinning={refreshing} className="w-4 h-4" />
                        Refresh
                    </button>
                    <span className={`text-xs px-2 py-1 rounded-full font-medium shrink-0 ${isOnline ? 'bg-green-100 text-green-700' : 'bg-orange-100 text-orange-700'}`}>
                        {isOnline ? '●' : '●'}
                    </span>
                    {stuckSales.length > 0 && (
                        <button onClick={() => setModal('stuckSales')}
                            className="flex items-center gap-1 rounded-full bg-red-100 dark:bg-red-900/30 px-2 py-1 text-xs font-bold text-red-700 dark:text-red-400 shrink-0">
                            ⚠ {stuckSales.length} stuck
                        </button>
                    )}
                    <span className="text-xs text-gray-400 dark:text-gray-500 truncate max-w-25">{user.name}</span>
                    <div className="ml-auto flex items-center gap-4">
                        <TopMenu setModal={setModal} panelUrl={CONFIG.panelUrl} pendingProcurementsCount={pendingProcurementsCount} />
                        <div className="w-px h-4 bg-gray-200 dark:bg-gray-700 mx-1"></div>
                        <button
                            onClick={toggleDark}
                            className="w-7 h-7 flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800 text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300 shrink-0 transition-colors"
                            aria-label="Toggle dark mode"
                        >
                            {isDark ? '☀' : '☾'}
                        </button>
                        <button onClick={onLogout} className="flex items-center gap-1.5 text-xs font-medium text-red-500 hover:text-red-600 shrink-0">
                            <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" /></svg>
                            Logout
                        </button>
                    </div>
                </div>

                {/* Customer badge */}
                {customer && (
                    <div className="flex items-center gap-2 px-4 py-2 bg-blue-50 dark:bg-blue-950 border-b border-blue-100 dark:border-blue-900 shrink-0">
                        <span className="text-xs text-blue-600 dark:text-blue-400 font-medium">👤 {customer.name}</span>
                        {customer.phone && <span className="text-xs text-blue-400 dark:text-blue-500">{customer.phone}</span>}
                        <button onClick={() => setCustomer(null)} className="ml-auto text-xs text-blue-400 dark:text-blue-500 hover:text-red-500">✕</button>
                    </div>
                )}

                {/* Products arrive after sign-in now, not before it. Selling
                    goes on meanwhile: search and scan ask the server about
                    anything the device does not have yet. */}
                {catalogueLoading && (
                    <div role="status" className="flex items-center gap-2 px-4 md:px-6 py-1.5 bg-green-50 dark:bg-green-950/40 border-b border-green-100 dark:border-green-900 text-[11px] text-[#068B03] dark:text-green-400 shrink-0">
                        <svg className="w-3.5 h-3.5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                        </svg>
                        Updating products… you can keep selling — search and scan still work.
                    </div>
                )}

                {/* What the refresh button just did. */}
                {refreshNote && (
                    <div role="status" className="px-4 md:px-6 py-1.5 bg-gray-50 dark:bg-gray-900 border-b border-gray-100 dark:border-gray-800 text-[11px] text-gray-600 dark:text-gray-300 shrink-0">
                        {refreshNote}
                    </div>
                )}

                {/* A backdated sale is surprising unless it says so. It will not
                    appear in today's takings, which is the point: the goods
                    left on the day named here. */}
                {recoveredAt && !cartEmpty && (
                    <div className="px-4 md:px-6 py-2 bg-amber-50 dark:bg-amber-950/40 border-b border-amber-200 dark:border-amber-900 text-xs text-amber-800 dark:text-amber-200 shrink-0">
                        <span className="font-bold">Correcting a stuck sale</span> from{' '}
                        {formatShopDate(recoveredAt, 'en-NG', { day: 'numeric', month: 'short' })}. It will be recorded on that day.
                        Clear the cart to put it back on the stuck list.
                    </div>
                )}

                {/* A newer till is on the server. Never reloaded for the
                    cashier: they choose the moment, and not mid-sale. */}
                {updateReady && (
                    <div role="status" className="flex items-center gap-2 px-4 md:px-6 py-1.5 bg-blue-50 dark:bg-blue-950/40 border-b border-blue-100 dark:border-blue-900 text-[11px] text-blue-700 dark:text-blue-300 shrink-0">
                        <span>A new version of the till is ready. It loads by itself at the next sign-in.</span>
                        {cartEmpty && (
                            <button type="button" onClick={() => window.location.reload()} className="ml-auto font-semibold underline">
                                Load it now
                            </button>
                        )}
                    </div>
                )}

                {/* Retail | Wholesale for the whole cart */}
                <div className="flex items-center gap-2 px-4 md:px-6 py-1.5 bg-white dark:bg-gray-900 border-b border-gray-100 dark:border-gray-800 shrink-0">
                    <span className="text-[11px] text-gray-400 dark:text-gray-500 uppercase tracking-wide">Prices</span>
                    <div role="group" aria-label="Price type for this sale" className="inline-flex rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden">
                        {['retail', 'wholesale'].map((type) => (
                            <button
                                key={type}
                                type="button"
                                onClick={() => setPriceMode(type)}
                                aria-pressed={priceMode === type}
                                className={`px-3 py-1 text-xs font-semibold capitalize ${
                                    priceMode === type
                                        ? 'bg-[#068B03] text-white'
                                        : 'text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800'
                                }`}
                            >
                                {type}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Cart */}
                <div className="flex-1 overflow-y-auto bg-white dark:bg-gray-900">
                    <Cart
                        items={cart}
                        selectedIdx={selectedIdx}
                        onSelect={handleCartSelect}
                        onQtyChange={updateQty}
                        onRemove={removeItem}
                        onPriceEdit={(idx) => { if (!ALLOW_PRICE_CHANGE) return; setSelectedIdx(idx); setModal('price'); }}
                        onUnitChange={changeLineUnit}
                        onPriceTypeChange={changeLinePriceType}
                        onSetDefaultUnit={setDefaultUnit}
                        allowPriceChange={ALLOW_PRICE_CHANGE}
                        reveal={reveal}
                        // A typed quantity ends with the caret back in the scan
                        // box, so the next scan just goes. After the field has
                        // gone, which is why it waits a tick.
                        onQtyEditDone={() => setTimeout(() => searchRef.current?.focus(), 0)}
                    />
                </div>

                {/* ── DESKTOP totals footer ─────────────────────────── */}
                <div className="hidden md:flex flex-col bg-white dark:bg-gray-900 border-t-2 border-gray-100 dark:border-gray-800 px-6 py-4 shrink-0">
                    {belowCostCount > 0 && (
                        <p role="alert" className="mb-2 rounded-lg bg-red-600 px-3 py-1.5 text-sm font-bold text-white">
                            ⚠ {belowCostCount === 1 ? '1 item sells' : `${belowCostCount} items sell`} at or below cost. Check the unit and price before taking payment.
                        </p>
                    )}
                    {/* Subtotal left, amount right, and between them how many
                        products and items — muted, no currency, no bold, so it
                        is never read as an amount. */}
                    <div className="grid grid-cols-[auto_1fr_auto] items-baseline gap-3 text-sm text-gray-500 dark:text-gray-400 mb-1">
                        <span>Subtotal</span>
                        <span className="text-center text-xs text-gray-400 dark:text-gray-500">{cartCountsText}</span>
                        <span className="font-mono tabular-nums">{fmt(subtotal)}</span>
                    </div>
                    {discountAmount > 0 && (
                        <div className="flex justify-between text-sm text-[#F97316] mb-1">
                            <span>Discount</span><span className="font-mono tabular-nums">− {fmt(discountAmount)}</span>
                        </div>
                    )}
                    {VAT_ENABLED && (
                        <div className="flex justify-between text-sm text-gray-500 dark:text-gray-400 mb-3">
                            <span>VAT ({VAT_RATE}%)</span><span className="font-mono tabular-nums">{fmt(vatAmount)}</span>
                        </div>
                    )}
                    <div className="flex justify-between items-baseline pt-2 border-t border-gray-50 dark:border-gray-800">
                        <span className="text-xl font-bold text-gray-700 dark:text-gray-300" style={{ fontFamily: 'Montserrat, sans-serif' }}>TOTAL</span>
                        <span className="text-4xl font-extrabold text-gray-900 dark:text-gray-100 font-mono tabular-nums tracking-tight">
                            {fmt(total)}
                        </span>
                    </div>
                </div>


                {/* ── MOBILE bottom bar ─────────────────────────────── */}
                <div className="md:hidden bg-white dark:bg-gray-900 border-t border-gray-100 dark:border-gray-800 shrink-0">

                    {/* Icon action buttons */}
                    <div className="flex justify-around px-2 pt-3 pb-2">
                        <button
                            onClick={() => setModal('customer')}
                            className="flex flex-col items-center gap-1 active:scale-95 transition-all"
                        >
                            <span className={`w-11 h-11 rounded-full flex items-center justify-center ${customer ? 'bg-green-100 dark:bg-green-900' : 'bg-gray-100 dark:bg-gray-800'}`}>
                                <svg className={`w-5 h-5 ${customer ? 'text-green-600 dark:text-green-400' : 'text-gray-700 dark:text-gray-400'}`} fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                </svg>
                            </span>
                            <span className={`text-[11px] font-medium ${customer ? 'text-green-600 dark:text-green-400' : 'text-gray-600 dark:text-gray-400'}`}>Customer</span>
                        </button>

                        <button
                            onClick={() => !cartEmpty && suspendCurrentSale()}
                            disabled={cartEmpty}
                            className="relative flex flex-col items-center gap-1 active:scale-95 transition-all disabled:opacity-40"
                        >
                            <span className="w-11 h-11 rounded-full bg-gray-100 dark:bg-gray-800 flex items-center justify-center">
                                <svg className="w-5 h-5 text-gray-700 dark:text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M10 9v6m4-6v6m7-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                {pendingSales.length > 0 && (
                                    <span className="absolute top-0 right-1 w-4 h-4 rounded-full bg-[#F97316] text-white text-[9px] font-bold flex items-center justify-center">
                                        {pendingSales.length}
                                    </span>
                                )}
                            </span>
                            <span className="text-[11px] font-medium text-gray-600 dark:text-gray-400">Suspend</span>
                        </button>

                        <button
                            onClick={() => !cartEmpty && clearCart()}
                            disabled={cartEmpty}
                            className="flex flex-col items-center gap-1 active:scale-95 transition-all disabled:opacity-40"
                        >
                            <span className="w-11 h-11 rounded-full bg-orange-50 dark:bg-orange-950 flex items-center justify-center">
                                <svg className="w-5 h-5 text-[#F97316]" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                            </span>
                            <span className="text-[11px] font-medium text-[#F97316]">Void</span>
                        </button>
                    </div>

                    {belowCostCount > 0 && (
                        <p role="alert" className="mx-3 mb-2 rounded-lg bg-red-600 px-3 py-1.5 text-xs font-bold text-white">
                            ⚠ {belowCostCount === 1 ? '1 item sells' : `${belowCostCount} items sell`} at or below cost. Check the unit and price before taking payment.
                        </p>
                    )}

                    {/* Totals + payment */}
                    <div className="flex items-center gap-3 px-3 pb-4">
                        <div className="flex-1 min-w-0">
                            {cartCountsText && (
                                <p className="text-[11px] text-gray-400 dark:text-gray-500">{cartCountsText}</p>
                            )}
                            <div className="flex justify-between text-xs text-gray-400 dark:text-gray-500">
                                <span>Subtotal</span><span>{fmt(subtotal)}</span>
                            </div>
                            {discountAmount > 0 && (
                                <div className="flex justify-between text-xs text-[#F97316] mt-0.5">
                                    <span>Discount</span><span>−{fmt(discountAmount)}</span>
                                </div>
                            )}
                            {VAT_ENABLED && (
                                <div className="flex justify-between text-xs text-gray-400 dark:text-gray-500 mt-0.5">
                                    <span>VAT {VAT_RATE}%</span><span>{fmt(vatAmount)}</span>
                                </div>
                            )}
                            <div className="text-[26px] font-extrabold text-gray-900 dark:text-gray-100 leading-tight mt-1"
                                style={{ fontFamily: 'Montserrat, sans-serif' }}>
                                {fmt(total)}
                            </div>
                        </div>
                        <div className="w-1/2 flex flex-col gap-1.5 shrink-0">
                            <div className="flex gap-1.5 h-10">
                                {[['cash', 'Cash'], ['card', 'POS'], ['bank_transfer', 'Transfer']].map(([method, label]) => (
                                    <button key={method} onClick={() => sell(method)} disabled={cartEmpty || submitting}
                                        className="flex-1 basis-0 min-w-0 rounded-xl bg-white border border-gray-200 text-gray-700 text-[11px] font-bold active:scale-95 transition-all disabled:opacity-40 shadow-sm">
                                        {label}
                                    </button>
                                ))}
                            </div>
                            <div className="flex gap-1.5 h-11">
                                <button onClick={() => pay('split')} disabled={cartEmpty || submitting}
                                    className="flex-1 basis-0 min-w-0 rounded-xl bg-[#068B03] text-white text-xs font-bold leading-tight active:scale-95 transition-all disabled:opacity-40 shadow-sm">
                                    Split payment
                                </button>
                                {ALLOW_DEBT && (
                                    <button onClick={() => pay('recordDebt')} disabled={cartEmpty || submitting}
                                        className="flex-1 basis-0 min-w-0 rounded-xl bg-red-600 text-white text-xs font-bold leading-tight active:scale-95 transition-all disabled:opacity-40 shadow-sm">
                                        Record debt
                                    </button>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {/* ── Right: Action grid (desktop only) ────────────────── */}
            <div className="hidden md:block h-full">
                <ActionGrid
                    cartEmpty={cartEmpty}
                    noSelection={selectedIdx === null}
                    onDeleteItem={() => selectedIdx !== null && removeItem(selectedIdx)}
                    onSearch={() => searchRef.current?.focus()}
                    onChangeQty={() => selectedIdx !== null && setModal('quantity')}
                    onNewSale={clearCart}
                    onDiscount={() => setModal('discount')}
                    onCustomer={() => setModal('customer')}
                    onQuickCash={() => sell('cash')}
                    onQuickPOS={() => sell('card')}
                    onQuickTransfer={() => sell('bank_transfer')}
                    onSuspend={suspendCurrentSale}
                    onSplit={() => pay('split')}
                    onDebt={() => pay('recordDebt')}
                    allowDebt={ALLOW_DEBT}
                    onVoid={clearCart}
                    onZReport={() => setModal('zreport')}
                    onCashUp={() => setModal('cashup')}
                    onExpense={() => setModal('expense')}
                    onSubmitCash={() => setModal('submitCash')}
                    pendingSales={pendingSales}
                    onViewPending={() => setModal('suspendedSales')}
                    pendingError={pendingError}
                    onReturn={() => setModal('return')}
                    onPickings={() => setModal('pickings')}
                    subtotal={subtotal}
                    discountAmount={discountAmount}
                    vatAmount={vatAmount}
                    total={total}
                    VAT_ENABLED={VAT_ENABLED}
                    VAT_RATE={VAT_RATE}
                />
            </div>

            {/* ── Mobile "More" slide-up sheet ──────────────────────── */}
            {showMobileMore && (
                <div className="fixed inset-0 z-50 md:hidden flex flex-col justify-end">
                    <div
                        className="absolute inset-0 bg-black/40"
                        onClick={() => setShowMobileMore(false)}
                    />
                    <div className="relative bg-white dark:bg-gray-900 rounded-t-2xl px-4 pt-4 pb-8 shadow-2xl">
                        <div className="w-10 h-1 bg-gray-300 dark:bg-gray-700 rounded-full mx-auto mb-4" />
                        <p className="text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase tracking-widest mb-4">Menu</p>

                        <div className="grid grid-cols-3 gap-2 mb-4">
                            <SheetBtn
                                label="Discount"
                                disabled={cartEmpty}
                                onClick={() => { setModal('discount'); setShowMobileMore(false); }}
                                color="orange"
                            />
                            <SheetBtn
                                label="Return"
                                onClick={() => { setModal('return'); setShowMobileMore(false); }}
                                color="blue"
                            />
                            <SheetBtn
                                label="Z-Report"
                                onClick={() => { setModal('zreport'); setShowMobileMore(false); }}
                            />
                            <SheetBtn
                                label="My Sales"
                                onClick={() => { setModal('salesHistory'); setShowMobileMore(false); }}
                                color="green"
                            />
                            <SheetBtn
                                label="Pickings"
                                onClick={() => { setModal('pickings'); setShowMobileMore(false); }}
                                color="orange"
                            />
                            <SheetBtn
                                label="Expense"
                                onClick={() => { setModal('expense'); setShowMobileMore(false); }}
                                color="orange"
                            />
                            <SheetBtn
                                label={pendingProcurementsCount > 0 ? `Receive Stock (${pendingProcurementsCount})` : 'Receive Stock'}
                                onClick={() => { setModal('procurements'); setShowMobileMore(false); }}
                                color={pendingProcurementsCount > 0 ? 'orange' : 'gray'}
                            />
                            <SheetBtn
                                label="Debt Repayment"
                                onClick={() => { setModal('debtRepayment'); setShowMobileMore(false); }}
                                color="green"
                            />
                            <SheetBtn
                                label="Submit Cash"
                                onClick={() => { setModal('submitCash'); setShowMobileMore(false); }}
                                color="green"
                            />
                            <SheetBtn
                                label={pendingSales.length > 0 ? `Suspended (${pendingSales.length})` : 'Suspended'}
                                onClick={() => { setModal('suspendedSales'); setShowMobileMore(false); }}
                                color={pendingSales.length > 0 ? 'orange' : 'gray'}
                            />
                            {shift && (
                                <SheetBtn
                                    label="End of Day"
                                    onClick={() => { setModal('cashup'); setShowMobileMore(false); }}
                                    color="red"
                                />
                            )}
                        </div>

                        {pendingError && (
                            <div className="mb-3 px-3 py-2 rounded-lg bg-red-50 border border-red-200 text-xs font-semibold text-red-600">
                                {pendingError}
                            </div>
                        )}

                        <div className="border-t border-gray-100 dark:border-gray-800 pt-3 space-y-0">
                            {CONFIG.panelUrl && (
                                <a href={CONFIG.panelUrl}
                                    className="flex items-center gap-3 py-3 text-sm text-gray-600 dark:text-gray-400 hover:text-[#068B03] border-b border-gray-50 dark:border-gray-800">
                                    <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
                                    </svg>
                                    Back to Dashboard
                                </a>
                            )}
                            <button
                                onClick={onLogout}
                                className="flex items-center gap-3 py-3 text-sm text-red-500 w-full"
                            >
                                <svg className="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                                </svg>
                                Logout
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* ── Modals ────────────────────────────────────────────── */}
            {modal === 'split' && (
                <SplitPaymentModal total={total} cart={cart} vendorId={vendorId} customer={customer} allowDebt={ALLOW_DEBT}
                    onComplete={completeSale} onClose={() => setModal(null)} />
            )}
            {modal === 'recordDebt' && (
                <RecordDebtModal total={total} cart={cart} vendorId={vendorId} customer={customer}
                    onComplete={completeSale} onClose={() => setModal(null)} />
            )}
            {modal === 'customer' && (
                <CustomerPicker
                    vendorId={vendorId}
                    current={customer}
                    onSelect={(c) => { setCustomer(c); setModal(null); }}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'discount' && (
                <DiscountModal
                    vendorId={vendorId}
                    checkoutId={checkoutRef.current.forAttempt()}
                    subtotal={subtotal}
                    floorTotal={cartFloor}
                    current={cartDiscount}
                    onApply={(d) => { setCartDiscount(d); setModal(null); }}
                    onClose={() => setModal(null)}
                />
            )}
            {/* Correcting a line that is already in the sale: the number
                replaces what is there, and 0 takes the line out. */}
            {modal === 'quantity' && selectedIdx !== null && (
                <QuantityModal
                    item={cart[selectedIdx]}
                    max={roomFor(cart, cart[selectedIdx], selectedIdx)}
                    onConfirm={(qty) => { updateQty(selectedIdx, qty); setModal(null); }}
                    onClose={() => setModal(null)}
                    onNegotiate={ALLOW_PRICE_CHANGE ? () => setModal('price') : undefined}
                />
            )}
            {/* Saying how many of a just-picked product to put in the sale:
                the number is added, and Escape adds nothing at all. */}
            {modal === 'addQuantity' && pendingProduct && (
                <QuantityModal
                    item={{ ...pendingProduct, qty: 1 }}
                    max={roomFor(cart, pendingProduct)}
                    title="Add to Sale"
                    hint="Type the quantity and press Enter · Esc cancels"
                    onConfirm={confirmPending}
                    onClose={cancelPending}
                    onNegotiate={ALLOW_PRICE_CHANGE ? negotiatePending : undefined}
                />
            )}
            {modal === 'price' && ALLOW_PRICE_CHANGE && selectedIdx !== null && (
                <PriceModal
                    item={cart[selectedIdx]}
                    onConfirm={(price) => { updatePrice(selectedIdx, price); setModal(null); }}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'return' && (
                <ReturnModal
                    vendorId={vendorId}
                    cashierId={user.id}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'expense' && (
                <ExpenseModal
                    vendorId={vendorId}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'debtRepayment' && (
                <DebtRepaymentModal
                    vendorId={vendorId}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'cashup' && shift && (
                <CashUpModal
                    shift={shift}
                    onClose={() => setModal(null)}
                    onComplete={async ({ countedCash, countedTerminal, notes, expectation }) => {
                        const closed = await closeShift(shift.id, {
                            countedCash, countedTerminal, notes, expectation,
                        });

                        setModal(null);
                        // Nudged rather than waited on: the day is finished on
                        // this device whether or not the server hears about it
                        // now, and the queue will keep trying.
                        syncNow().catch(() => {});
                        onShiftClosed?.(closed);
                    }}
                />
            )}
            {modal === 'zreport' && (
                <ZReportModal
                    session={session}
                    onClose={() => setModal(null)}
                />
            )}
            {lastSale && (
                <ReceiptModal
                    sale={lastSale}
                    isReprint={isReprintView}
                    onNewSale={() => {
                        setLastSale(null);
                        setIsReprintView(false);
                        setTimeout(() => searchRef.current?.focus(), 50);
                    }}
                />
            )}
            {modal === 'submitCash' && (
                <CashSubmitModal
                    vendorId={vendorId}
                    isOnline={isOnline}
                    onClose={() => setModal(null)}
                />
            )}

            {modal === 'pickings' && (
                <PickingsModal
                    vendorId={vendorId}
                    isOnline={isOnline}
                    cart={cart}
                    onReleased={clearCart}
                    onClose={() => setModal(null)}
                />
            )}

            {modal === 'procurements' && (
                <ProcurementsModal
                    vendorId={vendorId}
                    isOpen={true}
                    onClose={() => setModal(null)}
                />
            )}

            {modal === 'salesHistory' && (
                <SalesHistoryModal
                    vendorId={vendorId}
                    cashierId={user.id}
                    onClose={() => setModal(null)}
                    onReprint={(sale) => {
                        setModal(null);
                        setIsReprintView(true);
                        setLastSale(sale);
                    }}
                    cartEmpty={cartEmpty}
                    onReturnToCart={returnRefusedToCart}
                    // Shown only to those allowed it; the endpoint checks again.
                    onOpenFullHistory={vendorSettings.can?.view_sales_history === true
                        ? () => setModal('fullSalesHistory')
                        : null}
                />
            )}
            {modal === 'fullSalesHistory' && (
                <SalesHistoryScreen
                    vendorId={vendorId}
                    cashierId={user.id}
                    onBack={() => setModal('salesHistory')}
                    onClose={() => setModal(null)}
                    onReprint={(sale) => {
                        setModal(null);
                        setIsReprintView(true);
                        setLastSale(sale);
                    }}
                />
            )}
            {modal === 'suspendedSales' && (
                <SuspendedSalesModal
                    sales={pendingSales}
                    cartEmpty={cartEmpty}
                    error={pendingError}
                    onResume={async (sale) => { await resumePendingSale(sale); setModal(null); }}
                    onDiscard={clearPendingSale}
                    onClose={() => setModal(null)}
                />
            )}

            {modal === 'stuckSales' && (
                <StuckSalesModal
                    sales={stuckSales}
                    cashierId={user.id}
                    cartEmpty={cartEmpty}
                    onClose={() => setModal(null)}
                    onRetried={() => syncNow()}
                    // Gated on an empty cart for the same reason resuming a held
                    // sale is: loading one sale over another would lose whatever
                    // is on screen, and a cashier mid-sale would never get it back.
                    onReturnToCart={returnRefusedToCart}
                />
            )}
            {/* A slow connection used to leave the screen looking untouched, so
                a cashier pressed the payment button again — and again — and rang
                up the same goods several times. This says the till has the sale
                and covers the screen while it lands, so there is nothing left to
                press. It clears itself when the receipt appears or the sale is
                refused. */}
            {submitting && (
                <div className="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4">
                    <div className="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm p-6 text-center">
                        <div className="w-14 h-14 rounded-full bg-green-100 dark:bg-green-900/30 flex items-center justify-center mx-auto mb-3">
                            <svg className="w-7 h-7 text-[#068B03] animate-spin" fill="none" viewBox="0 0 24 24">
                                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                            </svg>
                        </div>
                        <p className="text-sm font-bold text-gray-800 dark:text-gray-100 mb-1">Recording this sale…</p>
                        <p className="text-sm text-gray-500 dark:text-gray-400">
                            It has been captured. Please don't press again — the receipt will show as soon as it lands.
                        </p>
                    </div>
                </div>
            )}
            {saleError && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm p-4">
                    <div className="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-sm p-6 text-center">
                        <div className="w-14 h-14 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center mx-auto mb-3">
                            <svg className="w-7 h-7 text-red-600 dark:text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v3.75m-9.303 3.376C1.83 17.933 2.914 20 4.673 20h14.654c1.76 0 2.842-2.067 1.976-3.874L13.976 4.126c-.881-1.833-3.07-1.833-3.952 0L2.697 16.126z" />
                            </svg>
                        </div>
                        <p className="text-sm font-bold text-gray-800 dark:text-gray-100 mb-1">Sale not completed</p>
                        <p className="text-sm text-gray-500 dark:text-gray-400 mb-5">{saleError}</p>
                        <button
                            onClick={() => setSaleError(null)}
                            className="w-full py-3 rounded-xl bg-[#068B03] text-white text-sm font-bold hover:bg-[#057002]"
                        >
                            OK, let me fix it
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
