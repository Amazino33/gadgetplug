{{--
    The monthly store statement, as a live draft. Shared by the vendor panel's
    Monthly Statement page and the admin panel's Monthly Statements page.

    $s is MonthlyStatementBuilder::build() output: plain arrays only, so this
    view renders a frozen snapshot (Phase 4) exactly as it renders a draft.
--}}
@php
    $money = fn ($v) => $v === null ? '—' : (((float) $v < 0 ? '-₦' : '₦').number_format(abs((float) $v), 2));
    $qty = fn ($v) => $v === null ? '—' : \App\Support\Quantity::format($v);
    $day = fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('D j M');
    $sum = $s['summary'];
    $meta = $s['meta'];
    $card = 'fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10';
    $th = 'px-2 py-1 text-left text-xs font-medium uppercase text-gray-500 dark:text-gray-400';
    $td = 'px-2 py-1 text-sm text-gray-700 dark:text-gray-300';
    $num = 'px-2 py-1 text-right font-mono text-sm text-gray-700 dark:text-gray-300';
    $severityClass = [
        'problem' => 'text-danger-600 dark:text-danger-400',
        'warning' => 'text-warning-600 dark:text-warning-400',
        'info' => 'text-gray-600 dark:text-gray-300',
        'ok' => 'text-success-600 dark:text-success-400',
    ];
@endphp

