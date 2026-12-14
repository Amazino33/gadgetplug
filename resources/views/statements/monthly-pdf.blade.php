{{--
    The monthly store statement on paper (A4, dompdf).

    $s    MonthlyStatementBuilder::build() output — a live draft or a frozen
          copy; this view reads nothing else, so a frozen copy prints exactly
          as it was finalised.
    $doc  ['status' => 'draft'|'final', 'reference', 'finalised_by',
           'finalised_at' (Lagos, already formatted), 'fingerprint']

    Tables only, never flex or grid: dompdf's support for modern layout is thin
    (see settlements.partials.paper-styles). The watermark and footer are
    position: fixed, which dompdf repeats on every page; "Page X of Y" is
    stamped by App\Services\Statements\MonthlyStatementPdf.
--}}
@php
    $money = fn ($v) => $v === null ? '—' : (((float) $v < 0 ? '-₦' : '₦').number_format(abs((float) $v), 2));
    $qty = fn ($v) => $v === null ? '—' : \App\Support\Quantity::format($v);
    $day = fn (?string $date) => $date ? \Carbon\CarbonImmutable::parse($date)->format('D j M') : '—';
    $date = fn (?string $date) => $date ? \Carbon\CarbonImmutable::parse($date)->format('j M Y') : '—';
    $sum = $s['summary'];
    $meta = $s['meta'];
    $prov = $s['provisional'] ?? ['is' => false, 'reasons' => []];
    $final = ($doc['status'] ?? 'draft') === 'final';
    $bookStatus = function (array $line): string {
        return match ($line['status']) {
            'pending' => 'Waiting for the owner',
            'confirmed' => 'Confirmed'.($line['answered_by'] ? ' by '.$line['answered_by'] : ''),
            'disputed' => 'Disputed'.($line['answered_by'] ? ' by '.$line['answered_by'] : '').', not settled',
            'resolved' => 'Settled: '.match ($line['outcome']) {
                'accepted' => 'accepted',
                'charged' => 'charged to the staff member',
                'written_off' => 'written off',
                default => (string) $line['outcome'],
            },
            default => ucfirst((string) $line['status']),
        };
    };
    $healthMark = ['problem' => '✗', 'warning' => '!', 'info' => 'i', 'ok' => '✓'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Monthly statement — {{ $meta['store']['name'] }} — {{ $meta['period']['label'] }}</title>
    @include('settlements.partials.paper-styles')
    <style>
        @page { margin: 16mm 12mm 18mm; }
        body { font-size: 10px; }
        .watermark { position: fixed; top: 38%; left: -4%; width: 108%; text-align: center;
                     font-size: 88px; font-weight: 700; letter-spacing: .08em; color: #dc2626;
                     opacity: .10; transform: rotate(-38deg); }
        .footer { position: fixed; bottom: -11mm; left: 0; right: 0; font-size: 8px; color: #a1a1aa; }
        .status { display: inline-block; padding: 2px 7px; font-size: 9px; font-weight: 700;
                  letter-spacing: .06em; text-transform: uppercase; border: 1px solid; }
        .status.final { color: #15803d; border-color: #86efac; background: #f0fdf4; }
        .status.draft { color: #52525b; border-color: #d4d4d8; background: #fafafa; }
        .status.prov { color: #b91c1c; border-color: #fca5a5; background: #fef2f2; }
        .prov-box { background: #fef2f2; border: 1px solid #fca5a5; padding: 7px 10px; margin-top: 8px; }
        .prov-box ul { margin: 3px 0 0; padding-left: 14px; }
        .cols > tbody > tr > td { width: 50%; padding: 0 6px 0 0; }
        .cols > tbody > tr > td + td { padding: 0 0 0 6px; }
        /* Bold, not 600: DejaVu ships no 600 weight and dompdf then falls
           back to a serif face (with no arrow glyph). */
        th, th.num { font-family: DejaVu Sans, sans-serif; font-weight: bold; }
        .small td, .small th { padding: 3px 4px; font-size: 9px; }
        .tight td { padding: 3px 6px; }
        .day { white-space: nowrap; }
        .flagged td { background: #fffbeb; }
        .sev-problem { color: #b91c1c; }
        .sev-warning { color: #b45309; }
        .sev-info, .sev-ok { color: #52525b; }
        .new-page { page-break-before: always; }
        .lines td { border-bottom: 1px solid #d4d4d8; height: 22px; }
        .fp { font-family: DejaVu Sans Mono, monospace; font-size: 9px; word-break: break-all; }
    </style>
</head>
<body>

@if ($prov['is'])
    <div class="watermark">PROVISIONAL</div>
@endif

<div class="footer">
    <table><tr>
        <td>{{ $meta['store']['name'] }} · {{ $meta['period']['label'] }} · {{ $final ? $doc['reference'] : 'Draft — not finalised' }}{{ $prov['is'] ? ' · PROVISIONAL' : '' }}</td>
    </tr></table>
</div>

{{-- ════════════════ Summary ════════════════ --}}
<table><tr>
    <td style="padding:0">
        <h1>Monthly Store Statement</h1>
        <p class="sub"><strong>{{ $meta['store']['name'] }}</strong> · {{ $meta['vendor']['name'] }}</p>
        <p class="sub">{{ $meta['period']['label'] }} ({{ $date($meta['period']['from_date']) }} – {{ $date($meta['period']['to_date']) }}, Lagos time)</p>
    </td>
    <td class="num" style="padding:0; vertical-align: top">
        @if ($final)
            <span class="status final">Final</span>
        @else
            <span class="status draft">Draft</span>
        @endif
        @if ($prov['is'])
            <span class="status prov">Provisional</span>
        @endif
        <p class="ref" style="margin-top:6px">
            @if ($final)
                {{ $doc['reference'] }}<br>finalised {{ $doc['finalised_at'] }}<br>by {{ $doc['finalised_by'] }}
            @else
                worked out {{ \Carbon\CarbonImmutable::parse($meta['generated_at'])->setTimezone($meta['period']['timezone'])->format('j M Y, g:ia') }}
            @endif
        </p>
    </td>
</tr></table>

@unless ($meta['period_complete'])
    <div class="warn">This period had not ended when these figures were worked out. Every figure could still move.</div>
@endunless

@if ($prov['is'])
    <div class="prov-box">
        <strong>Provisional.</strong> These figures may still change, because:
        <ul>
            @foreach ($prov['reasons'] as $reason)
                <li>{{ $reason['label'] }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="headline">
    <div class="label">Unexplained cash shortage</div>
    <div class="value {{ $sum['cash']['true_shortage'] > 0.009 ? 'short' : 'clear' }}">{{ $money($sum['cash']['true_shortage']) }}</div>
    <div class="muted">
        Cash that should have been handed over and is not handed over, waiting for confirmation, or in dispute.
    </div>
</div>

<table class="cols"><tbody><tr>
    <td>
        <h2>Sales &amp; profit</h2>
        <table class="keep tight">
            <tr class="row"><td>Shop sales ({{ $sum['sales']['shop_sales'] }})</td><td class="num">{{ $money($sum['sales']['shop_takings']) }}</td></tr>
            <tr class="row"><td>Revenue (before VAT, shop + online)</td><td class="num">{{ $money($sum['profit']['revenue']) }}</td></tr>
            <tr class="row"><td>Cost of goods sold</td><td class="num">({{ $money($sum['profit']['cogs']) }})</td></tr>
            <tr class="total"><td>Gross profit</td><td class="num">{{ $money($sum['profit']['gross_profit']) }}</td></tr>
            <tr class="row"><td>Spent from the till</td><td class="num">({{ $money($sum['profit']['till_expenses']) }})</td></tr>
            <tr class="total"><td>Net (after till spending)</td><td class="num">{{ $money($sum['profit']['net']) }}</td></tr>
            <tr class="row"><td class="muted">Other expenses (paid from accounts)</td><td class="num muted">{{ $money($sum['profit']['other_expenses']) }}</td></tr>
        </table>
        @if ($sum['profit']['cost_is_estimated'] || $sum['profit']['no_cost_revenue'] > 0)
            <p class="muted">Profit is approximate: some lines have no cost or an estimated one
                @if ($sum['profit']['no_cost_revenue'] > 0) ({{ $money($sum['profit']['no_cost_revenue']) }} of sales with no cost is left out) @endif.</p>
        @endif

        <h2>Customer debt</h2>
        <table class="keep tight">
            <tr class="row"><td>New credit given</td><td class="num">{{ $money($sum['debt']['new_credit']) }}</td></tr>
            <tr class="row"><td>Repaid</td><td class="num">{{ $money($sum['debt']['repaid']) }}</td></tr>
            <tr class="row"><td>Cancelled by voided / returned sales</td><td class="num">{{ $money($sum['debt']['written_off_voided_sale']) }}</td></tr>
            <tr class="row"><td>Written off as bad debt</td><td class="num">{{ $money($sum['debt']['written_off_bad_debt']) }}</td></tr>
            <tr class="total"><td>Still owed at period end</td><td class="num">{{ $money($sum['debt']['outstanding']) }}</td></tr>
        </table>
    </td>
    <td>
        <h2>Cash</h2>
        <table class="keep tight">
            <tr class="row"><td>Cash collected at the till</td><td class="num">{{ $money($sum['cash']['takings']) }}</td></tr>
            <tr class="row"><td class="muted">… of which debt repaid in cash</td><td class="num muted">{{ $money($sum['cash']['till_debt_repayments']) }}</td></tr>
            <tr class="row"><td>Spent from the till</td><td class="num">({{ $money($sum['cash']['till_expenses']) }})</td></tr>
            <tr class="total"><td>Should be handed over</td><td class="num">{{ $money($sum['cash']['expected']) }}</td></tr>
            <tr class="row"><td>Handed over &amp; confirmed</td><td class="num">{{ $money($sum['cash']['confirmed']) }}</td></tr>
            <tr class="row"><td>Not handed over</td><td class="num">{{ $money($sum['cash']['not_submitted']) }}</td></tr>
            <tr class="row"><td>Recorded, waiting to be confirmed</td><td class="num">{{ $money($sum['cash']['pending_confirmation']) }}</td></tr>
            <tr class="row"><td>In dispute</td><td class="num">{{ $money($sum['cash']['disputed']) }}</td></tr>
            <tr class="total"><td>Unexplained shortage</td><td class="num {{ $sum['cash']['true_shortage'] > 0.009 ? 'short' : '' }}">{{ $money($sum['cash']['true_shortage']) }}</td></tr>
        </table>
        @if (($sum['cash']['book']['entries'] ?? 0) > 0)
            @php $bk = $sum['cash']['book']; @endphp
            <p class="muted">{{ $bk['entries'] }} handover(s), {{ $money($bk['total']) }}, copied from the paper cash book: {{ $bk['confirmed'] }} confirmed, {{ $bk['pending'] }} waiting, {{ $bk['disputed'] }} disputed. Listed line by line on the cash pages.</p>
        @endif
        @if ($sum['cash']['repaid_outside_till_total'] > 0)
            <p class="muted">Also {{ $money($sum['cash']['repaid_outside_till_total']) }} of debt repaid in cash outside the till (not in "should be handed over"):
                @foreach ($sum['cash']['repaid_outside_till'] as $p){{ $p['name'] }} {{ $money($p['amount']) }}@if (! $loop->last), @endif @endforeach.</p>
        @endif

        <h2>Stock &amp; counts</h2>
        <table class="keep tight">
            <tr class="row"><td>Closing stock ({{ $qty($sum['stock']['closing_units']) }} units)</td><td class="num">{{ $money($sum['stock']['closing_value']) }}</td></tr>
            <tr class="row"><td>Products ending below zero</td><td class="num">{{ $sum['stock']['negative_closing_products'] ?? 0 }}</td></tr>
            <tr class="row"><td>Count differences awaiting a decision</td><td class="num">{{ $sum['counts']['stock_take_pending'] + $sum['counts']['legacy_discrepancies'] }}</td></tr>
        </table>
        <p class="muted">Stock value: {{ $sum['stock']['value_basis'] }}.</p>
    </td>
</tr></tbody></table>

{{-- Only what needs attention on the summary page; the passed checks as one line. --}}
@php
    $attention = array_values(array_filter($s['health'], fn ($check) => $check['severity'] !== 'ok'));
    $passed = count($s['health']) - count($attention);
@endphp
<h2>Data health</h2>
<table class="small keep">
    @foreach ($attention as $check)
        <tr class="row"><td width="14" class="sev-{{ $check['severity'] }}"><strong>{{ $healthMark[$check['severity']] ?? '' }}</strong></td><td class="sev-{{ $check['severity'] }}">{{ $check['label'] }}</td></tr>
    @endforeach
    <tr class="row"><td width="14" class="sev-ok"><strong>✓</strong></td><td class="sev-ok">{{ $attention === [] ? 'All '.$passed.' checks passed.' : $passed.' other check(s) passed.' }}</td></tr>
</table>

{{-- ════════════════ Detail: cash ════════════════ --}}
<div class="new-page"></div>
<h1>Cash per day</h1>
<p class="sub">
    Still owed when the period began: {{ $money($s['cash_days']['brought_forward']) }} · still owed at the end: {{ $money($s['cash_days']['carried_forward']) }}.
    "Cash book" is what staff copied from the paper book without seeing the system's figure. Highlighted days are where the system, the handovers and the confirmations disagree
    ({{ $s['cash_days']['totals']['days_disagreeing'] ?? 0 }}) — normal when cash goes over the next day; "still owed" shows whether it caught up.
</p>
<table class="small">
    <thead><tr>
        <th>Day</th><th class="num">System expected</th><th class="num">Cash book</th><th class="num">Recorded live</th><th class="num">Confirmed</th><th class="num">Still owed</th><th>Agree?</th>
    </tr></thead>
    <tbody>
        @foreach ($s['cash_days']['days'] as $d)
            @php
                $book = (float) ($d['book'] ?? 0);
                $live = round((float) $d['recorded'] - $book, 2);
                $disagrees = $d['disagrees'] ?? [];
            @endphp
            <tr class="row {{ $disagrees !== [] ? 'flagged' : '' }}">
                <td class="day">{{ $day($d['date']) }}</td>
                <td class="num">{{ $money($d['expected']) }}</td>
                <td class="num">{{ ($d['book_handovers'] ?? 0) > 0 ? $money($book) : '—' }}@if (($d['book_pending_handovers'] ?? 0) > 0)<br><span class="sev-warning">{{ $money($d['book_pending']) }} waiting</span>@endif</td>
                <td class="num">{{ ($d['live_handovers'] ?? $d['handovers']) > 0 ? $money($live) : '—' }}</td>
                <td class="num">{{ $money($d['confirmed']) }}</td>
                <td class="num">{{ $money($d['owed_running']) }}</td>
                <td>{{ $disagrees === [] ? '✓' : collect($disagrees)->map(fn ($k) => $k === 'expected_vs_recorded' ? 'handed over ≠ expected' : 'not all confirmed')->implode('; ') }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<h2>Copied from the paper cash book ({{ count($s['book_lines'] ?? []) }})</h2>
@if (($s['book_lines'] ?? []) === [])
    <p class="muted">Nothing was copied in from the cash book for this period.</p>
@else
    <table class="small">
        <thead><tr><th>Day</th><th class="num">Amount</th><th>Handed by → to</th><th>Typed in</th><th>Where it stands</th><th>Notes</th></tr></thead>
        <tbody>
            @foreach ($s['book_lines'] as $line)
                <tr class="row {{ in_array($line['status'], ['pending', 'disputed'], true) ? 'flagged' : '' }}">
                    <td class="day">{{ $day($line['date']) }}</td>
                    <td class="num">{{ $money($line['amount']) }}</td>
                    <td>{{ $line['handed_by'] ?? '—' }} → {{ $line['handed_to'] ?? '—' }}</td>
                    <td>{{ $line['recorded_by'] ?? '—' }}, {{ $day($line['recorded_on']) }}</td>
                    <td>{{ $bookStatus($line) }}@if ($line['disputed_amount'] !== null)<br>disputed {{ $money($line['disputed_amount']) }}@endif</td>
                    <td>
                        @if ($line['staff_note'])Book: {{ $line['staff_note'] }}@endif
                        @if ($line['owner_note'])<br>Owner: {{ $line['owner_note'] }}@endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

{{-- ════════════════ Detail: sales, red flags, debtors, expenses ════════════════ --}}
<div class="new-page"></div>
<h1>Sales per day</h1>
<table class="small">
    <thead><tr><th>Day</th><th class="num">Sales</th><th class="num">Total</th><th class="num">Cash</th><th class="num">Transfer</th><th class="num">POS card</th><th class="num">Debt</th><th class="num">Voided</th></tr></thead>
    <tbody>
        @foreach ($s['sales_days']['days'] as $d)
            <tr class="row"><td class="day">{{ $day($d['date']) }}</td><td class="num">{{ $d['sales'] }}</td><td class="num">{{ $money($d['total']) }}</td><td class="num">{{ $money($d['cash']) }}</td><td class="num">{{ $money($d['bank_transfer']) }}</td><td class="num">{{ $money($d['card']) }}</td><td class="num">{{ $money($d['debt']) }}</td><td class="num">{{ $d['voided'] ?: '' }}</td></tr>
        @endforeach
        @php $t = $s['sales_days']['totals']; @endphp
        <tr class="total"><td>Total</td><td class="num">{{ $t['sales'] }}</td><td class="num">{{ $money($t['total']) }}</td><td class="num">{{ $money($t['cash']) }}</td><td class="num">{{ $money($t['bank_transfer']) }}</td><td class="num">{{ $money($t['card']) }}</td><td class="num">{{ $money($t['debt']) }}</td><td class="num">{{ $t['voided'] }}</td></tr>
    </tbody>
</table>
<p class="muted">Total is what customers were charged on sales that stand. Cash is after change; split sales are counted in their parts.</p>

@php $flags = $s['red_flags']; @endphp
<h2>Red flags</h2>
<table class="small keep">
    <tr class="row"><td>Voids and returns</td><td class="num">{{ $flags['reversals']['count'] }} · {{ $money($flags['reversals']['total']) }}</td></tr>
    <tr class="row"><td>Sold below cost</td><td class="num">{{ $flags['below_cost']['count'] }} lines · {{ $money($flags['below_cost']['total']) }} lost</td></tr>
    <tr class="row"><td>Sales synced over an hour late</td><td class="num">{{ $flags['late_syncs']['count'] }}</td></tr>
    <tr class="row"><td>Stock adjusted by hand</td><td class="num">{{ $flags['manual_adjustments']['count'] }} ({{ $qty($flags['manual_adjustments']['units']) }} units)</td></tr>
    <tr class="row"><td>Old Inventory Count corrections (approved by nobody: {{ $flags['legacy_count_adjustments']['approved_by_nobody'] }})</td><td class="num">{{ $flags['legacy_count_adjustments']['count'] }} ({{ $qty($flags['legacy_count_adjustments']['units']) }} units)</td></tr>
    <tr class="row"><td>Picker part-payments not yet counted as cash</td><td class="num">{{ $flags['unfinished_picker_payments']['count'] }} · {{ $money($flags['unfinished_picker_payments']['total']) }}</td></tr>
</table>

@if ($flags['reversals']['items'] !== [])
    <h2>Voids and returns</h2>
    <table class="small"><thead><tr><th>Day</th><th>Sale</th><th>Type</th><th>By</th><th class="num">Mins after</th><th>Reason</th><th class="num">Amount</th></tr></thead><tbody>
        @foreach ($flags['reversals']['items'] as $r)
            <tr class="row"><td class="day">{{ $day($r['date']) }}</td><td>{{ $r['sale'] }}</td><td>{{ $r['type'] }}</td><td>{{ $r['by'] ?? '—' }}</td><td class="num">{{ $r['minutes_after_sale'] ?? '—' }}</td><td>{{ $r['reason'] }}</td><td class="num">{{ $money($r['amount']) }}</td></tr>
        @endforeach
    </tbody></table>
@endif

@if ($flags['below_cost']['items'] !== [])
    <h2>Sold below cost</h2>
    <table class="small"><thead><tr><th>Day</th><th>Sale</th><th>Product</th><th>By</th><th class="num">Sold for</th><th class="num">Cost</th><th class="num">Loss</th></tr></thead><tbody>
        @foreach ($flags['below_cost']['items'] as $l)
            <tr class="row"><td class="day">{{ $day($l['date']) }}</td><td>{{ $l['sale'] }}</td><td>{{ $l['product'] }} × {{ $qty($l['quantity']) }}</td><td>{{ $l['by'] ?? '—' }}</td><td class="num">{{ $money($l['sold_for']) }}</td><td class="num">{{ $money($l['cost']) }}</td><td class="num">{{ $money($l['loss']) }}</td></tr>
        @endforeach
    </tbody></table>
@endif

@foreach (['manual_adjustments' => 'Stock adjusted by hand', 'legacy_count_adjustments' => 'Old Inventory Count corrections'] as $key => $title)
    @if ($flags[$key]['items'] !== [])
        <h2>{{ $title }}</h2>
        <table class="small"><thead><tr><th>Day</th><th>Product</th><th>By</th><th>Note</th><th class="num">Units</th></tr></thead><tbody>
            @foreach ($flags[$key]['items'] as $m)
                <tr class="row"><td class="day">{{ $day($m['date']) }}</td><td>{{ $m['product'] }}</td><td>{{ $m['by'] ?? (($m['approved_by_nobody'] ?? false) ? 'nobody (automatic)' : '—') }}</td><td>{{ $m['description'] ?? $m['reason'] }}</td><td class="num">{{ $qty($m['quantity']) }}</td></tr>
            @endforeach
        </tbody></table>
    @endif
@endforeach

@if ($flags['unfinished_picker_payments']['items'] !== [])
    <h2>Picker part-payments not yet counted as cash</h2>
    <table class="small"><thead><tr><th>Picker</th><th>Product</th><th>Taken by</th><th>How</th><th class="num">Banked</th></tr></thead><tbody>
        @foreach ($flags['unfinished_picker_payments']['items'] as $p)
            <tr class="row"><td>{{ $p['picker'] }}</td><td>{{ $p['product'] }}</td><td>{{ implode(', ', $p['collected_by']) }}</td><td>{{ implode(', ', $p['methods']) }}</td><td class="num">{{ $money($p['banked']) }}</td></tr>
        @endforeach
    </tbody></table>
@endif

<h2>Who owes money at the end of the period</h2>
<p class="muted">By age of the oldest unpaid credit:
    @foreach ($s['debtors']['buckets'] as $bucket => $amount)
        {{ str_starts_with($bucket, 'over_') ? 'over '.substr($bucket, 5) : str_replace('_', '–', $bucket) }} days {{ $money($amount) }}@if (! $loop->last) · @endif
    @endforeach
</p>
@if ($s['debtors']['debtors'] === [])
    <p class="muted">Nobody owes this branch anything.</p>
@else
    <table class="small"><thead><tr><th>Customer</th><th>Phone</th><th>Oldest unpaid</th><th class="num">Days</th><th>Last paid</th><th class="num">Owes</th></tr></thead><tbody>
        @foreach ($s['debtors']['debtors'] as $d)
            <tr class="row"><td>{{ $d['name'] }}</td><td>{{ $d['phone'] ?? '—' }}</td><td class="day">{{ $day($d['oldest_unpaid_at']) }}</td><td class="num">{{ $d['days_oldest'] }}</td><td>{{ $d['last_payment_at'] ? $day($d['last_payment_at']) : 'never' }}</td><td class="num">{{ $money($d['outstanding']) }}</td></tr>
        @endforeach
    </tbody></table>
@endif

<h2>Expenses</h2>
<p class="muted">Spent from the till {{ $money($s['expenses']['till_total']) }} · paid from accounts {{ $money($s['expenses']['other_total']) }}</p>
@if ($s['expenses']['till'] !== [] || $s['expenses']['other'] !== [])
    <table class="small"><thead><tr><th>Day</th><th>From</th><th>What for</th><th class="num">Amount</th></tr></thead><tbody>
        @foreach ($s['expenses']['till'] as $e)
            <tr class="row"><td class="day">{{ $day($e['date']) }}</td><td>Till ({{ $e['by'] ?? '—' }})</td><td>{{ $e['reason'] }}</td><td class="num">{{ $money($e['amount']) }}</td></tr>
        @endforeach
        @foreach ($s['expenses']['other'] as $e)
            <tr class="row"><td class="day">{{ $day($e['date']) }}</td><td>Accounts</td><td>{{ $e['description'] ?? $e['category'] }}</td><td class="num">{{ $money($e['amount']) }}</td></tr>
        @endforeach
    </tbody></table>
@endif

{{-- ════════════════ Detail: stock ════════════════ --}}
@php $st = $s['stock']; @endphp
<div class="new-page"></div>
<h1>Stock per product ({{ $st['totals']['products'] }})</h1>
<p class="sub">Opening + every movement = closing. Worked back from the shelf through the movement history.</p>
<table class="small">
    <thead><tr><th>Product</th><th class="num">Opening</th><th class="num">Received</th><th class="num">Moved in / out</th><th class="num">Sold</th><th class="num">Returned</th><th class="num">Pickings out / back</th><th class="num">Adjusted</th><th class="num">Closing</th><th>Last count</th></tr></thead>
    <tbody>
        @foreach ($st['rows'] as $r)
            @php $adjusted = $r['adjusted_count'] + $r['adjusted_manual'] + $r['adjusted_legacy_count'] + $r['other']; @endphp
            <tr class="row {{ $r['closing'] < 0 ? 'flagged' : '' }}">
                <td>{{ $r['name'] }}</td>
                <td class="num">{{ $qty($r['opening']) }}</td>
                <td class="num">{{ $qty($r['received']) }}</td>
                <td class="num">{{ $qty($r['transfer_in']) }} / {{ $qty($r['transfer_out']) }}</td>
                <td class="num">{{ $qty($r['sold']) }}</td>
                <td class="num">{{ $qty($r['returned']) }}</td>
                <td class="num">{{ $qty($r['picking_out']) }} / {{ $qty($r['picking_back']) }}</td>
                <td class="num">{{ $qty($adjusted) }}</td>
                <td class="num"><strong>{{ $qty($r['closing']) }}</strong></td>
                <td>@if ($r['last_count']){{ $day($r['last_count']['date']) }}: {{ $qty($r['last_count']['counted']) }}@if ($r['last_count']['variance'] !== null && (float) $r['last_count']['variance'] != 0) ({{ (float) $r['last_count']['variance'] > 0 ? '+' : '' }}{{ $qty($r['last_count']['variance']) }})@endif @else — @endif</td>
            </tr>
        @endforeach
    </tbody>
</table>

{{-- ════════════════ Sign-off ════════════════ --}}
<div class="new-page"></div>
<h1>Sign-off</h1>
<p class="sub">{{ $meta['store']['name'] }} · {{ $meta['vendor']['name'] }} · {{ $meta['period']['label'] }}</p>

<table class="keep" style="margin-top:10px">
    <tr class="row"><td width="34%" class="muted">Statement</td><td>{{ $final ? $doc['reference'] : 'Draft — not finalised' }}</td></tr>
    <tr class="row"><td class="muted">Period</td><td>{{ $date($meta['period']['from_date']) }} – {{ $date($meta['period']['to_date']) }} (Lagos time)</td></tr>
    @if ($final)
        <tr class="row"><td class="muted">Finalised by</td><td>{{ $doc['finalised_by'] }}, {{ $doc['finalised_at'] }}</td></tr>
    @endif
    <tr class="row"><td class="muted">When finalised it was</td><td>{!! $prov['is'] ? '<strong class="short">Provisional</strong> — '.count($prov['reasons']).' open item(s), listed below' : '<strong class="clear">Complete</strong> — no open items' !!}</td></tr>
    <tr class="row"><td class="muted">Unexplained cash shortage</td><td class="{{ $sum['cash']['true_shortage'] > 0.009 ? 'short' : '' }}"><strong>{{ $money($sum['cash']['true_shortage']) }}</strong></td></tr>
    <tr class="row"><td class="muted">Cash-book lines</td><td>{{ $sum['cash']['book']['entries'] ?? 0 }} ({{ $sum['cash']['book']['confirmed'] ?? 0 }} confirmed, {{ $sum['cash']['book']['pending'] ?? 0 }} waiting, {{ $sum['cash']['book']['disputed'] ?? 0 }} disputed)</td></tr>
    @if ($final && ! empty($doc['fingerprint']))
        <tr class="row"><td class="muted">Fingerprint</td><td class="fp">{{ $doc['fingerprint'] }}</td></tr>
    @endif
</table>

@if ($prov['is'])
    <div class="prov-box">
        <strong>{{ $final ? 'Finalised while provisional.' : 'Provisional.' }}</strong> Open when {{ $final ? 'it was finalised' : 'this was printed' }}:
        <ul>
            @foreach ($prov['reasons'] as $reason)
                <li>{{ $reason['label'] }}</li>
            @endforeach
        </ul>
    </div>
@endif

<p class="muted" style="margin-top:10px">
    @if ($final)
        The figures in this copy were frozen when it was finalised. Anything recorded or corrected afterwards does not change it; the fingerprint above matches the copy kept in GadgetPlug.
    @else
        A draft, worked out from the records as they stood when printed. It is not the copy on record.
    @endif
</p>

<h2>Signatures</h2>
<table class="sign keep">
    <tr>
        <td width="50%"><span class="muted">Prepared by (store manager) — name, signature &amp; date</span></td>
        <td width="50%"><span class="muted">Checked by the owner — name, signature &amp; date</span></td>
    </tr>
</table>

<h2>Comments</h2>
<table class="lines keep">
    @for ($i = 0; $i < 6; $i++)
        <tr><td></td></tr>
    @endfor
</table>

</body>
</html>
