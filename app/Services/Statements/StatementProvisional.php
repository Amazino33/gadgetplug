<?php

declare(strict_types=1);

namespace App\Services\Statements;

/**
 * Why a statement is PROVISIONAL, read from the statement itself.
 *
 * A statement is provisional while any of these stands:
 *   - cash-book lines the owner has not confirmed (waiting, or disputed and
 *     not settled);
 *   - data-health items not resolved (anything flagged a problem or a
 *     warning; "info" lines are context, not something to resolve);
 *   - count differences still waiting for a decision;
 *   - tills that last reported sales still waiting to sync;
 *   - goods not counted: missing goods unknown, for every product (no
 *     approved count) or for the products nobody counted.
 *
 * Read from the payload, not the database, so a frozen copy carries the
 * reasons that stood when it was finalised. Finalising is still allowed while
 * provisional; the watermark stays on that copy.
 */
final class StatementProvisional
{
    /** Health checks with their own reason here, so they are not listed twice. */
    private const OWN_REASON = ['tills_holding_sales'];

    /** Short names for the reason line; the full sentence is in Data health. */
    private const SHORT_NAMES = [
        'unexplained_stock' => 'products holding stock with no movement record',
        'negative_opening' => 'products starting below zero',
        'negative_closing' => 'products ending below zero',
        'stock_changes_without_movement' => 'stock changes with no movement record',
        'sales_without_stock_movement' => 'sales that took no stock off the shelf',
        'sales_with_no_store' => 'sales with no branch',
        'refused_offline_sales' => 'refused offline sales still missing',
        'estimated_cost_lines' => 'sale lines with no cost or an estimated one',
    ];

    /**
     * @param  array<string, mixed>  $statement  MonthlyStatementBuilder::build() without 'provisional'
     * @return array{is: bool, reasons: list<array{key: string, label: string}>}
     */
    public static function assess(array $statement): array
    {
        $money = fn (float $v) => '₦'.number_format($v, 2);
        $reasons = [];

        $book = $statement['summary']['cash']['book'] ?? null;

        if ($book && ! $book['fully_confirmed']) {
            $parts = [];

            if ($book['pending'] > 0) {
                $parts[] = "{$book['pending']} waiting ({$money((float) $book['pending_amount'])})";
            }

            if ($book['disputed'] > 0) {
                $parts[] = "{$book['disputed']} disputed and not settled";
            }

            $reasons[] = [
                'key' => 'book_unconfirmed',
                'label' => 'Cash-book lines not confirmed by the owner: '.implode(', ', $parts).'.',
            ];
        }

        $open = array_values(array_filter(
            $statement['health'] ?? [],
            fn (array $check) => in_array($check['severity'], ['problem', 'warning'], true)
                && ! in_array($check['key'], self::OWN_REASON, true),
        ));

        if ($open !== []) {
            $reasons[] = [
                'key' => 'data_health',
                'label' => 'Data health: '.count($open).' item(s) not resolved — '
                    .implode('; ', array_map(
                        fn (array $check) => (self::SHORT_NAMES[$check['key']] ?? $check['key'])." ({$check['count']})",
                        $open,
                    )).'. See Data health.',
            ];
        }

        $counts = $statement['summary']['counts'] ?? [];
        $countsOpen = (int) ($counts['stock_take_pending'] ?? 0) + (int) ($counts['legacy_discrepancies'] ?? 0);

        if ($countsOpen > 0) {
            $reasons[] = [
                'key' => 'counts_unapproved',
                'label' => "{$countsOpen} count difference(s) still waiting for a decision.",
            ];
        }

        $tills = collect($statement['health'] ?? [])->firstWhere('key', 'tills_holding_sales');

        if ($tills && $tills['count'] > 0) {
            $reasons[] = ['key' => 'tills_unsynced', 'label' => $tills['label']];
        }

        $goods = $statement['final_balance']['goods'] ?? null;

        if ($goods && $goods['coverage'] === 'not_counted') {
            $reasons[] = [
                'key' => 'goods_not_counted',
                'label' => 'Not counted yet: no approved count at this branch in the period or since, so missing goods are unknown.',
            ];
        } elseif ($goods && $goods['coverage'] === 'partial') {
            $reasons[] = [
                'key' => 'goods_not_counted',
                'label' => "{$goods['not_counted']['products']} product(s) holding stock were not counted "
                    ."({$money((float) $goods['not_counted']['value'])} at cost on the books): their missing goods are unknown.",
            ];
        }

        return ['is' => $reasons !== [], 'reasons' => $reasons];
    }
}