<div class="space-y-4">
    {{-- Header --}}
    <div class="{{ $card }}">
        <p class="text-sm text-gray-500 dark:text-gray-400">Monthly store statement — draft</p>
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">{{ $meta['store']['name'] }} · {{ $meta['vendor']['name'] }}</h2>
        <p class="text-sm text-gray-600 dark:text-gray-300">
            {{ $meta['period']['label'] }} ({{ $day($meta['period']['from_date']) }} – {{ $day($meta['period']['to_date']) }}, Lagos time)
        </p>
        @unless ($meta['period_complete'])
            <p class="mt-2 text-sm text-warning-600 dark:text-warning-400">This period has not ended yet. Every figure will still move.</p>
        @endunless
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">A live draft, worked out from the records as they stand now. Nothing here is saved.</p>
        @if (! empty($s['provisional']['is']))
            <div class="mt-3 rounded-lg bg-danger-50 p-3 text-sm text-danger-800 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-300">
                <p class="font-semibold">Provisional — these figures may still change, because:</p>
                <ul class="mt-1 list-disc ps-5">
                    @foreach ($s['provisional']['reasons'] as $reason)
                        <li>{{ $reason['label'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>

    {{-- Final balance: goods and money, what is left to explain --}}
    @php
        $fb = $s['final_balance'];
        $goods = $fb['goods'];
        $missingKnown = $goods['missing'] !== null;
        $row = 'flex justify-between gap-4';
        $sumRow = 'flex justify-between gap-4 border-t border-gray-200 pt-1 font-semibold dark:border-gray-700';
        $resultRow = 'flex justify-between gap-4 border-t-2 border-gray-900 pt-1 text-base font-bold dark:border-white';
        $dateFmt = fn (?string $d) => $d ? \Carbon\CarbonImmutable::parse($d)->format('j M Y') : '—';
    @endphp
    <div class="{{ $card }} ring-2 ring-gray-900/80 dark:ring-white/40">
        <h3 class="text-base font-bold text-gray-900 dark:text-white">Final balance</h3>
        <div class="mt-3 grid gap-6 lg:grid-cols-2">
            <div>
                <p class="text-xs font-semibold uppercase text-gray-500">
                    Goods, at cost
                    @if ($goods['window']['extended']) — {{ $dateFmt($goods['window']['from_date']) }} to {{ $dateFmt($goods['window']['to_date']) }} @endif
                </p>
                <dl class="mt-1 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    <div class="{{ $row }}"><dt>Opening stock (shelf + with pickers)</dt><dd class="font-mono">{{ $money($goods['responsible']['opening_shelf'] + $goods['responsible']['opening_with_pickers']) }}</dd></div>
                    <div class="{{ $row }}"><dt>Received (deliveries, transfers in{{ $goods['responsible']['added_by_hand'] != 0 ? ', added by hand' : '' }})</dt><dd class="font-mono">{{ $money($goods['responsible']['received'] + $goods['responsible']['transfers_in'] + $goods['responsible']['added_by_hand']) }}</dd></div>
                    <div class="{{ $sumRow }}"><dt>Responsible for</dt><dd class="font-mono">{{ $money($goods['responsible']['total']) }}</dd></div>
                    <div class="{{ $row }}"><dt>Sold — cost of goods, as in profit</dt><dd class="font-mono">{{ $money($goods['accounted']['sold']) }}</dd></div>
                    @if ($goods['accounted']['sold_no_cost'] != 0)
                        <div class="{{ $row }}"><dt>Sold with no cost saved (at today's cost)</dt><dd class="font-mono">{{ $money($goods['accounted']['sold_no_cost']) }}</dd></div>
                    @endif
                    <div class="{{ $row }}"><dt>Cost price changes during the month</dt><dd class="font-mono">{{ $money($goods['accounted']['cost_price_changes']) }}</dd></div>
                    @if ($goods['accounted']['transfers_out'] != 0)
                        <div class="{{ $row }}"><dt>Sent to other branches</dt><dd class="font-mono">{{ $money($goods['accounted']['transfers_out']) }}</dd></div>
                    @endif
                    @if ($goods['accounted']['written_off'] != 0)
                        <div class="{{ $row }}"><dt>Written off</dt><dd class="font-mono">{{ $money($goods['accounted']['written_off']) }}</dd></div>
                    @endif
                    @if (($goods['accounted']['record_repairs'] ?? 0) != 0)
                        <div class="{{ $row }}"><dt>Record repairs (fixing records, not a count)</dt><dd class="font-mono">{{ $money($goods['accounted']['record_repairs']) }}</dd></div>
                    @endif
                    <div class="{{ $row }}"><dt>Outside with pickers at the end</dt><dd class="font-mono">{{ $money($goods['accounted']['with_pickers_end']) }}</dd></div>
                    <div class="{{ $row }}"><dt>On the shelf at the end (books, after the counts)</dt><dd class="font-mono">{{ $money($goods['accounted']['on_shelf_end']) }}</dd></div>
                    <div class="{{ $sumRow }}"><dt>Accounted for</dt><dd class="font-mono">{{ $money($goods['accounted']['total']) }}</dd></div>
                    @if (! $missingKnown)
                        <div class="{{ $resultRow }} text-danger-600 dark:text-danger-400"><dt>Not counted yet: missing goods unknown</dt></div>
                    @elseif ($goods['missing'] < -0.009)
                        <div class="{{ $resultRow }}"><dt>Extra goods found</dt><dd class="font-mono">{{ $money(-$goods['missing']) }}</dd></div>
                    @else
                        <div class="{{ $resultRow }}"><dt>Missing goods</dt><dd class="font-mono {{ $goods['missing'] > 0.009 ? 'text-danger-600 dark:text-danger-400' : '' }}">{{ $money($goods['missing']) }}</dd></div>
                    @endif
                </dl>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    @php
                        $countDays = $goods['counts']['first_day']
                            ? $dateFmt($goods['counts']['first_day']).($goods['counts']['last_day'] !== $goods['counts']['first_day'] ? ' – '.$dateFmt($goods['counts']['last_day']) : '')
                            : null;
                    @endphp
                    @if ($goods['coverage'] === 'counted')
                        Approved counts covered all {{ $goods['counts']['products_holding_stock'] }} product(s) holding stock (counted {{ $countDays }}).
                    @elseif ($goods['coverage'] === 'partial')
                        Only the {{ $goods['counts']['products_counted'] }} product(s) counted ({{ $countDays }}). {{ $goods['not_counted']['products'] }} holding stock were not counted ({{ $money($goods['not_counted']['value']) }} on the books): missing among them unknown.
                    @elseif ($goods['coverage'] === 'not_counted')
                        No approved count at this branch in the period or since. Only approved counts are used.
                    @else
                        Nothing held at the end, so nothing to count.
                    @endif
                    @if ($goods['window']['extended'])
                        No approved count in {{ $meta['period']['label'] }}; the first after it was on {{ $dateFmt($goods['window']['to_date']) }}, so the goods run to that day.
                    @endif
                    @if (in_array($goods['coverage'], ['counted', 'partial'], true))
                        Missing goods are what the counts found on the day each product was counted. Anything missing after a product's last count is not known until it is counted again.
                    @endif
                    @if (abs($goods['records_gap']) > 0.009)
                        {{ $money($goods['records_gap']) }} of this is not from a count: sale, picking and stock records that do not match.
                    @endif
                    Stock at today's cost price; sold goods at the cost saved on each sale; cost price changes is the difference for the goods sold.
                    @if ($goods['uncosted_products'] > 0)
                        {{ $goods['uncosted_products'] }} product(s) with no cost price left out.
                    @endif
                    @if ($goods['below_zero_on_shelf'] < -0.009)
                        On the shelf includes {{ $money($goods['below_zero_on_shelf']) }} for products below zero (more sold than recorded coming in).
                    @endif
                </p>
            </div>
            <div>
                <p class="text-xs font-semibold uppercase text-gray-500">Money</p>
                <dl class="mt-1 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    <div class="{{ $row }}"><dt>Expected cash (after till expenses)</dt><dd class="font-mono">{{ $money($fb['money']['expected']) }}</dd></div>
                    <div class="{{ $row }}"><dt>Confirmed handed over</dt><dd class="font-mono">({{ $money($fb['money']['confirmed']) }})</dd></div>
                    <div class="{{ $resultRow }}"><dt>{{ $fb['money']['short'] < -0.009 ? 'Cash over' : 'Cash short' }}</dt><dd class="font-mono {{ $fb['money']['short'] > 0.009 ? 'text-danger-600 dark:text-danger-400' : '' }}">{{ $money(abs($fb['money']['short'])) }}</dd></div>
                </dl>
                @if ($fb['money']['not_yet_confirmed'] > 0.009)
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Of this, {{ $money($fb['money']['not_yet_confirmed']) }} was recorded as handed over but is not confirmed yet (waiting or disputed); {{ $money($fb['money']['unexplained']) }} is the unexplained shortage.</p>
                @endif
                <div class="mt-3 rounded-lg bg-gray-100 p-3 dark:bg-white/5">
                    <div class="flex items-baseline justify-between gap-4">
                        <div><p class="font-semibold">Total to explain</p><p class="text-xs text-gray-500">cash short + missing goods</p></div>
                        <p class="font-mono text-xl font-bold {{ ($fb['total_to_explain'] ?? 1) > 0.009 ? 'text-danger-600 dark:text-danger-400' : '' }}">
                            {{ $fb['total_to_explain'] === null ? $money($fb['money']['short']).' + goods unknown' : $money($fb['total_to_explain']) }}
                        </p>
                    </div>
                </div>
                <dl class="mt-3 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    <div class="{{ $row }}"><dt>Gross profit</dt><dd class="font-mono">{{ $money($fb['profit']['gross_profit']) }}</dd></div>
                    <div class="{{ $row }}"><dt>Expenses (till and other)</dt><dd class="font-mono">({{ $money($fb['profit']['expenses']) }})</dd></div>
                    <div class="{{ $row }}"><dt>Missing goods</dt><dd class="font-mono">{{ $missingKnown ? '('.$money($fb['profit']['missing_goods']).')' : 'unknown' }}</dd></div>
                    <div class="{{ $sumRow }}"><dt>Profit after missing goods</dt><dd class="font-mono">{{ $missingKnown ? $money($fb['profit']['after_missing']) : 'unknown (before: '.$money($fb['profit']['before_missing']).')' }}</dd></div>
                    <div class="{{ $row }} pt-2 text-gray-500"><dt>Owed by customers (owed, not missing)</dt><dd class="font-mono">{{ $money($fb['owed_by_customers']) }}</dd></div>
                </dl>
            </div>
        </div>
    </div>

    {{-- A. Summary --}}
    <div class="grid gap-4 sm:grid-cols-2">
        <div class="{{ $card }}">
            <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Sales &amp; profit</h3>
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Shop sales ({{ $sum['sales']['shop_sales'] }})</dt><dd class="font-mono">{{ $money($sum['sales']['shop_takings']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Revenue (before VAT, shop + online)</dt><dd class="font-mono">{{ $money($sum['profit']['revenue']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Cost of goods sold</dt><dd class="font-mono">({{ $money($sum['profit']['cogs']) }})</dd></div>
                <div class="flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>Gross profit</dt><dd class="font-mono">{{ $money($sum['profit']['gross_profit']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Spent from the till</dt><dd class="font-mono">({{ $money($sum['profit']['till_expenses']) }})</dd></div>
                <div class="flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>Net (after till spending)</dt><dd class="font-mono">{{ $money($sum['profit']['net']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Other expenses (paid from accounts)</dt><dd class="font-mono">{{ $money($sum['profit']['other_expenses']) }}</dd></div>
            </dl>
            @if ($sum['profit']['cost_is_estimated'] || $sum['profit']['no_cost_revenue'] > 0)
                <p class="mt-2 text-xs text-warning-600 dark:text-warning-400">
                    Profit is approximate: some lines have no cost or an estimated one
                    @if ($sum['profit']['no_cost_revenue'] > 0) ({{ $money($sum['profit']['no_cost_revenue']) }} of sales with no cost is left out of profit) @endif.
                </p>
            @endif
        </div>

        <div class="{{ $card }}">
            <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Cash</h3>
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Cash collected at the till</dt><dd class="font-mono">{{ $money($sum['cash']['takings']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">… of which debt repaid in cash</dt><dd class="font-mono">{{ $money($sum['cash']['till_debt_repayments']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Spent from the till</dt><dd class="font-mono">({{ $money($sum['cash']['till_expenses']) }})</dd></div>
                <div class="flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>Should be handed over</dt><dd class="font-mono">{{ $money($sum['cash']['expected']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Handed over &amp; confirmed</dt><dd class="font-mono">{{ $money($sum['cash']['confirmed']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Not handed over</dt><dd class="font-mono">{{ $money($sum['cash']['not_submitted']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Recorded, waiting to be confirmed</dt><dd class="font-mono">{{ $money($sum['cash']['pending_confirmation']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">In dispute</dt><dd class="font-mono">{{ $money($sum['cash']['disputed']) }}</dd></div>
                <div class="flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>Unexplained shortage</dt><dd class="font-mono {{ $sum['cash']['true_shortage'] > 0.009 ? 'text-danger-600 dark:text-danger-400' : '' }}">{{ $money($sum['cash']['true_shortage']) }}</dd></div>
            </dl>
            @if (($sum['cash']['book']['entries'] ?? 0) > 0)
                @php $bk = $sum['cash']['book']; @endphp
                <p class="mt-3 text-xs {{ $bk['fully_confirmed'] ? 'text-gray-500 dark:text-gray-400' : 'text-warning-600 dark:text-warning-400' }}">
                    {{ $bk['entries'] }} handover(s), {{ $money($bk['total']) }}, copied in from the paper cash book:
                    {{ $bk['confirmed'] }} confirmed by the owner, {{ $bk['pending'] }} waiting ({{ $money($bk['pending_amount']) }}), {{ $bk['disputed'] }} disputed.
                    @unless ($bk['fully_confirmed']) Until the owner has answered every one, these cash figures are provisional. @endunless
                </p>
            @endif
            @if ($sum['cash']['repaid_outside_till_total'] > 0)
                <div class="mt-3 rounded-lg bg-warning-50 p-3 text-xs text-warning-800 dark:bg-warning-400/10 dark:text-warning-300">
                    <p class="font-semibold">{{ $money($sum['cash']['repaid_outside_till_total']) }} of debt was repaid in cash outside the till — not in "should be handed over", but somebody is holding it:</p>
                    <ul class="mt-1 list-disc pl-4">
                        @foreach ($sum['cash']['repaid_outside_till'] as $p)
                            <li>{{ $p['name'] }}: {{ $money($p['amount']) }} ({{ $p['entries'] }} {{ $p['source'] === 'cash_up_correction' ? 'cash-up correction' : 'on the Customer Debts screen' }})</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>

        <div class="{{ $card }}">
            <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Customer debt</h3>
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">New credit given</dt><dd class="font-mono">{{ $money($sum['debt']['new_credit']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Repaid</dt><dd class="font-mono">{{ $money($sum['debt']['repaid']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Cancelled by voided / returned sales</dt><dd class="font-mono">{{ $money($sum['debt']['written_off_voided_sale']) }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Written off as bad debt</dt><dd class="font-mono">{{ $money($sum['debt']['written_off_bad_debt']) }}</dd></div>
                <div class="flex justify-between border-t border-gray-200 pt-2 font-semibold dark:border-gray-700"><dt>Still owed at period end</dt><dd class="font-mono">{{ $money($sum['debt']['outstanding']) }}</dd></div>
            </dl>
        </div>

        <div class="{{ $card }}">
            <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Stock, counts &amp; checks</h3>
            <dl class="mt-3 space-y-2 text-sm">
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Closing stock ({{ $qty($sum['stock']['closing_units']) }} units)</dt><dd class="font-mono">{{ $money($sum['stock']['closing_value']) }}</dd></div>
                @if (($sum['stock']['negative_closing_products'] ?? 0) > 0)
                    <div class="flex justify-between text-warning-600 dark:text-warning-400"><dt>Products ending below zero</dt><dd class="font-mono">{{ $sum['stock']['negative_closing_products'] }}</dd></div>
                @endif
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Count differences awaiting a decision</dt><dd class="font-mono">{{ $sum['counts']['stock_take_pending'] + $sum['counts']['legacy_discrepancies'] }}</dd></div>
                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Data problems / warnings</dt><dd class="font-mono">{{ $sum['health']['problems'] }} / {{ $sum['health']['warnings'] }}</dd></div>
            </dl>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Stock value: {{ $sum['stock']['value_basis'] }}.</p>
        </div>
    </div>

    {{-- H. Data health (shown early: it says how far to trust the rest) --}}
    <div class="{{ $card }}">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Data health</h3>
        <ul class="mt-3 space-y-1 text-sm">
            @foreach ($s['health'] as $check)
                <li class="{{ $severityClass[$check['severity']] ?? '' }}">
                    {{ $check['severity'] === 'ok' ? '✓' : '!' }} {{ $check['label'] }}
                    @if ($check['key'] === 'unexplained_stock' && ($countFromHealth ?? null) === 'count')
                        <button type="button" wire:click="countUnexplained" wire:loading.attr="disabled"
                            wire:confirm="Add these products to a count at this branch? Anyone who counts here can pick them up."
                            class="ml-2 rounded-md bg-primary-600 px-2 py-0.5 text-xs font-semibold text-white hover:bg-primary-500 disabled:opacity-50">
                            Count these products
                        </button>
                    @elseif ($check['key'] === 'unexplained_stock' && ($countFromHealth ?? null) === 'turn_on')
                        <span class="ml-2 text-xs text-gray-500 dark:text-gray-400">Turn on Stock Take to count from here.</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    {{-- G. Red flags --}}
    @php $flags = $s['red_flags']; @endphp
    <div class="{{ $card }}">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Red flags</h3>
        <dl class="mt-3 space-y-2 text-sm">
            <div class="flex justify-between"><dt>Voids and returns</dt><dd class="font-mono">{{ $flags['reversals']['count'] }} · {{ $money($flags['reversals']['total']) }}</dd></div>
            <div class="flex justify-between"><dt>Sold below cost</dt><dd class="font-mono">{{ $flags['below_cost']['count'] }} lines · {{ $money($flags['below_cost']['total']) }} lost</dd></div>
            <div class="flex justify-between"><dt>Sales synced over an hour late</dt><dd class="font-mono">{{ $flags['late_syncs']['count'] }}</dd></div>
            <div class="flex justify-between"><dt>Stock adjusted by hand</dt><dd class="font-mono">{{ $flags['manual_adjustments']['count'] }} ({{ $qty($flags['manual_adjustments']['units']) }} units)</dd></div>
            <div class="flex justify-between"><dt>Old Inventory Count corrections (approved by nobody: {{ $flags['legacy_count_adjustments']['approved_by_nobody'] }})</dt><dd class="font-mono">{{ $flags['legacy_count_adjustments']['count'] }} ({{ $qty($flags['legacy_count_adjustments']['units']) }} units)</dd></div>
            @isset ($flags['record_repairs'])
                <div class="flex justify-between"><dt>Record repairs (fixing records, not a count)</dt><dd class="font-mono">{{ $flags['record_repairs']['count'] }} ({{ $qty($flags['record_repairs']['units']) }} units)</dd></div>
            @endisset
            @isset ($flags['own_count_approvals'])
                <div class="flex justify-between {{ $flags['own_count_approvals']['count'] > 0 ? 'text-danger-600 dark:text-danger-400' : '' }}"><dt>Counts approved by the person who counted them</dt><dd class="font-mono">{{ $flags['own_count_approvals']['count'] }} ({{ $qty($flags['own_count_approvals']['units']) }} units)</dd></div>
            @endisset
            <div class="flex justify-between"><dt>Picker part-payments not yet counted as cash</dt><dd class="font-mono">{{ $flags['unfinished_picker_payments']['count'] }} · {{ $money($flags['unfinished_picker_payments']['total']) }}</dd></div>
        </dl>

        @if ($flags['reversals']['items'] !== [])
            <h4 class="mt-4 text-xs font-semibold uppercase text-gray-500">Voids and returns</h4>
            <table class="mt-1 w-full"><thead><tr><th class="{{ $th }}">Day</th><th class="{{ $th }}">Sale</th><th class="{{ $th }}">Type</th><th class="{{ $th }}">By</th><th class="{{ $th }}">Mins after sale</th><th class="{{ $th }}">Reason</th><th class="{{ $th }} text-right">Amount</th></tr></thead><tbody>
                @foreach ($flags['reversals']['items'] as $r)
                    <tr class="border-t border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $day($r['date']) }}</td><td class="{{ $td }}">{{ $r['sale'] }}</td><td class="{{ $td }}">{{ $r['type'] }}</td><td class="{{ $td }}">{{ $r['by'] ?? '—' }}</td><td class="{{ $td }}">{{ $r['minutes_after_sale'] ?? '—' }}</td><td class="{{ $td }}">{{ $r['reason'] }}</td><td class="{{ $num }}">{{ $money($r['amount']) }}</td></tr>
                @endforeach
            </tbody></table>
        @endif

        @if ($flags['below_cost']['items'] !== [])
            <h4 class="mt-4 text-xs font-semibold uppercase text-gray-500">Sold below cost</h4>
            <table class="mt-1 w-full"><thead><tr><th class="{{ $th }}">Day</th><th class="{{ $th }}">Sale</th><th class="{{ $th }}">Product</th><th class="{{ $th }}">By</th><th class="{{ $th }} text-right">Sold for</th><th class="{{ $th }} text-right">Cost</th><th class="{{ $th }} text-right">Loss</th></tr></thead><tbody>
                @foreach ($flags['below_cost']['items'] as $l)
                    <tr class="border-t border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $day($l['date']) }}</td><td class="{{ $td }}">{{ $l['sale'] }}</td><td class="{{ $td }}">{{ $l['product'] }} × {{ $qty($l['quantity']) }}</td><td class="{{ $td }}">{{ $l['by'] ?? '—' }}</td><td class="{{ $num }}">{{ $money($l['sold_for']) }}</td><td class="{{ $num }}">{{ $money($l['cost']) }}</td><td class="{{ $num }}">{{ $money($l['loss']) }}</td></tr>
                @endforeach
            </tbody></table>
        @endif

        @foreach (['manual_adjustments' => 'Stock adjusted by hand', 'legacy_count_adjustments' => 'Old Inventory Count corrections', 'record_repairs' => 'Record repairs (not counts)', 'own_count_approvals' => 'Counts approved by the person who counted them'] as $key => $title)
            @if (($flags[$key]['items'] ?? []) !== [])
                <h4 class="mt-4 text-xs font-semibold uppercase text-gray-500">{{ $title }}</h4>
                <table class="mt-1 w-full"><thead><tr><th class="{{ $th }}">Day</th><th class="{{ $th }}">Product</th><th class="{{ $th }}">By</th><th class="{{ $th }}">Note</th><th class="{{ $th }} text-right">Units</th></tr></thead><tbody>
                    @foreach ($flags[$key]['items'] as $m)
                        <tr class="border-t border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $day($m['date']) }}</td><td class="{{ $td }}">{{ $m['product'] }}</td><td class="{{ $td }}">{{ $m['by'] ?? (($m['approved_by_nobody'] ?? false) ? 'nobody (automatic)' : '—') }}</td><td class="{{ $td }}">{{ $m['description'] ?? $m['reason'] }}</td><td class="{{ $num }}">{{ $qty($m['quantity']) }}</td></tr>
                    @endforeach
                </tbody></table>
            @endif
        @endforeach

        @if ($flags['unfinished_picker_payments']['items'] !== [])
            <h4 class="mt-4 text-xs font-semibold uppercase text-gray-500">Picker part-payments not yet counted as cash</h4>
            <table class="mt-1 w-full"><thead><tr><th class="{{ $th }}">Picker</th><th class="{{ $th }}">Product</th><th class="{{ $th }}">Taken by</th><th class="{{ $th }}">How</th><th class="{{ $th }} text-right">Banked</th></tr></thead><tbody>
                @foreach ($flags['unfinished_picker_payments']['items'] as $p)
                    <tr class="border-t border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $p['picker'] }}</td><td class="{{ $td }}">{{ $p['product'] }}</td><td class="{{ $td }}">{{ implode(', ', $p['collected_by']) }}</td><td class="{{ $td }}">{{ implode(', ', $p['methods']) }}</td><td class="{{ $num }}">{{ $money($p['banked']) }}</td></tr>
                @endforeach
            </tbody></table>
        @endif
    </div>

    {{-- C. Sales per day --}}
    <div class="{{ $card }} overflow-x-auto">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Shop sales per day</h3>
        <table class="mt-3 w-full">
            <thead><tr><th class="{{ $th }}">Day</th><th class="{{ $th }} text-right">Sales</th><th class="{{ $th }} text-right">Total</th><th class="{{ $th }} text-right">Cash</th><th class="{{ $th }} text-right">Transfer</th><th class="{{ $th }} text-right">POS card</th><th class="{{ $th }} text-right">Debt</th><th class="{{ $th }} text-right">Voided</th></tr></thead>
            <tbody>
                @foreach ($s['sales_days']['days'] as $d)
                    <tr class="border-t border-gray-100 dark:border-gray-800">
                        <td class="{{ $td }}">{{ $day($d['date']) }}</td><td class="{{ $num }}">{{ $d['sales'] }}</td><td class="{{ $num }}">{{ $money($d['total']) }}</td>
                        <td class="{{ $num }}">{{ $money($d['cash']) }}</td><td class="{{ $num }}">{{ $money($d['bank_transfer']) }}</td><td class="{{ $num }}">{{ $money($d['card']) }}</td><td class="{{ $num }}">{{ $money($d['debt']) }}</td>
                        <td class="{{ $num }}">{{ $d['voided'] ?: '' }}</td>
                    </tr>
                @endforeach
                @php $t = $s['sales_days']['totals']; @endphp
                <tr class="border-t-2 border-gray-300 font-semibold dark:border-gray-600">
                    <td class="{{ $td }}">Total</td><td class="{{ $num }}">{{ $t['sales'] }}</td><td class="{{ $num }}">{{ $money($t['total']) }}</td><td class="{{ $num }}">{{ $money($t['cash']) }}</td><td class="{{ $num }}">{{ $money($t['bank_transfer']) }}</td><td class="{{ $num }}">{{ $money($t['card']) }}</td><td class="{{ $num }}">{{ $money($t['debt']) }}</td><td class="{{ $num }}">{{ $t['voided'] }}</td>
                </tr>
            </tbody>
        </table>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Total is what customers were charged on sales that stand. Cash is after change; split sales are counted in their parts.</p>
    </div>

    {{-- D. Cash per day --}}
    <div class="{{ $card }} overflow-x-auto">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Cash per day</h3>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
            Still owed when the period began: {{ $money($s['cash_days']['brought_forward']) }}.
            "Cash book" is what staff copied in from the paper book, without seeing the system's figure.
            A day is flagged when the system, the handovers and the confirmations disagree
            ({{ $s['cash_days']['totals']['days_disagreeing'] ?? 0 }} day(s)) — normal when cash is handed over the next day; "still owed" shows whether it caught up.
        </p>
        <table class="mt-3 w-full">
            <thead><tr>
                <th class="{{ $th }}">Day</th>
                <th class="{{ $th }} text-right">System expected</th>
                <th class="{{ $th }} text-right">Cash book</th>
                <th class="{{ $th }} text-right">Recorded live</th>
                <th class="{{ $th }} text-right">Confirmed</th>
                <th class="{{ $th }} text-right">Still owed</th>
                <th class="{{ $th }}">Agree?</th>
            </tr></thead>
            <tbody>
                @foreach ($s['cash_days']['days'] as $d)
                    @php
                        $book = (float) ($d['book'] ?? 0);
                        $live = round((float) $d['recorded'] - $book, 2);
                        $disagrees = $d['disagrees'] ?? [];
                    @endphp
                    <tr class="border-t border-gray-100 dark:border-gray-800 {{ $disagrees !== [] ? 'bg-warning-50/50 dark:bg-warning-400/5' : '' }}">
                        <td class="{{ $td }}">{{ $day($d['date']) }}</td>
                        <td class="{{ $num }}">{{ $money($d['expected']) }}</td>
                        <td class="{{ $num }}">
                            {{ ($d['book_handovers'] ?? 0) > 0 ? $money($book) : '—' }}
                            @if (($d['book_pending_handovers'] ?? 0) > 0)
                                <span class="block text-xs text-warning-600 dark:text-warning-400">{{ $money($d['book_pending']) }} awaiting owner</span>
                            @endif
                        </td>
                        <td class="{{ $num }}">{{ ($d['live_handovers'] ?? $d['handovers']) > 0 ? $money($live) : '—' }}</td>
                        <td class="{{ $num }}">{{ $money($d['confirmed']) }}</td>
                        <td class="{{ $num }}">{{ $money($d['owed_running']) }}</td>
                        <td class="{{ $td }} text-xs">
                            @if ($disagrees === [])
                                <span class="text-success-600 dark:text-success-400">✓</span>
                            @else
                                <span class="text-warning-600 dark:text-warning-400">
                                    {{ collect($disagrees)->map(fn ($k) => $k === 'expected_vs_recorded' ? 'handed over ≠ expected' : 'not all confirmed')->implode('; ') }}
                                </span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- E. Debtors --}}
    <div class="{{ $card }} overflow-x-auto">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Who owes money at the end of the period</h3>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
            By age of the oldest unpaid credit:
            @foreach ($s['debtors']['buckets'] as $bucket => $amount)
                {{ str_replace(['_', 'over '], ['–', 'over '], str_starts_with($bucket, 'over_') ? 'over '.substr($bucket, 5) : $bucket) }} days {{ $money($amount) }}@if (! $loop->last) · @endif
            @endforeach
        </p>
        @if ($s['debtors']['debtors'] === [])
            <p class="mt-3 text-sm text-gray-500">Nobody owes this branch anything.</p>
        @else
            <table class="mt-3 w-full">
                <thead><tr><th class="{{ $th }}">Customer</th><th class="{{ $th }}">Phone</th><th class="{{ $th }}">Oldest unpaid</th><th class="{{ $th }} text-right">Days</th><th class="{{ $th }}">Last paid</th><th class="{{ $th }} text-right">Owes</th></tr></thead>
                <tbody>
                    @foreach ($s['debtors']['debtors'] as $d)
                        <tr class="border-t border-gray-100 dark:border-gray-800">
                            <td class="{{ $td }}">{{ $d['name'] }}</td><td class="{{ $td }}">{{ $d['phone'] ?? '—' }}</td><td class="{{ $td }}">{{ $d['oldest_unpaid_at'] ? $day($d['oldest_unpaid_at']) : '—' }}</td><td class="{{ $num }}">{{ $d['days_oldest'] }}</td><td class="{{ $td }}">{{ $d['last_payment_at'] ? $day($d['last_payment_at']) : 'never' }}</td><td class="{{ $num }}">{{ $money($d['outstanding']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- F. Expenses --}}
    <div class="{{ $card }} overflow-x-auto">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Expenses</h3>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Spent from the till {{ $money($s['expenses']['till_total']) }} · paid from accounts {{ $money($s['expenses']['other_total']) }}</p>
        @if ($s['expenses']['till'] !== [] || $s['expenses']['other'] !== [])
            <table class="mt-3 w-full">
                <thead><tr><th class="{{ $th }}">Day</th><th class="{{ $th }}">From</th><th class="{{ $th }}">What for</th><th class="{{ $th }} text-right">Amount</th></tr></thead>
                <tbody>
                    @foreach ($s['expenses']['till'] as $e)
                        <tr class="border-t border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $day($e['date']) }}</td><td class="{{ $td }}">Till ({{ $e['by'] ?? '—' }})</td><td class="{{ $td }}">{{ $e['reason'] }}</td><td class="{{ $num }}">{{ $money($e['amount']) }}</td></tr>
                    @endforeach
                    @foreach ($s['expenses']['other'] as $e)
                        <tr class="border-t border-gray-100 dark:border-gray-800"><td class="{{ $td }}">{{ $e['date'] ? $day($e['date']) : '—' }}</td><td class="{{ $td }}">Accounts</td><td class="{{ $td }}">{{ $e['description'] ?? $e['category'] }}</td><td class="{{ $num }}">{{ $money($e['amount']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- B. Stock per product --}}
    @php $st = $s['stock']; @endphp
    <div class="{{ $card }} overflow-x-auto">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Stock per product ({{ $st['totals']['products'] }})</h3>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Opening + every movement = closing. Worked back from today's stock through the movement history.</p>
        <table class="mt-3 w-full">
            <thead><tr>
                <th class="{{ $th }}">Product</th><th class="{{ $th }} text-right">Opening</th><th class="{{ $th }} text-right">Received</th><th class="{{ $th }} text-right">Moved in / out</th><th class="{{ $th }} text-right">Sold</th><th class="{{ $th }} text-right">Returned</th><th class="{{ $th }} text-right">Pickings out / back</th><th class="{{ $th }} text-right">Adjusted</th><th class="{{ $th }} text-right">Closing</th><th class="{{ $th }}">Last count</th>
            </tr></thead>
            <tbody>
                @foreach ($st['rows'] as $r)
                    @php $adjusted = $r['adjusted_count'] + $r['adjusted_manual'] + $r['adjusted_legacy_count'] + $r['other']; @endphp
                    <tr class="border-t border-gray-100 dark:border-gray-800">
                        <td class="{{ $td }}">{{ $r['name'] }}</td>
                        <td class="{{ $num }} {{ $r['opening'] < 0 ? 'text-danger-600' : '' }}">{{ $qty($r['opening']) }}</td>
                        <td class="{{ $num }}">{{ $qty($r['received']) }}</td>
                        <td class="{{ $num }}">{{ $qty($r['transfer_in']) }} / {{ $qty($r['transfer_out']) }}</td>
                        <td class="{{ $num }}">{{ $qty($r['sold']) }}</td>
                        <td class="{{ $num }}">{{ $qty($r['returned']) }}</td>
                        <td class="{{ $num }}">{{ $qty($r['picking_out']) }} / {{ $qty($r['picking_back']) }}</td>
                        <td class="{{ $num }}">{{ $qty($adjusted) }}</td>
                        <td class="{{ $num }} font-semibold">{{ $qty($r['closing']) }}</td>
                        <td class="{{ $td }}">
                            @if ($r['last_count'])
                                {{ $day($r['last_count']['date']) }}: {{ $qty($r['last_count']['counted']) }}@if ($r['last_count']['variance'] !== null && (float) $r['last_count']['variance'] != 0) ({{ (float) $r['last_count']['variance'] > 0 ? '+' : '' }}{{ $qty($r['last_count']['variance']) }})@endif
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
