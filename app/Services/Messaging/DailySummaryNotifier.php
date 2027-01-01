<?php

namespace App\Services\Messaging;

use App\Models\DeliveryMessage;
use App\Models\MessageTemplate;
use App\Models\Vendor;
use App\Models\VendorNotificationSetting;
use App\Services\Reporting\VendorDailySummary;
use App\Services\StockTake\StockTakeMessages;
use Carbon\CarbonInterface;

// Sends the owner's daily trading summary over WhatsApp.
//
// Separate from StorekeeperNotifier because the two answer to different people
// and different switches: the storekeeper gets work to do, the owner gets money
// figures. Sharing one class would mean one toggle and one number governing
// both, which is precisely the coupling that would put takings and margins on
// the shop-floor phone.
class DailySummaryNotifier
{
    public const TEMPLATE_KEY = 'vendor_daily_summary';

    public function __construct(
        private MessagingService $messaging,
        private VendorDailySummary $summary,
    ) {}

    public function send(Vendor $vendor, CarbonInterface $date, bool $force = false): ?DeliveryMessage
    {
        $settings = VendorNotificationSetting::forVendor($vendor);

        if (! $settings->notify_daily_summary || ! $settings->hasOwnerNumber()) {
            return null;
        }

        $data = $this->summary->build($vendor, $date);

        // Stock count adjustments approved that day (Phase 5b): a count and a
        // net total, with the link to the history. Enough to report on its own.
        $adjustments = $vendor->hasStockTake() ? StockTakeMessages::adjustmentsOn($vendor, $date->toDateString()) : null;

        // A day with no trading, no spending and no purchasing has nothing to
        // report. Sending "₦0.00" six times teaches the owner to ignore the
        // message, which costs more than the missing day. --force overrides so a
        // test send still proves the number works on a quiet day.
        if ($data['is_empty'] && $adjustments === null && ! $force) {
            return null;
        }

        $template = MessageTemplate::query()
            ->where('vendor_id', $vendor->id)
            ->where('key', self::TEMPLATE_KEY)
            ->where('is_active', true)
            ->first();

        if (! $template) {
            return null;
        }

        $message = DeliveryMessage::create([
            'vendor_id' => $vendor->id,
            'order_id' => null,
            'recipient_type' => 'owner',
            'channel' => $template->channel,
            'to_number' => $settings->owner_whatsapp,
            'body' => app(TemplateRenderer::class)->render(
                self::withAdjustmentsSlot($template->body),
                $this->context($data) + [
                    'stock_adjustments' => $adjustments ? "\n\n*Stock counts*\n".$adjustments['line'] : '',
                ],
            ),
            'status' => 'queued',
            'template_key' => self::TEMPLATE_KEY,
        ]);

        return $this->messaging->dispatch($message);
    }

