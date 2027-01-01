/**
 * The 80mm thermal receipt, built in the browser.
 *
 * This is a port of resources/views/pos/receipt.blade.php. The server renders
 * that document for a sale that has an id; offline a sale has no id, and until
 * now the till fell back to printing the React modal instead — a screen layout
 * on thermal paper. Proportional font, grey text, dashed rules, truncated item
 * names and a `position: fixed` block that could not paginate. Customers got a
 * visibly worse receipt for no reason other than the connection.
 *
 * So the same document is built here from what the till already knows. The
 * stylesheet below is the blade template's, kept deliberately identical: when
 * one is tuned the other must be tuned with it, or the two paths drift apart
 * and the offline receipt quietly degrades again.
 *
 * The QR is drawn here too, from the token the till minted for the sale (see
 * lib/publicToken). It addresses the customer's online copy, which does not
 * exist until the sale syncs — so an offline receipt prints a code that opens a
 * "available shortly" page at first and the real receipt afterwards.
 *
 * Targets the Xprinter 80mm class of head: 72mm of printable width at 203dpi,
 * 1-bit, no grey.
 */

import qrcode from 'qrcode-generator';
import { formatQty, hasHalf } from './halves';
// Poppins, shipped with the app rather than fetched from Google: a till prints
// offline too, and a font that only loads with a connection would make the
// offline receipt look different from the online one. Built into /build/,
// which the service worker keeps, so it is on the device after the first load.
import { owedOn } from './payment';
import { formatInShopTime, formatShopDate, formatShopTime, serverNow } from './clock';
import poppins500 from '../../../fonts/poppins/poppins-500.woff2?url';
import poppins600 from '../../../fonts/poppins/poppins-600.woff2?url';
import poppins700 from '../../../fonts/poppins/poppins-700.woff2?url';

const ALIGNMENTS = { left: 'al-left', center: 'al-center', right: 'al-right' };

// Outside a real build (the test runner) the Laravel plugin leaves the asset
// base unset and the URL comes back as "undefined/resources/…"; a build gives
// "/build/assets/…". Dropping the stray prefix keeps both well-formed.
const fontUrl = (url) => String(url).replace(/^undefined/, '');

const POPPINS_FACES = [[500, poppins500], [600, poppins600], [700, poppins700]]
    .map(([weight, url]) => `@font-face { font-family: "Poppins"; font-style: normal; font-weight: ${weight}; font-display: block; src: url("${fontUrl(url)}") format("woff2"); }`)
    .join('\n    ');

