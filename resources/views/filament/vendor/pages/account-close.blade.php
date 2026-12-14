{{--
    The Account Close, on screen.

    Two columns, one question: the value that left the shelf against every place
    that value could have gone. What does not appear on the right is the gap,
    and because card, transfer and credit sit on both sides and cancel, the only
    thing that can actually be missing is cash.

    The stock check sits underneath rather than beside, because it answers a
    different question and must not be read as part of the money. A cash
    reconciliation balances perfectly when goods walk out unrecorded — expected
    cash is worked out from records that were never made — so counting the goods
    is the only thing that sees it.
--}}
<x-filament-panels::page>

    {{ $this->form }}

    @if (! $store || ! $view)
        <div class="mt-6 rounded-xl bg-warning-50 p-4 text-sm text-warning-800 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-300">
            Pick a branch to close. Nothing here applies to a whole business at once — stock sits on a shelf and cash is held by a person, both at a place.
        </div>
    @else
        @php
            $balance  = $view['balance'];
            $check    = $view['checkmate'];
            $subs     = $view['submissions'];
            $variance = $view['count_variance'];
            $opening  = $view['opening'];
            $procure  = $view['procurement'];
            $movement = $view['stock_movement'];
            $gap      = (float) $balance['shortage'];
            // Sign before the symbol — "₦-5,000.00" reads as a typo.
            $money    = fn ($v) => ((float) $v < 0 ? '-₦' : '₦') . number_format(abs((float) $v), 2);
        @endphp

        {{-- The number the whole page is about. --}}
        <div class="fi-section mt-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ $gap < -0.009 ? 'Overage' : 'Shortage' }} — {{ $store->name }},
                {{ \App\Support\Pos\BusinessDate::periodStartDate($period['from'], 'd M Y') }} to {{ \App\Support\Pos\BusinessDate::periodEndDate($period['to'], 'd M Y') }}
            </p>
            <p @class([
                'mt-1 text-4xl font-bold tracking-tight',
                'text-danger-600 dark:text-danger-400' => $gap > 0.009,
                'text-success-600 dark:text-success-400' => $gap <= 0.009,
            ])>{{ $money(abs($gap)) }}</p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                @if ($gap > 0.009)
                    Value sold that has not turned up anywhere on the right. Only cash can actually go missing — everything else appears on both sides and cancels.
                @elseif ($gap < -0.009)
                    More came back than the tills took. Worth explaining before this is closed.
                @else
                    Every naira sold is accounted for on the right.
                @endif
            </p>
        </div>

        @unless ($check['agrees'])
            <div class="mt-4 rounded-xl bg-danger-50 p-4 text-sm text-danger-800 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-300">
                <p class="font-semibold">These two sides do not reduce to the cash gap.</p>
                <p class="mt-1">
                    The balance shows {{ $money($gap) }}; Checkmate's cash reconciliation shows
                    {{ $money($check['cash_shortage']) }}, a difference of {{ $money($check['difference']) }}.
                    Something upstream is not what this arithmetic assumes — do not put this figure to anybody until it is understood.
                </p>
            </div>
        @endunless

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            {{-- LEFT --}}
            <div class="fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Value sold</h3>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Charged to customers</dt><dd class="font-mono">{{ $money($balance['gross_sales']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Refunded</dt><dd class="font-mono">({{ $money($balance['refunds']) }})</dd></div>
                    <div class="flex justify-between border-t border-gray-200 pt-2 text-base font-semibold dark:border-gray-700"><dt>Value sold</dt><dd class="font-mono">{{ $money($balance['value_sold']) }}</dd></div>
                </dl>
                {{-- Said here because somebody will compare this against the
                     trading report within a week and think one of them is broken. --}}
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    What the customer actually paid, VAT included, across every tender, from this branch's till only. The trading reports exclude VAT because it is collected for the government rather than earned — but the till took it and somebody has to hand it over.
                </p>
            </div>

            {{-- RIGHT --}}
            <div class="fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Where that value went</h3>
                <dl class="mt-3 space-y-2 text-sm">
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Cash handed over &amp; confirmed</dt><dd class="font-mono">{{ $money($balance['submitted_total']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Spent from the till, declared</dt><dd class="font-mono">{{ $money($balance['till_expenses']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Card</dt><dd class="font-mono">{{ $money($balance['card']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Transfer</dt><dd class="font-mono">{{ $money($balance['bank_transfer']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Left on credit</dt><dd class="font-mono">{{ $money($balance['period_debt']) }}</dd></div>
                    <div class="flex justify-between border-t border-gray-200 pt-2 text-base font-semibold dark:border-gray-700"><dt>Accounted for</dt><dd class="font-mono">{{ $money($balance['right_total']) }}</dd></div>
                </dl>
            </div>
        </div>

        @if ($subs['pending'] > 0.009 || $subs['disputed'] > 0.009)
            <div class="mt-4 rounded-xl bg-warning-50 p-4 text-sm text-warning-800 ring-1 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-300">
                <p class="font-semibold">Not every handover is settled.</p>
                <ul class="mt-1 list-inside list-disc">
                    @if ($subs['pending'] > 0.009)
                        <li>{{ $money($subs['pending']) }} handed over, still waiting on a receiver.</li>
                    @endif
                    @if ($subs['disputed'] > 0.009)
                        <li>{{ $money($subs['disputed']) }} disputed between two people.</li>
                    @endif
                </ul>
                <p class="mt-1">Neither counts as accounted for, so both are sitting inside the shortage above. You can still close — but close knowing it.</p>
            </div>
        @endif

        {{-- Goods, at cost, on the left; handovers, in money, on the right.
             Deliberately below the balance and visually separate, because this
             block is valued at COST and the balance above is in selling price.
             Anyone adding a figure from one to a figure from the other gets a
             meaningless number, so the labels say "at cost" on every total. --}}
        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <div class="fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">What happened to the goods</h3>

                <table class="mt-3 w-full text-sm">
                    <thead>
                        <tr class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <th class="py-1 text-left"></th>
                            <th class="py-1 text-right">At cost</th>
                            <th class="py-1 text-right">At selling price</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="py-1.5 text-gray-500 dark:text-gray-400">Opening stock{{ $movement['opening_units'] ? ' (' . $movement['opening_units'] . ' units)' : '' }}</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['opening_value']) }}</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['opening_selling']) }}</td>
                        </tr>
                        <tr>
                            <td class="py-1.5 text-gray-500 dark:text-gray-400">Stock sent to this branch ({{ $movement['purchases_count'] }})</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['purchases_value']) }}</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['purchases_selling']) }}</td>
                        </tr>
                        <tr class="border-t border-gray-200 font-semibold dark:border-gray-700">
                            <td class="py-1.5">Available to sell</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['available_value']) }}</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['available_selling']) }}</td>
                        </tr>
                        <tr>
                            <td class="py-1.5 text-gray-500 dark:text-gray-400">Closing stock{{ $movement['closing_units'] ? ' (' . $movement['closing_units'] . ' units)' : '' }}</td>
                            <td class="py-1.5 text-right font-mono">({{ $money($movement['closing_value']) }})</td>
                            <td class="py-1.5 text-right font-mono">({{ $money($movement['closing_selling']) }})</td>
                        </tr>
                        <tr class="border-t border-gray-200 text-base font-semibold dark:border-gray-700">
                            <td class="py-1.5">Left the shelf</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['left_at_cost']) }}</td>
                            <td class="py-1.5 text-right font-mono">{{ $money($movement['left_at_selling']) }}</td>
                        </tr>
                    </tbody>
                </table>

                @unless ($movement['available'])
                    <p class="mt-3 rounded-lg bg-warning-50 p-2 text-xs text-warning-800 dark:bg-warning-400/10 dark:text-warning-300">
                        Both an opening and a closing count are needed before "left the shelf" means anything. Without them this is only part of the picture.
                    </p>
                @endunless

                @if ($movement['uncosted_lines'] > 0 || $movement['unpriced_lines'] > 0)
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        @if ($movement['uncosted_lines'] > 0)
                            {{ $movement['uncosted_lines'] }} counted line(s) have no cost price,
                        @endif
                        @if ($movement['unpriced_lines'] > 0)
                            {{ $movement['unpriced_lines'] }} have no selling price,
                        @endif
                        so they are left out of that column rather than counted as worth nothing. Those totals are understated.
                    </p>
                @endif

                {{-- The question this answers is "why is my closing stock so
                     small", and the answer is almost always that the count
                     covered part of the shelf. Shown as a comparison rather
                     than a warning, because a partial count is legitimate — it
                     just must not look like a total one. --}}
                @php $rec = $movement['on_record']; @endphp
                <div class="mt-3 rounded-lg bg-gray-50 p-3 text-xs dark:bg-gray-800/50">
                    <p class="font-medium text-gray-700 dark:text-gray-200">How much of the shelf this count covered</p>
                    <p class="mt-1 text-gray-600 dark:text-gray-300">
                        The closing count covers
                        <strong>{{ number_format($movement['closing_products']) }}</strong>
                        product(s), {{ \App\Support\Quantity::display($movement['closing_units']) }} units.
                        The branch's records show
                        <strong>{{ number_format($rec['products']) }}</strong>
                        product(s) on hand, {{ \App\Support\Quantity::display($rec['units']) }} units,
                        worth {{ $money($rec['selling']) }} at selling price
                        ({{ $money($rec['cost']) }} at cost).
                    </p>
                    @if ($movement['closing_products'] > 0 && $movement['closing_products'] < $rec['products'])
                        <p class="mt-1 text-warning-700 dark:text-warning-400">
                            Anything not counted is not in the closing value above, so "left the shelf" is overstated by whatever those products are worth. Count the rest, or read this as covering only what was counted.
                        </p>
                    @endif
                    <p class="mt-1 text-gray-500 dark:text-gray-400">
                        The records are what the count is there to check, so the two are meant to be read against each other — never added together.
                    </p>
                </div>

                {{-- Said plainly, because "left the shelf at selling price"
                     sitting near "value sold" invites exactly the subtraction
                     that produces a fake profit figure. --}}
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ $movement['basis'] }}</p>

                @if (! empty($movement['purchases']))
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <th class="py-2">Arrived</th>
                                    <th class="py-2">Reference</th>
                                    <th class="py-2">Supplier</th>
                                    <th class="py-2">Recorded by</th>
                                    <th class="py-2">Approved by</th>
                                    <th class="py-2 text-right">Cost</th>
                                    <th class="py-2 text-right">Retail</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($movement['purchases'] as $p)
                                    <tr class="border-t border-gray-100 dark:border-gray-800">
                                        <td class="py-2 whitespace-nowrap">
                                            {{ $p['date'] }}
                                            @if ($p['raised'] && $p['raised'] !== $p['date'])
                                                <span class="block text-[10px] text-gray-400 dark:text-gray-500">raised {{ $p['raised'] }}</span>
                                            @endif
                                        </td>
                                        <td class="py-2 font-mono text-xs">
                                            {{ $p['reference'] }}
                                            @if ($p['paid_cash'])
                                                <span class="ml-1 rounded bg-warning-100 px-1 text-[10px] text-warning-800 dark:bg-warning-400/20 dark:text-warning-300" title="Paid in cash — if it came out of this till it should also be a declared till expense on the money side">cash</span>
                                            @endif
                                        </td>
                                        <td class="py-2">{{ $p['supplier'] }}</td>
                                        <td class="py-2">{{ $p['recorded_by'] }}</td>
                                        <td class="py-2">{{ $p['approved_by'] }}</td>
                                        <td class="py-2 text-right font-mono">{{ $money($p['amount']) }}</td>
                                        <td class="py-2 text-right font-mono">{{ $money($p['selling']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="fi-section rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Money handed over in this period</h3>

                @if (empty($subs['rows']))
                    <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                        Nobody handed any cash over in this period. If the tills took cash, all of it is still out there.
                    </p>
                @else
                    <div class="mt-3 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <th class="py-2">Date</th>
                                    <th class="py-2">From</th>
                                    <th class="py-2">To</th>
                                    <th class="py-2">Status</th>
                                    <th class="py-2 text-right">Amount</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($subs['rows'] as $s)
                                    <tr class="border-t border-gray-100 dark:border-gray-800">
                                        <td class="py-2 whitespace-nowrap">{{ $s['date'] }}</td>
                                        <td class="py-2">{{ $s['from'] }}</td>
                                        <td class="py-2">{{ $s['to'] }}</td>
                                        <td class="py-2">
                                            <span @class([
                                                'rounded px-1.5 py-0.5 text-xs',
                                                'bg-success-100 text-success-800 dark:bg-success-400/20 dark:text-success-300' => $s['counts'],
                                                'bg-warning-100 text-warning-800 dark:bg-warning-400/20 dark:text-warning-300' => ! $s['counts'],
                                            ])>{{ str_replace('_', ' ', $s['status']) }}</span>
                                        </td>
                                        <td @class(['py-2 text-right font-mono', 'text-gray-400 dark:text-gray-500' => ! $s['counts']])>{{ $money($s['amount']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <dl class="mt-3 space-y-2 border-t border-gray-200 pt-3 text-sm dark:border-gray-700">
                        <div class="flex justify-between font-semibold"><dt>Confirmed — counts on the right above</dt><dd class="font-mono">{{ $money($subs['confirmed']) }}</dd></div>
                        @if ($subs['pending'] > 0.009)
                            <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Still waiting on a receiver</dt><dd class="font-mono">{{ $money($subs['pending']) }}</dd></div>
                        @endif
                        @if ($subs['disputed'] > 0.009)
                            <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Disputed</dt><dd class="font-mono">{{ $money($subs['disputed']) }}</dd></div>
                        @endif
                    </dl>

                    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                        Only confirmed handovers count as accounted for. Anything pending or disputed is real money that has moved and is still sitting inside the shortage at the top.
                    </p>
                @endif
            </div>
        </div>

        {{-- The independent signal. Deliberately below the money and visually
             separate: it is not part of the balance and must never be added to it. --}}
        <div class="fi-section mt-4 rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Stock</h3>

            {{-- Always shown, count or no count. "Where is the stock I bought?"
                 is the first thing somebody asks this screen, and answering it
                 only once a closing count exists makes a real delivery look
                 like it was never recorded anywhere. --}}
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                <span class="font-medium text-gray-700 dark:text-gray-200">Received this period:</span>
                {{ $procure['units_received'] }} units
                across {{ $procure['batches'] }} {{ $procure['batches'] === 1 ? 'delivery' : 'deliveries' }}.
            </p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                Units, not money. Stock is paid for from the business account, not from this till, so
                it does not belong on either side above — counting its cost as money out would invent
                a shortage the same size. What it cost is on the Store Settlement page. Here it only
                raises how much the shelf should be holding.
            </p>

            {{-- The two figures the whole stock side exists to produce, said
                 first and in the same terms: each count's own counted quantity
                 at each product's own selling price, summed. --}}
            <div class="mt-3 grid gap-4 sm:grid-cols-2">
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800/50">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Opening stock, at selling price</p>
                    <p class="mt-1 font-mono text-2xl font-bold text-gray-800 dark:text-gray-100">{{ $money($movement['opening_selling']) }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        @if ($opening['count_id'])
                            {{ \App\Support\Quantity::display($movement['opening_units']) }} units over {{ number_format($movement['opening_products']) }} product(s)
                            · {{ $opening['carried'] ? 'carried forward from the last close' : 'chosen' }}
                        @else
                            No opening count selected
                        @endif
                    </p>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-800/50">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Closing stock, at selling price</p>
                    <p class="mt-1 font-mono text-2xl font-bold text-gray-800 dark:text-gray-100">{{ $money($movement['closing_selling']) }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        @if ($view['closing'])
                            {{ \App\Support\Quantity::display($movement['closing_units']) }} units over {{ number_format($movement['closing_products']) }} product(s)
                        @else
                            No closing count selected
                        @endif
                    </p>
                </div>
            </div>

            @if (! $variance['available'])
                <p class="mt-3 rounded-lg bg-warning-50 p-3 text-sm text-warning-800 dark:bg-warning-400/10 dark:text-warning-300">
                    {{ $variance['reason'] ?? 'No closing count selected.' }}
                    A period closed on the money alone has only checked the half that balances whether or not goods left the shelf unrecorded.
                </p>
            @else
                <div class="mt-3 grid gap-4 sm:grid-cols-3">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Unexplained, at selling price</p>
                        <p @class([
                            'mt-1 font-mono text-2xl font-bold',
                            'text-danger-600 dark:text-danger-400' => $variance['unexplained_at_selling'] > 0.009,
                            'text-success-600 dark:text-success-400' => $variance['unexplained_at_selling'] <= 0.009,
                        ])>{{ $money($variance['unexplained_at_selling']) }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $variance['unexplained_units'] }} units</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Gap before accounted movements</p>
                        <p class="mt-1 font-mono text-2xl font-bold text-gray-700 dark:text-gray-200">{{ $money($variance['at_selling']) }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $variance['units'] }} units</p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Opened with</p>
                        <p class="mt-1 font-mono text-2xl font-bold text-gray-700 dark:text-gray-200">{{ $opening['units'] }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            units, {{ $opening['carried'] ? 'carried forward' : 'chosen' }} · {{ $procure['units_received'] }} received in period
                        </p>
                    </div>
                </div>

                {{-- The label is not decoration. Recorded sales is the exact
                     number; this is a flag, and presenting it as a truth is how
                     somebody gets accused over a discount. --}}
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ $variance['basis'] }}</p>

                @if (($variance['missing_from_opening'] ?? 0) > 0)
                    <p class="mt-1 text-xs text-warning-700 dark:text-warning-400">
                        {{ $variance['missing_from_opening'] }} product(s) on the closing count were not on the opening count, so they are treated as starting the period at zero. If the branch actually held some, those lines will read as short by whatever it had.
                    </p>
                @endif

                @if ($variance['unexplained_units'] !== $variance['units'])
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        The two figures differ because stock moved for recorded reasons that are neither a sale nor a delivery — a transfer to another branch, a picking, an adjustment. Those are not missing.
                    </p>
                @endif

                @if (! empty($variance['top_offenders']))
                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <th class="py-2">Product</th>
                                    <th class="py-2 text-right">Opening</th>
                                    <th class="py-2 text-right">In</th>
                                    <th class="py-2 text-right">Sold</th>
                                    <th class="py-2 text-right">Other</th>
                                    <th class="py-2 text-right">Expected</th>
                                    <th class="py-2 text-right">Counted</th>
                                    <th class="py-2 text-right">Short by</th>
                                    <th class="py-2 text-right">At selling</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($variance['top_offenders'] as $row)
                                    <tr class="border-t border-gray-100 dark:border-gray-800">
                                        <td class="py-2">
                                            {{ $row['product'] }}
                                            @unless ($row['in_opening'])
                                                <span class="ml-1 rounded bg-warning-100 px-1 text-[10px] text-warning-800 dark:bg-warning-400/20 dark:text-warning-300" title="This product was not on the opening count, so its opening is assumed to be zero">no opening</span>
                                            @endunless
                                        </td>
                                        <td class="py-2 text-right font-mono">{{ $row['opening'] }}</td>
                                        <td class="py-2 text-right font-mono">{{ $row['received'] }}</td>
                                        <td class="py-2 text-right font-mono">{{ $row['sold'] }}</td>
                                        <td class="py-2 text-right font-mono">{{ $row['other_moves'] ?: '—' }}</td>
                                        <td class="py-2 text-right font-mono">{{ $row['expected'] }}</td>
                                        <td class="py-2 text-right font-mono">{{ $row['counted'] }}</td>
                                        <td @class(['py-2 text-right font-mono', 'text-danger-600 dark:text-danger-400' => $row['variance'] > 0])>{{ $row['variance'] }}</td>
                                        <td class="py-2 text-right font-mono">{{ $money($row['at_selling']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </div>

        @unless ($canClose)
            <div class="mt-4 rounded-xl bg-gray-50 p-4 text-sm text-gray-600 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:text-gray-400 dark:ring-white/10">
                You can read this, but closing a period is a separate permission from confirming cash and from anything that edits a sale. Somebody who can both move the money and declare it settled is not being checked by anybody.
            </div>
        @endunless

        {{-- What has already been closed, so the chain is visible rather than
             something you have to trust is there. --}}
        <div class="fi-section mt-4 rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Periods already closed</h3>

            @if ($closes->isEmpty())
                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">
                    This branch has never been closed. The first period opens on whichever count you choose above — after that, each period opens on what the one before it closed on.
                </p>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <th class="py-2">Reference</th>
                                <th class="py-2">Period</th>
                                <th class="py-2">Opened on</th>
                                <th class="py-2 text-right">Value sold</th>
                                <th class="py-2 text-right">Shortage</th>
                                <th class="py-2">Closed by</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($closes as $c)
                                <tr class="border-t border-gray-100 dark:border-gray-800">
                                    <td class="py-2 font-mono text-xs">{{ $c->reference }}</td>
                                    <td class="py-2">{{ \App\Support\Pos\BusinessDate::periodStartDate($c->period_from, 'd M') }} – {{ \App\Support\Pos\BusinessDate::periodEndDate($c->period_to, 'd M Y') }}</td>
                                    <td class="py-2 text-xs text-gray-500 dark:text-gray-400">
                                        {{ $c->opening_source === \App\Models\StoreAccountClose::OPENING_CARRIED ? 'Carried forward' : 'Chosen' }}
                                    </td>
                                    <td class="py-2 text-right font-mono">{{ $money($c->value_sold) }}</td>
                                    <td @class(['py-2 text-right font-mono', 'text-danger-600 dark:text-danger-400' => (float) $c->shortage > 0.009])>{{ $money($c->shortage) }}</td>
                                    <td class="py-2">{{ $c->closedBy?->name }}</td>
                                    <td class="py-2 text-right">
                                        <a href="{{ route('account-close.show', $c) }}" target="_blank" class="text-primary-600 hover:underline dark:text-primary-400">Open</a>
                                        <span class="text-gray-300 dark:text-gray-700">·</span>
                                        <a href="{{ route('account-close.pdf', $c) }}" class="text-primary-600 hover:underline dark:text-primary-400">PDF</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

</x-filament-panels::page>