    /**
     * A template from before Phase 5b (or one the shop reworded) has no
     * {{stock_adjustments}}: the line goes in after the procurement block,
     * else before the sign-off, else at the end.
     */
    public static function withAdjustmentsSlot(string $body): string
    {
        if (str_contains($body, '{{stock_adjustments}}')) {
            return $body;
        }

        if (str_contains($body, '{{procurement_block}}')) {
            return str_replace('{{procurement_block}}', '{{procurement_block}}{{stock_adjustments}}', $body);
        }

        $signOff = "\n\n— GadgetPlug";
        $at = strrpos($body, $signOff);

        return $at === false
            ? $body.'{{stock_adjustments}}'
            : substr($body, 0, $at).'{{stock_adjustments}}'.substr($body, $at);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function context(array $data): array
    {
        $pnl = $data['pnl'];

        return [
            'store_name' => $data['vendor']->name,
            'summary_date' => $data['date']->format('D, j M Y'),

            // The current layout (December 2026): money per branch as Cash and
            // POS, optional blocks that only appear when they have something.
            'branch_lines' => $this->branchLines($data['takings']),
            'cash_total' => self::naira($data['takings']['all']['cash']),
            'pos_total' => self::naira($data['takings']['all']['pos']),
            'online_total_line' => $data['takings']['all']['online'] > 0.005
                ? "\n🌐 Online: ".self::naira($data['takings']['all']['online'])
                : '',
            'grand_total' => self::naira($data['takings']['all']['total']),
            'comparison_line' => $this->comparisonLine($data),
            'credit_block' => $this->creditBlock($data['takings']['all']),
            'top_products_block' => $this->topProductsBlock($data['top_products']),
            'expenses_block' => $data['expenses']['total'] > 0
                ? "\n\n*Expenses recorded*\n".$this->expenseLines($data['expenses'])."\n• Total: ".self::naira($data['expenses']['total'])
                : '',
            'procurement_block' => $data['procurement']['count'] > 0
                ? "\n\n*Procurement recorded*\n• ".$data['procurement']['count'].' '.($data['procurement']['count'] === 1 ? 'purchase' : 'purchases')
                    .', '.self::naira($data['procurement']['total_cost'])
                    ."\n• Paid: ".self::naira($data['procurement']['amount_paid']).' · Outstanding: '.self::naira($data['procurement']['outstanding'])
                : '',

            // The earlier layout's placeholders, still filled so a summary
            // text written for it renders rather than showing {{...}}.
            'store_lines' => $this->storeLines($data),
            'total_orders' => (string) $data['totals']['orders'],
            'total_units' => (string) $data['totals']['units'],

            'cash_taken' => self::naira($data['payments']['cash']),
            'card_taken' => self::naira($data['payments']['card']),
            'transfer_taken' => self::naira($data['payments']['bank_transfer']),
            'pos_taken' => self::naira($data['payments']['total']),

            'revenue' => self::naira($pnl['revenue']),
            'product_cost' => self::naira($pnl['product_cost']),
            'net_profit' => self::naira($pnl['net_profit']),
            // Sales with no cost price are left out of profit rather than
            // counted as pure profit. Saying so beats presenting it as exact.
            'profit_note' => ($pnl['no_cost_revenue'] > 0
                ? "\n_Profit leaves out ".self::naira($pnl['no_cost_revenue']).' of sales with no cost price._'
                : ($pnl['cost_is_estimated']
                    ? "\n_Profit is approximate — some sold items' cost was filled in later._"
                    : ''))
                // Carried on the profit note because every shop's saved
                // template already has that placeholder under net profit.
                .$this->belowCostNote($data['below_cost'] ?? null),

            'expense_lines' => $this->expenseLines($data['expenses']),
            'expenses_total' => self::naira($data['expenses']['total']),

            'procurement_count' => (string) $data['procurement']['count'],
            'procurement_total' => self::naira($data['procurement']['total_cost']),
            'procurement_paid' => self::naira($data['procurement']['amount_paid']),
            'procurement_owing' => self::naira($data['procurement']['outstanding']),
        ];
    }

    /**
     * One block per branch: its takings and number of sales, then how it was
     * paid. Credit, debt paid back and refunds only on days they happened.
     *
     * @param  array<string, mixed>  $takings
     */
    private function branchLines(array $takings): string
    {
        $blocks = [];

        foreach ($takings['branches'] as $branch) {
            $sales = $branch['sales'];

            $quiet = $sales === 0
                && abs($branch['total']) < 0.005
                && $branch['credit'] + $branch['debt_cash'] + $branch['debt_pos'] + $branch['refunds'] < 0.005;

            if ($quiet) {
                $blocks[] = '*'.$branch['name'].'*: no sales';

                continue;
            }

            $lines = ['*'.$branch['name'].'*: '.self::naira($branch['total']).' ('.$sales.' '.($sales === 1 ? 'sale' : 'sales').')'];

            $paid = ['💵 Cash '.self::naira($branch['cash']), '💳 POS '.self::naira($branch['pos'])];

            if ($branch['online'] > 0.005) {
                $paid[] = '🌐 Online '.self::naira($branch['online']);
            }

            $lines[] = '   '.implode(' · ', $paid);

            if ($branch['credit'] > 0.005) {
                $lines[] = '   📝 Credit given '.self::naira($branch['credit']);
            }

            if (($debt = $this->debtPaidBack($branch)) !== null) {
                $lines[] = '   💰 Debt paid back '.$debt;
            }

            if ($branch['refunds'] > 0.005) {
                $lines[] = '   ↩️ Refunded '.self::naira($branch['refunds']);
            }

            $blocks[] = implode("\n", $lines);
        }

        if ($blocks === []) {
            $blocks[] = '• No branches set up yet.';
        }

        // Online orders no branch supplied; see DailyTakings.
        if ($takings['unattributed_online'] > 0.005) {
            $blocks[] = '*Online, not tied to a branch*: '.self::naira($takings['unattributed_online']);
        }

        return implode("\n", $blocks);
    }

    /** "₦10,000.00 (Cash ₦4,000.00 · POS ₦6,000.00)", or null when none was paid back. */
    private function debtPaidBack(array $row): ?string
    {
        $total = $row['debt_cash'] + $row['debt_pos'];

        if ($total <= 0.005) {
            return null;
        }

        $parts = [];

        if ($row['debt_cash'] > 0.005) {
            $parts[] = 'Cash '.self::naira($row['debt_cash']);
        }

        if ($row['debt_pos'] > 0.005) {
            $parts[] = 'POS '.self::naira($row['debt_pos']);
        }

        return self::naira($total).' ('.implode(' · ', $parts).')';
    }

    /** Credit given and debt paid back across all branches, when there was any. */
    private function creditBlock(array $all): string
    {
        $lines = [];

        if ($all['credit'] > 0.005) {
            $lines[] = '📝 Credit given: '.self::naira($all['credit']);
        }

        if (($debt = $this->debtPaidBack($all)) !== null) {
            $lines[] = '💰 Debt paid back: '.$debt;
        }

        return $lines === [] ? '' : "\n".implode("\n", $lines);
    }

    /**
     * "▲ 12% vs last Thu (₦593,000.00)". Nothing when last week had no takings:
     * a percentage of nothing says nothing.
     *
     * @param  array<string, mixed>  $data
     */
    private function comparisonLine(array $data): string
    {
        $before = (float) $data['last_week']['total'];
        $now = (float) $data['takings']['all']['total'];

        if ($before <= 0.005) {
            return '';
        }

        $change = ($now - $before) / $before * 100;
        $day = $data['last_week']['date']->format('D');
        $was = ' vs last '.$day.' ('.self::naira($before).')';

        if (abs($change) < 0.5) {
            return "\n➖ Same as last ".$day.' ('.self::naira($before).')';
        }

        return "\n".($change > 0 ? '▲ ' : '▼ ').number_format(abs($change), 0).'%'.$was;
    }

    /**
     * @param  list<array{name: string, quantity: int, amount: float}>  $products
     */
    private function topProductsBlock(array $products): string
    {
        if ($products === []) {
            return '';
        }

        $lines = [];

        foreach ($products as $i => $product) {
            $lines[] = ($i + 1).'. '.$product['name'].': '.$product['quantity'].' sold, '.self::naira($product['amount']);
        }

        return "\n\n*Top sellers*\n".implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storeLines(array $data): string
    {
        $lines = [];

        foreach ($data['stores'] as $store) {
            $lines[] = '• '.$store['name'].': '.self::naira($store['revenue'])
                .' ('.$store['orders'].' sale(s), '.$store['units'].' item(s))';
        }

        if ($lines === []) {
            $lines[] = '• No stores set up yet.';
        }

        // Named rather than silently dropped — see VendorDailySummary::build().
        if ($data['unattributed'] > 0.005) {
            $lines[] = '• Not tied to a branch: '.self::naira($data['unattributed']);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array{total: float, by_category: array<string, float>}  $expenses
     */
    private function expenseLines(array $expenses): string
    {
        if ($expenses['by_category'] === []) {
            return '• None recorded';
        }

        $labels = [
            'advertising' => 'Advertising',
            'logistics_other' => 'Logistics (other)',
            'other' => 'Other',
        ];

        $lines = [];

        foreach ($expenses['by_category'] as $category => $amount) {
            $lines[] = '• '.($labels[$category] ?? ucfirst((string) $category)).': '.self::naira($amount);
        }

        return implode("\n", $lines);
    }

    /**
     * "⚠ 2 sale lines below cost, losing ₦6,200: 30g Cadbury Hot Choco (roll) …"
     *
     * @param  array{lines: int, loss: float, products: list<array{name: string, unit: string, lines: int, loss: float}>}|null  $belowCost
     */
    private function belowCostNote(?array $belowCost): string
    {
        if ($belowCost === null || $belowCost['lines'] === 0) {
            return '';
        }

        $names = collect($belowCost['products'])
            ->map(fn (array $p) => $p['name'].($p['unit'] !== '' ? " ({$p['unit']})" : ''))
            ->implode(', ');
        $more = $belowCost['lines'] > collect($belowCost['products'])->sum('lines') ? ' and others' : '';

        return sprintf(
            "\n⚠ *%d sale line%s below cost, losing %s:* %s%s. Check the unit and price in Reports → Sales & Profit.",
            $belowCost['lines'],
            $belowCost['lines'] === 1 ? '' : 's',
            self::naira($belowCost['loss']),
            $names,
            $more,
        );
    }

    private static function naira(mixed $amount): string
    {
        $amount = round((float) $amount, 2);

        // "-₦5,000.00" (a day where refunds beat sales), never "₦-5,000.00".
        return ($amount < 0 ? '-' : '').'₦'.number_format(abs($amount), 2);
    }
}