/** 1-bit head, no grey: everything is bold black on white. See the notes inline. */
export const THERMAL_CSS = `
    ${POPPINS_FACES}

    /* 80mm roll, printed edge to edge.
       No top margin: thermal paper is consumed top-down and the printer
       already feeds a leading strip of its own, so a page margin there is
       blank paper on every single receipt. Sides keep enough to stay off the
       edge, and the bottom keeps room for the tear. */
    @page { size: 80mm auto; margin: 0 3mm 4mm; }

    * { box-sizing: border-box; }

    html, body {
        margin: 0;
        padding: 0;
        background: #fff;
        color: #000;
    }

    body {
        /* Poppins: a clean modern sans. Columns are laid out with flex rows,
           not padded spaces, so a proportional face keeps them in line, and
           tabular figures keep the money column's digits the same width. */
        font-family: "Poppins", "Segoe UI", Arial, sans-serif;
        font-variant-numeric: tabular-nums;
        font-size: 13px;
        line-height: 1.4;
        width: 72mm;          /* 80mm paper minus the printer's own margins */
        margin: 0 auto;

        /* Everything is bold on purpose. A thermal head burns dots: it has no
           grey, so the driver halftones anti-aliased edges and thin strokes come
           out banded and broken — which is what a light Courier at 11px does on
           real paper. SemiBold gives every stroke enough width to survive that
           while staying crisp; headings and totals step up to Bold. */
        font-weight: 600;

        /* Stops the browser lightening anything on its way to the driver, which
           would hand it more grey to halftone. */
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    .al-left   { text-align: left; }
    .al-center { text-align: center; }
    .al-right  { text-align: right; }

    .store-name {
        font-size: 19px;
        font-weight: bold;
        letter-spacing: 1px;
        margin: 0 0 1mm;
        text-transform: uppercase;
        line-height: 1.15;
    }
    .header-line { margin: 0; font-size: 12px; }

    /* Smaller than the vendor name but larger than an address line: it is the
       second thing a customer looks for, not a footnote. */
    .store-branch {
        margin: 0 0 1mm;
        font-size: 14px;
        font-weight: bold;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }

    .logo { max-width: 40mm; max-height: 18mm; margin: 0 auto 4px; display: block; }

    /* Solid black hairline, never a grey or a dashed one. A thermal head is
       1-bit: any grey is dithered into a speckled line, and dashes at 203dpi
       come out chewed. Weight is varied with thickness instead of colour. */
    hr {
        border: 0;
        border-top: 1px solid #000;
        margin: 2mm 0;
    }

    /* Label/value rows — the label is allowed to wrap, the value never is. */
    .row {
        display: flex;
        justify-content: space-between;
        gap: 4mm;
        font-size: 12px;
        padding: .3mm 0;
    }
    .row .v { white-space: nowrap; text-align: right; }

    /* One item = a full-width name, then its money on the line below. Three
       columns across 72mm leave the amount about 20mm, which is fine for
       44,000.00 and breaks 1,122,300.00 across two lines. */
    .items { margin: 1mm 0; }
    .item { margin-bottom: 1.6mm; }
    .item-name { word-break: break-word; font-size: 13px; }
    .item-line {
        display: flex;
        justify-content: space-between;
        gap: 4mm;
        font-size: 12px;
    }
    .item-qty { color: #000; }
    .item-amt { white-space: nowrap; font-weight: bold; }

    .totals .row { font-size: 12px; }
    .grand {
        font-size: 17px;
        font-weight: bold;
        border-top: 2px solid #000;
        border-bottom: 2px solid #000;
        padding: 1.2mm 0;
        margin-top: 1.5mm;
    }

    .footer { margin-top: 2.5mm; font-size: 12px; white-space: pre-line; line-height: 1.4; }

    /* The code's size is set on the svg element itself, in whole printer dots (see
       qrSvg), so no rule here can scale it off the dot grid. */
    .qr-block { margin-top: 3mm; }
    .qr { margin: 0 auto 2px; }
    .qr svg { display: block; margin: 0 auto; }
    .qr-caption { margin: .5mm 0 0; font-size: 11px; }
    .feed { height: 0; }

    /* On screen (a preview, or a phone) give it a paper-like frame; when
       printing that framing must disappear. */
    @media screen {
        body { padding: 8mm 4mm; box-shadow: 0 0 0 1px #e5e5e5; margin: 12px auto; }
    }
`;

/**
 * Everything written into the document goes through this.
 *
 * A product name is cashier-typed and a footer is vendor-typed; either can
 * contain a `<`. The receipt is assembled as a string and handed to
 * document.write, so an unescaped one stops being text and starts being markup.
 */
export function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

/**
 * Money, printed the way the server prints it.
 *
 * Note there is no currency symbol: the on-screen modal uses fmt() and shows
 * "₦", but the paper does not. A thermal font may have no glyph for ₦ and
 * prints a replacement box in the middle of every figure, so the server
 * template has always used a bare number_format here. This matches it.
 */
export function money(amount) {
    return Number(amount ?? 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

/** "7.50" -> "7.5", "7.00" -> "7" — mirrors the blade's rtrim pair. */
function trimRate(rate) {
    const fixed = Number(rate ?? 0).toFixed(2);

    return fixed.includes('.') ? fixed.replace(/\.?0+$/, '') : fixed;
}

const alignClass = (value) => ALIGNMENTS[value] ?? 'al-center';

const titleCase = (value) =>
    String(value ?? '')
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (c) => c.toUpperCase());

/** One label/value line. */
function row(label, value) {
    return `<div class="row"><span>${escapeHtml(label)}</span><span class="v">${escapeHtml(value)}</span></div>`;
}

/** Wraps a body in the standalone document the print frame expects. */
function wrap(title, body) {
    return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${escapeHtml(title)}</title>
<style>${THERMAL_CSS}</style>
</head>
<body>
${body}
</body>
</html>`;
}

/**
 * The store block at the top of any document this till prints.
 *
 * The branch's own address and phone win over the vendor's, for the same reason
 * they do server-side: sending somebody to head office for a product they
 * bought across town is worse than printing nothing.
 */
function header(config) {
    const settings  = config.receipt ?? {};
    const store     = config.store ?? {};
    const showStore = Boolean(store.show && store.name);

    const address = showStore && store.address ? store.address : settings.header_address;
    const phone   = showStore && store.phone   ? store.phone   : settings.header_phone;

    const lines = [];

    // onerror removes it rather than leaving a broken-image icon burnt onto the
    // paper. Offline the logo is only there if the service worker already
    // cached it, and a receipt is not worth failing over a picture.
    if (settings.show_logo && settings.logo_url) {
        lines.push(`<img src="${escapeHtml(settings.logo_url)}" alt="" class="logo" onerror="this.remove()">`);
    }

    const name = String(settings.header_name ?? '').trim() || config.vendor_name || 'Receipt';
    lines.push(`<p class="store-name">${escapeHtml(name)}</p>`);

    if (showStore) {
        lines.push(`<p class="store-branch">${escapeHtml(store.name)}</p>`);
    }

    for (const line of [settings.header_tagline, address, phone, settings.header_extra]) {
        if (String(line ?? '').trim() !== '') {
            lines.push(`<p class="header-line">${escapeHtml(line)}</p>`);
        }
    }

    return `<div class="${alignClass(settings.header_alignment)}">\n${lines.join('\n')}\n</div>`;
}

// 203dpi head: one dot is 1/8 mm, and 72mm of paper is 576 dots.
const DOT_MM = 0.125;
// Quiet zone, in modules. The spec asks for 4; scanners lean on it on thermal
// paper, where the white around the code is only as good as the roll.
const QUIET = 4;
// About 24mm across.
const TARGET_DOTS = 192;

/**
 * A QR code as inline SVG, sized for a thermal head.
 *
 * Vector, so it needs no image to load and nothing from the network — it works
 * offline because it is drawn from the bundle. Error correction M, pure black
 * on white, and crisp edges so nothing is anti-aliased into grey that a 1-bit
 * head would dither.
 *
 * Each module is an exact whole number of printer dots. At a fractional size
 * the head rounds module edges unevenly, so some modules print a dot wider than
 * others and the finder patterns lose their proportions; that is what stops a
 * phone reading a small thermal code.
 */
export function qrSvg(text) {
    const qr = qrcode(0, 'M');
    qr.addData(text, 'Byte');
    qr.make();

    const count = qr.getModuleCount();
    const total = count + QUIET * 2;
    const dots  = Math.max(3, Math.floor(TARGET_DOTS / total));
    const size  = (total * dots * DOT_MM).toFixed(3).replace(/\.?0+$/, '');

    // One horizontal run per stretch of dark modules, in a single path.
    let path = '';

    for (let row = 0; row < count; row++) {
        let col = 0;

        while (col < count) {
            if (! qr.isDark(row, col)) { col++; continue; }

            const start = col;
            while (col < count && qr.isDark(row, col)) col++;

            path += `M${start + QUIET} ${row + QUIET}h${col - start}v1h-${col - start}z`;
        }
    }

    return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${total} ${total}" width="${size}mm" height="${size}mm" shape-rendering="crispEdges" role="img" aria-label="QR code for your digital receipt">`
        + `<rect width="${total}" height="${total}" fill="#fff"/>`
        + `<path d="${path}" fill="#000"/></svg>`;
}

/** The customer's copy of a sale, or null if the till cannot address one. */
export function receiptUrl(sale, config = {}) {
    const template = config.receipt_url_template;

    if (! template || ! /^[A-Za-z0-9]{16}$/.test(String(sale.public_token ?? ''))) {
        return null;
    }

    return String(template).replace('{token}', sale.public_token);
}

/**
 * The QR block, or nothing.
 *
 * Nothing — never an error — when the vendor has switched it off, the sale has
 * no token (rung before tokens were minted on the till), or this device has not
 * yet been told the receipt address. A receipt without a QR is still a receipt.
 */
function qrBlock(sale, config) {
    const settings = config.receipt ?? {};
    const url      = settings.show_qr === false ? null : receiptUrl(sale, config);

    if (! url) return '';

    try {
        const caption = String(settings.qr_caption ?? '').trim() || 'Scan for your receipt';

        return `<hr>
<div class="al-center qr-block">
<div class="qr">${qrSvg(url)}</div>
<p class="qr-caption">${escapeHtml(caption)}</p>
</div>`;
    } catch (error) {
        console.warn('Receipt QR could not be drawn — printing without it.', error);

        return '';
    }
}

/** Blank lines so the cut lands clear of the text. */
function feed(config) {
    const count = Number((config.receipt ?? {}).feed_lines ?? 2);

    return '<p class="feed">&nbsp;</p>\n'.repeat(Number.isFinite(count) && count > 0 ? count : 0);
}

/**
 * A completed sale as an 80mm document.
 *
 * Every optional line is guarded on the value actually being there, not on a
 * setting alone. A sale reprinted from this device's own history carries less
 * than one fetched from the server — the local record keeps totals and items
 * but not the tender, the change or the customer — and a guarded line simply
 * does not print, where an unguarded one would put "undefined" on the paper.
 */
export function receiptHtml(sale, config = {}) {
    const settings = config.receipt ?? {};
    const parts    = [header(config), '<hr>'];

    if (settings.show_receipt_number !== false && sale.reference) {
        parts.push(row('Receipt', sale.reference));
    }

    if (settings.show_datetime !== false) {
        // The sale's own time, never the clock. Rendering `new Date()` here is
        // what made a reprint of yesterday's sale come out stamped today.
        // Printed on the shop's clock, not whatever timezone this PC is set to.
        const parsed = new Date(sale.completed_at ?? serverNow());
        const soldAt = Number.isNaN(parsed.getTime()) ? serverNow() : parsed;

        parts.push(row('Date', formatShopDate(soldAt, 'en-GB')));
        parts.push(row('Time', formatShopTime(soldAt, 'en-NG', {
            hour: 'numeric', minute: '2-digit', hour12: true,
        }).toUpperCase()));
    }

    if (settings.show_cashier !== false && sale.cashier_name) {
        parts.push(row('Cashier', sale.cashier_name));
    }

    if (settings.show_customer !== false && sale.customer?.name) {
        parts.push(row('Customer', sale.customer.name));
    }

    parts.push('<hr>');

    // The name gets the full width and the money sits on its own line beneath
    // it — no truncation, which is what the modal did to long product names.
    const items = (sale.items ?? []).map((item) => {
        const name = item.product_name ?? item.name ?? '';
        // Sold in a bigger unit: "1 Crate × ₦9,700", not "24 × ₦404.17".
        const inUnit   = item.unit_qty != null && Number(item.unit_qty) !== Number(item.quantity);
        let qtyLabel   = inUnit ? `${item.unit_qty} ${item.unit_name ?? ''}`.trim() : item.quantity;
        let each       = inUnit ? (item.sold_unit_price ?? item.unit_price) : item.unit_price;
        let halfNote   = '';

        // A line with a half in it (only a shop that sells halves has one):
        // "1½ Crate × ₦10,100", and when the half had its own price, say so —
        // otherwise 1½ × ₦10,100 would not add up to the ₦15,300 printed.
        const units = item.unit_qty ?? item.quantity;

        if (hasHalf(units)) {
            qtyLabel = `${formatQty(units, true)} ${item.unit_name ?? ''}`.trim();
            each     = item.sold_unit_price ?? item.unit_price;

            const half = item.half_unit_price;
            if (half != null && Math.abs(Number(half) - Math.round(Number(each) * 50) / 100) > 0.004) {
                halfNote = ` (½ at ${money(half)})`;
            }
        }

        const qty  = settings.show_item_unit_price !== false
            ? `${escapeHtml(qtyLabel)} &times; ${escapeHtml(money(each))}${escapeHtml(halfNote)}`
            : escapeHtml(qtyLabel);

        return `<div class="item">
<div class="item-name">${escapeHtml(name)}</div>
<div class="item-line"><span class="item-qty">${qty}</span><span class="item-amt">${escapeHtml(money(item.total))}</span></div>
</div>`;
    });

    parts.push(`<div class="items">\n${items.join('\n')}\n</div>`, '<hr>');

    const totals = [row('Subtotal', money(sale.subtotal))];

    if (Number(sale.discount_amount) > 0) {
        totals.push(row('Discount', `-${money(sale.discount_amount)}`));
    }

    // The rate the sale was actually computed with, carried on the sale itself.
    // The modal used to print a hardcoded "VAT (7.5%)", which was a lie on paper
    // for any store on a different rate and for any store with VAT switched off.
    const vatEnabled = sale.vat_enabled ?? config.vat_enabled ?? true;

    if (vatEnabled && Number(sale.vat_amount) > 0) {
        const rate = sale.vat_rate ?? config.vat_rate ?? 7.5;
        totals.push(row(`VAT (${trimRate(rate)}%)`, money(sale.vat_amount)));
    }

    parts.push(
        `<div class="totals">\n${totals.join('\n')}\n`
        + `<div class="row grand"><span>TOTAL</span><span class="v">${escapeHtml(money(sale.total))}</span></div>\n`
        + '</div>',
        '<hr>',
    );

    // What was paid, by method, and what was left owing. A debt is never listed
    // among the payments: nothing was handed over for it.
    const owed = owedOn(sale);

    if (sale.payment_method === 'debt') {
        parts.push(row('Payment', 'Debt'), row('Paid', money(0)));
    } else if (sale.payments?.length) {
        parts.push(row('Payment', 'Split'));
        for (const payment of sale.payments.filter((p) => p.method !== 'debt')) {
            const label = titleCase(payment.method) + (payment.reference ? ` (${payment.reference})` : '');
            parts.push(row(label, money(payment.amount)));
        }
    } else if (sale.payment_method) {
        parts.push(row('Payment', titleCase(sale.payment_method)));

        if (sale.payment_method === 'cash' && sale.amount_tendered != null) {
            parts.push(row('Tendered', money(sale.amount_tendered)));
        }

        if (sale.payment_method === 'bank_transfer' && sale.bank_transfer_reference) {
            parts.push(row('Reference', sale.bank_transfer_reference));
        }
    }

    if (owed > 0) {
        parts.push(row('Balance owed', money(owed)));
    }

    if (Number(sale.change_given) > 0) {
        parts.push(row('Change', money(sale.change_given)));
    }

    // A thank-you by default rather than only when configured, matching the
    // server: every vendor wants one and none of them thought to type it.
    const footer = String(settings.footer_text ?? '').trim() || 'Thank you for your patronage.';

    parts.push('<hr>', `<div class="footer ${alignClass(settings.footer_alignment)}">${escapeHtml(footer)}</div>`);

    // Printed last, so a scanner is not hunting for it among the figures.
    const qr = qrBlock(sale, config);

    if (qr) parts.push(qr);

    parts.push(feed(config));

    return wrap(`Receipt ${sale.reference ?? ''}`.trim(), parts.join('\n'));
}

/**
 * The Z report as an 80mm document.
 *
 * Printed the same way and for the same reason: it went to the same thermal
 * printer through the same screen-styled modal, and came out with the modal's
 * own heading, its Cash-in-Drawer input and its two buttons on the paper.
 */
export function zReportHtml(report, session = {}, config = {}) {
    const parts = [header(config), '<hr>'];

    parts.push('<p class="store-branch al-center">Z-Report</p>', '<hr>');

    if (session.opened_at) {
        // The server sends a UTC instant; anything else is printed as given.
        parts.push(row('Session opened', formatInShopTime(session.opened_at, 'en-GB') || session.opened_at));
    }

    if (report.generated_at) {
        const at = formatInShopTime(report.generated_at, 'en-GB');
        if (at) {
            parts.push(row('Generated', at));
        }
    }

    if (config.cashier_name) {
        parts.push(row('Cashier', config.cashier_name));
    }

    if (session.opening_float != null) {
        parts.push(row('Opening float', money(session.opening_float)));
    }

    parts.push('<hr>');

    const takings = [
        ['Cash Sales', report.cash_sales],
        ['POS / Card Sales', report.card_sales],
        ['Bank Transfer Sales', report.bank_transfer_sales],
    ].map(([label, value]) => row(label, money(value)));

    parts.push(
        `<div class="totals">\n${takings.join('\n')}\n`
        + `<div class="row grand"><span>GROSS</span><span class="v">${escapeHtml(money(report.total_sales))}</span></div>\n`
        + '</div>',
    );

    const adjustments = [
        row('VAT Collected', money(report.total_vat)),
        row('Discounts Given', `-${money(report.total_discounts)}`),
        row('Returns', `-${money(report.total_returns)}`),
    ];

    parts.push('<hr>', `<div class="totals">\n${adjustments.join('\n')}\n</div>`, '<hr>');

    const drawer = [
        row('Transactions', String(report.transaction_count ?? 0)),
        row('Cash Expected', money(report.cash_expected)),
    ];

    // Null means the cashier closed without counting. A variance line computed
    // against nothing would read as a perfect till, which is the opposite of
    // what happened.
    if (report.cash_counted != null) {
        drawer.push(row('Cash Counted', money(report.cash_counted)));

        const variance = Number(report.cash_variance ?? 0);
        drawer.push(row('Cash Variance', `${variance >= 0 ? '+' : '-'}${money(Math.abs(variance))}`));
    }

    parts.push(`<div class="totals">\n${drawer.join('\n')}\n</div>`);

    // The terminal leg. The slip used to show the drawer and say nothing about
    // the machine, so a cashier was signing for half the money — and the half
    // that is easiest to move without anybody noticing.
    if (report.terminal_counted != null) {
        const tv = Number(report.terminal_variance ?? 0);

        const terminal = [
            row('Terminal Expected', money(report.terminal_expected)),
            row('Terminal Counted', money(report.terminal_counted)),
            row('Terminal Variance', `${tv >= 0 ? '+' : '-'}${money(Math.abs(tv))}`),
        ];

        parts.push('<hr>', `<div class="totals">\n${terminal.join('\n')}\n</div>`);
    }

    // What the cashier said happened, on the paper the manager reads. Their only
    // say in a difference, so it belongs on the record they both sign.
    if (report.notes) {
        parts.push('<hr>', `<div class="footer al-left">Cashier note:\n${escapeHtml(report.notes)}</div>`);
    }

    // Somebody signs for the drawer. On the screen version there was nowhere to.
    parts.push('<hr>', '<div class="footer al-left">Cashier signature:\n\n\nSupervisor:\n\n</div>');

    parts.push(feed(config));

    return wrap('Z-Report', parts.join('\n'));
}

const TENDER_LABELS = {
    cash:          'Cash',
    card:          'POS / Card',
    bank_transfer: 'Bank Transfer',
    debt:          'On credit',
};

/**
 * A cashier's sales summary for a day or a range, as an 80mm document.
 *
 * Printed from the full sales history. Not a Z report and must not be mistaken
 * for one: it says nothing about the drawer, only what this cashier sold, so it
 * carries no counted or expected figures and nowhere to sign.
 *
 * @param summary  the server's summary for the window (see CashierSalesHistory)
 * @param period   {from, to} as YYYY-MM-DD, and the filters in force as `filters`
 */
export function salesSummaryHtml(summary, period = {}, config = {}) {
    const parts = [header(config), '<hr>'];

    parts.push('<p class="store-branch al-center">Sales Summary</p>', '<hr>');

    if (period.from && period.from === period.to) {
        parts.push(row('Date', period.from));
    } else if (period.from) {
        parts.push(row('From', period.from), row('To', period.to));
    }

    if (config.cashier_name) {
        parts.push(row('Cashier', config.cashier_name));
    }

    parts.push(row('Printed', new Date().toLocaleString('en-GB')));

    // Filters change every figure below, so a filtered slip says so on its face.
    for (const [label, value] of Object.entries(period.filters ?? {})) {
        if (value) parts.push(row(label, value));
    }

    parts.push('<hr>');

    const tenders = Object.entries(TENDER_LABELS)
        .filter(([key]) => Number(summary.tenders?.[key] ?? 0) !== 0)
        .map(([key, label]) => row(label, money(summary.tenders[key])));

    parts.push(
        `<div class="totals">\n${row('Sales', String(summary.sales_count ?? 0))}\n${tenders.join('\n')}\n`
        + `<div class="row grand"><span>COLLECTED</span><span class="v">${escapeHtml(money(summary.collected))}</span></div>\n`
        + '</div>',
    );

    const adjustments = [];

    if (summary.refunds) {
        adjustments.push(row(`Refunds (${summary.refunds.count})`, `-${money(summary.refunds.total)}`));
    }

    if (Number(summary.voided?.count ?? 0) > 0) {
        adjustments.push(row(`Voided (${summary.voided.count})`, money(summary.voided.total)));
    }

    adjustments.push(row('Discounts Given', money(summary.discounts)));
    adjustments.push(row('VAT Collected', money(summary.vat)));

    parts.push('<hr>', `<div class="totals">\n${adjustments.join('\n')}\n</div>`, '<hr>');

    const net = [row('Net Collected', money(summary.net_collected))];

    if (summary.revenue != null) {
        net.push(row('Revenue excl. VAT', money(summary.revenue)));
    }

    parts.push(`<div class="totals">\n${net.join('\n')}\n</div>`);

    parts.push(feed(config));

    return wrap('Sales Summary', parts.join('\n'));
}
