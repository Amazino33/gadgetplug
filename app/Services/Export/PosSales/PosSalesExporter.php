<?php

declare(strict_types=1);

namespace App\Services\Export\PosSales;

use App\Models\CashSubmission;
use App\Models\CashUpRectification;
use App\Models\Expense;
use App\Models\PosDebtPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSaleReversal;
use App\Models\Store;
use App\Models\TillExpense;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Pos\PaymentLine;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Every shop sale in a period, laid out to be ticked off line by line against
 * the Moniepoint statements and the cash count.
 *
 * Seven sheets: a Summary per Lagos day, then Sales, Payments, Items, Voids &
 * Refunds, Cash Out and Debt. The sales are walked once, in the order they were
 * rung, and each one writes its row, its payment lines and its items as it goes
 * — so a year of trading never sits in memory, and the Summary built alongside
 * is made of exactly the lines the other sheets list.
 *
 * Scoped to one vendor in every query. Branch and cashier ids from the form are
 * only ever used inside that scope, so a guessed id yields an empty sheet, not
 * someone else's takings.
 */
class PosSalesExporter
{
    /** Ranges longer than this are built in the background. */
    public const QUEUE_DAYS = 31;

    /** So are ranges holding more sales than this. */
    public const QUEUE_SALES = 20_000;

    /** Clock gaps and sync delays longer than this are highlighted. */
    public const LATE_MINUTES = 30;

    /** A sale that reached the server this long after it was rung was queued on the till. */
    private const OFFLINE_MINUTES = 2;

    private const CHUNK = 500;

    private const STATUS_LABELS = [
        'completed'      => 'COMPLETED',
        'voided'         => 'VOIDED',
        'refunded'       => 'REFUNDED',
        'partial_refund' => 'PARTIAL REFUND',
    ];

    private const METHOD_LABELS = [
        'cash'          => 'Cash',
        'card'          => 'Card',
        'bank_transfer' => 'Transfer',
        'split'         => 'Split',
        'debt'          => 'Credit (debt)',
        'store_credit'  => 'Store credit',
    ];

    private SpreadsheetSink $sink;

    private SalesSummary $summary;

    private PosSalesExportFilters $filters;

    /** @var Collection<int, string> */
    private Collection $storeNames;

    public function shouldQueue(Vendor $vendor, PosSalesExportFilters $filters): bool
    {
        return $filters->days() > self::QUEUE_DAYS
            || $this->salesQuery($vendor->id, $filters)->count() > self::QUEUE_SALES;
    }

    public function fileName(Vendor $vendor, PosSalesExportFilters $filters): string
    {
        return $this->baseName($vendor, $filters).'.'.$filters->extension();
    }

    /** Write the export to $path and return it. */
    public function export(Vendor $vendor, PosSalesExportFilters $filters, ?User $generatedBy, string $path): string
    {
        $workDir = dirname($path);

        if (! is_dir($workDir)) {
            mkdir($workDir, 0755, true);
        }

        $this->filters    = $filters;
        $this->summary    = new SalesSummary();
        $this->storeNames = Store::query()->where('vendor_id', $vendor->id)->pluck('name', 'id');
        $this->sink       = new SpreadsheetSink($filters->format, $path, $workDir);

        $this->sink->sheet('summary', 'Summary', widths: [72, 18, 18, 18, 18, 18]);
        $this->sink->sheet('sales', 'Sales', $this->salesColumns());
        $this->sink->sheet('payments', 'Payments', $this->paymentColumns());
        $this->sink->sheet('items', 'Items', $this->itemColumns());
        $this->sink->sheet('reversals', 'Voids & Refunds', $this->reversalColumns());
        $this->sink->sheet('cash_out', 'Cash Out', $this->cashOutColumns());
        $this->sink->sheet('debt', 'Debt', $this->debtColumns());

        $this->writeSales($vendor->id);
        $this->writeVoids($vendor->id);
        $this->writeReturns($vendor->id);
        $this->writeExpenses($vendor->id);
        $this->writeTillExpenses($vendor->id);
        $this->writeSubmissions($vendor->id);
        $this->writeCorrections($vendor->id);
        $this->writeRepayments($vendor->id);

        $this->summary->writeTo($this->sink, 'summary', $this->header($vendor, $generatedBy), ! $filters->narrowsSales());

        $this->sink->finish($path, $this->baseName($vendor, $filters));

        return $path;
    }

    /** The sales the filters select, before any ordering or eager loading. */
    public function salesQuery(int $vendorId, PosSalesExportFilters $filters): Builder
    {
        [$from, $to] = $filters->bounds();

        return PosSale::query()
            ->where('pos_sales.vendor_id', $vendorId)
            // COALESCE as on the Shop Sales page: a sale that never got a
            // completion time still belongs to the day it was made.
            ->whereRaw('COALESCE(pos_sales.completed_at, pos_sales.created_at) >= ?', [$from])
            ->whereRaw('COALESCE(pos_sales.completed_at, pos_sales.created_at) <= ?', [$to])
            ->tap(fn (Builder $q) => $this->onlyStores($q, 'pos_sales.store_id', $filters))
            ->when($filters->cashierId, fn (Builder $q, int $id) => $q->where('pos_sales.cashier_id', $id))
            ->when($filters->method, fn (Builder $q, string $m) => $q->where('pos_sales.payment_method', $m))
            ->when($filters->status, fn (Builder $q, string $s) => $q->where('pos_sales.status', $s));
    }

    // ── Sales, payments, items, credit sales ─────────────────────────────────

    private function writeSales(int $vendorId): void
    {
        $sales = $this->salesQuery($vendorId, $this->filters)
            ->with([
                'cashier:id,name',
                'customer:id,name,phone',
                'approvedBy:id,name',
                'payments',
                'items.product:id,price,wholesale_price,barcode',
                'items.product.units:id,product_id,price,wholesale_price',
                'reversals.performedBy:id,name',
            ])
            ->orderByRaw('COALESCE(pos_sales.completed_at, pos_sales.created_at)')
            ->orderBy('pos_sales.id')
            ->lazy(self::CHUNK);

        foreach ($sales as $sale) {
            $this->writeSale($sale);
        }
    }

    private function writeSale(PosSale $sale): void
    {
        $at       = $this->local($sale->completed_at ?? $sale->created_at);
        $day      = $at->toDateString();
        $time     = $at->format('H:i:s');
        $lines    = $sale->paymentBreakdown();
        $status   = (string) $sale->status;
        $reversed = $status !== 'completed';
        $cashier  = $sale->cashier?->name ?? 'Unknown';
        $branch   = $this->storeName($sale->store_id);
        $reversal = $sale->reversals->last();

        $itemDiscount = round((float) $sale->items->sum('discount_amount'), 2);
        $discount     = round((float) $sale->discount_amount + $itemDiscount, 2);

        $clockGap = $sale->client_recorded_at && $sale->completed_at
            ? round(($sale->completed_at->getTimestamp() - $sale->client_recorded_at->getTimestamp()) / 60, 1)
            : null;
        $syncDelay = $sale->synced_at && $sale->completed_at
            ? max(0.0, round(($sale->synced_at->getTimestamp() - $sale->completed_at->getTimestamp()) / 60, 1))
            : null;

        $late = [];

        if ($clockGap !== null && abs($clockGap) > self::LATE_MINUTES) {
            $late[] = 4;
        }

        if ($syncDelay !== null && $syncDelay > self::LATE_MINUTES) {
            $late[] = 5;
        }

        $this->sink->row('sales', [
            $day,
            $time,
            $this->utc($sale->completed_at),
            $this->utc($sale->client_recorded_at),
            $clockGap,
            $syncDelay,
            $syncDelay === null ? '' : ($syncDelay > self::OFFLINE_MINUTES ? 'Yes' : 'No'),
            $sale->reference,
            $sale->offline_id,
            $branch,
            $cashier,
            $sale->customer?->name,
            $sale->customer?->phone,
            $this->itemCount($sale),
            $sale->subtotal,
            $discount,
            $discount > 0 ? ($sale->discount_type ?: ($itemDiscount > 0 ? 'item' : '')) : '',
            $sale->approvedBy?->name,
            $sale->vat_amount,
            $sale->total,
            self::METHOD_LABELS[$sale->payment_method] ?? $sale->payment_method,
            $sale->amount_tendered,
            $sale->change_given,
            $sale->bank_transfer_reference,
            self::STATUS_LABELS[$status] ?? strtoupper($status),
            $reversal?->performedBy?->name,
            $reversal?->reason,
            $reversal ? $this->local($reversal->created_at)->format('Y-m-d H:i:s') : null,
            $sale->publicUrl(),
        ], highlight: $reversed, highlightCells: [...$late, ...($discount > 0 ? [15, 16, 17] : [])]);

        foreach ($lines as $line) {
            $this->writePaymentLine($sale, $line, $day, $at, $cashier, $branch, $status);

            if ($line->method === 'debt') {
                $this->sink->row('debt', [
                    $day,
                    $time,
                    'Credit sale',
                    $sale->customer?->name,
                    $sale->customer?->phone,
                    $line->amount,
                    'Credit (debt)',
                    $sale->reference,
                    $cashier,
                    $branch,
                    null,
                    self::STATUS_LABELS[$status] ?? strtoupper($status),
                ], highlight: $reversed);
            }
        }

        foreach ($sale->items as $item) {
            $this->writeItem($sale, $item, $day, $time, $cashier, $branch, $status);
        }

        $this->summary->addSale($day, (int) $at->format('G'), $status, (float) $sale->total, $discount, $lines, $cashier, $branch);
    }

    private function writePaymentLine(PosSale $sale, PaymentLine $line, string $day, CarbonInterface $at, string $cashier, string $branch, string $status): void
    {
        $voided = $status === 'voided';

        $this->sink->row('payments', [
            $day,
            $at->format('H:i:s'),
            $sale->reference,
            $branch,
            $cashier,
            self::METHOD_LABELS[$line->method] ?? $line->method,
            $line->amount,
            $line->received,
            $line->change,
            $line->reference,
            $line->senderName,
            // amount|date|HH:MM — the three things a Moniepoint statement line
            // can be matched on, in one cell that a VLOOKUP can use.
            sprintf('%.2f|%s|%s', $line->amount, $day, $at->format('H:i')),
            $line->fromSale ? 'From the sale (single tender)' : 'Payment line',
            self::STATUS_LABELS[$status] ?? strtoupper($status),
            $voided ? 'VOIDED' : '',
            $voided ? 'No' : 'Yes',
        ], highlight: $status !== 'completed');
    }

    private function writeItem(PosSale $sale, PosSaleItem $item, string $day, string $time, string $cashier, string $branch, string $status): void
    {
        $sold      = $item->unit_qty ?? $item->quantity;
        $soldPrice = (float) ($item->sold_unit_price ?? $item->unit_price);
        $current   = $this->currentPrice($item);
        $differs   = $current !== null && abs($soldPrice - $current) > 0.004;
        $discount  = (float) $item->discount_amount;

        $values = [
            $day,
            $time,
            $sale->reference,
            $cashier,
            $branch,
            $item->product_name,
            $item->product_sku,
            $item->product?->barcode,
            $item->unit_name,
            Quantity::of($sold),
            Quantity::of($item->quantity),
            $soldPrice,
            $item->half_unit_price,
            $current,
            $current === null ? '' : ($differs ? 'Yes' : 'No'),
            $discount,
            $item->total,
        ];

        if ($this->filters->includeCosts) {
            // The cost and profit saved with the line (SaleLineCosting), the
            // same figures every report uses. A line not yet stamped falls
            // back to its own unit_cost; one with no cost stays blank.
            $cost = $item->line_cost !== null
                ? (float) $item->line_cost
                : ((float) $item->unit_cost > 0 ? round((float) $item->unit_cost * (float) $item->quantity, 2) : null);
            $perUnit = $cost !== null && (float) $sold > 0 ? round($cost / (float) $sold, 2) : null;
            $profit = $item->line_profit !== null
                ? (float) $item->line_profit
                : ($cost !== null ? round((float) $item->total - $cost, 2) : null);

            array_push($values, $perUnit, $cost, $profit);
        }

        $values[] = self::STATUS_LABELS[$status] ?? strtoupper($status);

        $this->sink->row('items', $values, highlight: $differs || $status !== 'completed', highlightCells: $discount > 0 ? [15] : []);
    }

    /**
     * What the shop charges today for the unit this line was sold in.
     *
     * Today's price, not the price at the time: the line does not store what
     * the list price was when it was rung. A "Yes" therefore means the till
     * charged something other than today's price — a price changed since, or
     * a price changed at the counter — and is a line to look at, not a verdict.
     */
    private function currentPrice(PosSaleItem $item): ?float
    {
        $product = $item->product;

        if ($product === null) {
            return null;
        }

        $priceType = $item->price_type ?: 'retail';

        if ($item->product_unit_id) {
            $unit = $product->units->firstWhere('id', $item->product_unit_id);

            return $unit?->priceFor($priceType);
        }

        // Sold in a unit that has since been deleted: there is no price for it
        // to compare against, rather than a false "differs" against the base.
        if ($item->soldInLargerUnit()) {
            return null;
        }

        if ($priceType === 'wholesale') {
            return $product->wholesale_price !== null ? (float) $product->wholesale_price : null;
        }

        return (float) $product->price;
    }

    private function itemCount(PosSale $sale): int|float
    {
        return Quantity::of($sale->items->sum(fn (PosSaleItem $i) => (float) ($i->unit_qty ?? $i->quantity)));
    }

    // ── Voids and refunds ────────────────────────────────────────────────────

    private function writeVoids(int $vendorId): void
    {
        [$from, $to] = $this->filters->bounds();
        $cashierId = $this->filters->cashierId;

        $voids = PosSaleReversal::query()
            ->where('vendor_id', $vendorId)
            ->where('type', PosSaleReversal::TYPE_VOID)
            ->whereBetween('created_at', [$from, $to])
            ->tap(fn (Builder $q) => $this->onlyStores($q, 'store_id'))
            // Their own voids, and voids of their sales by somebody else — a
            // manager voiding a cashier's sale is exactly the thing to see.
            ->when($cashierId, fn (Builder $q, int $id) => $q->where(fn (Builder $w) => $w
                ->where('performed_by', $id)
                ->orWhereHas('sale', fn (Builder $s) => $s->where('cashier_id', $id))))
            ->with(['sale:id,reference,completed_at,created_at,cashier_id,store_id', 'sale.cashier:id,name', 'performedBy:id,name'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($voids as $void) {
            $at   = $this->local($void->created_at);
            $sold = $void->sale ? $this->local($void->sale->completed_at ?? $void->sale->created_at) : null;

            $this->sink->row('reversals', [
                $at->toDateString(),
                $at->format('H:i:s'),
                $void->sale?->reference,
                $sold?->toDateString(),
                $sold?->format('H:i:s'),
                'Void',
                $void->amount,
                null,
                null,
                $void->reason,
                $void->performedBy?->name,
                null,
                $this->storeName($void->store_id ?? $void->sale?->store_id),
                $void->sale?->cashier?->name,
            ], highlight: true);
        }
    }

    private function writeReturns(int $vendorId): void
    {
        [$from, $to] = $this->filters->bounds();
        $cashierId = $this->filters->cashierId;

        PosReturn::query()
            ->where('vendor_id', $vendorId)
            ->whereBetween('created_at', [$from, $to])
            // pos_returns has no branch of its own; the sale's is used, as
            // CashDrawer and CashUpExpectation do.
            ->when($this->filters->restrictsStores(), fn (Builder $q) => $q->whereHas('originalSale', fn (Builder $s) => $this->onlyStores($s, 'store_id')))
            ->when($cashierId, fn (Builder $q, int $id) => $q->where(fn (Builder $w) => $w
                ->where('cashier_id', $id)
                ->orWhereHas('originalSale', fn (Builder $s) => $s->where('cashier_id', $id))))
            ->with(['originalSale:id,reference,completed_at,created_at,cashier_id,store_id', 'originalSale.cashier:id,name', 'cashier:id,name'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->chunk(self::CHUNK, function (Collection $returns) use ($cashierId) {
                $types = PosSaleReversal::query()
                    ->where('source_type', (new PosReturn())->getMorphClass())
                    ->whereIn('source_id', $returns->pluck('id'))
                    ->pluck('type', 'source_id');

                foreach ($returns as $return) {
                    $at     = $this->local($return->created_at);
                    $sale   = $return->originalSale;
                    $sold   = $sale ? $this->local($sale->completed_at ?? $sale->created_at) : null;
                    $method = (string) $return->refund_method;

                    $this->sink->row('reversals', [
                        $at->toDateString(),
                        $at->format('H:i:s'),
                        $sale?->reference,
                        $sold?->toDateString(),
                        $sold?->format('H:i:s'),
                        match ($types[$return->id] ?? null) {
                            PosSaleReversal::TYPE_RETURN_FULL    => 'Return (full)',
                            PosSaleReversal::TYPE_RETURN_PARTIAL => 'Return (partial)',
                            default                              => 'Return',
                        },
                        $return->refund_amount,
                        self::METHOD_LABELS[$method] ?? $method,
                        $this->returnedItems($return),
                        $return->reason,
                        $return->cashier?->name,
                        null,
                        $this->storeName($sale?->store_id),
                        $sale?->cashier?->name,
                    ], highlight: true);

                    // Refund money is the drawer of whoever paid it out, as on
                    // the cash-up — listed above for the sale's cashier too, but
                    // only taken off the figures of the person who handed it back.
                    if ($cashierId === null || (int) $return->cashier_id === $cashierId) {
                        $this->summary->addRefund($at->toDateString(), $method, (float) $return->refund_amount);
                    }
                }
            });
    }

    private function returnedItems(PosReturn $return): string
    {
        return collect($return->return_items ?? [])
            ->map(fn ($line) => Quantity::format($line['quantity'] ?? 0, true).' × '.($line['product_name'] ?? 'item'))
            ->implode('; ');
    }

    // ── Cash out ─────────────────────────────────────────────────────────────

    private function writeExpenses(int $vendorId): void
    {
        $expenses = Expense::query()
            ->where('vendor_id', $vendorId)
            // whereDate, as CashUpExpectation reads it: the column holds a
            // day, and a driver that stores it with a time would drop the last one.
            ->whereDate('incurred_at', '>=', $this->filters->from)
            ->whereDate('incurred_at', '<=', $this->filters->to)
            ->tap(fn (Builder $q) => $this->onlyStores($q, 'store_id'))
            ->when($this->filters->cashierId, fn (Builder $q, int $id) => $q->where('created_by', $id))
            ->with(['creator:id,name', 'financialAccount:id,name'])
            ->orderBy('incurred_at')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($expenses as $expense) {
            $day = CarbonImmutable::parse($expense->incurred_at)->toDateString();
            // The rule CashUpExpectation applies: a posted expense at a branch
            // came out of that branch's drawer.
            $fromTill = $expense->store_id !== null && $expense->posted_at !== null;

            $this->sink->row('cash_out', [
                $day,
                $expense->created_at ? $this->local($expense->created_at)->format('H:i:s') : null,
                $fromTill ? 'Expense (paid from till)' : 'Expense',
                $expense->amount,
                trim((Expense::CATEGORIES[$expense->category] ?? $expense->category).' — '.$expense->description, ' —'),
                $expense->creator?->name,
                null,
                $this->storeName($expense->store_id),
                $expense->posted_at ? 'Posted' : 'Not posted',
                $fromTill ? 'Yes' : 'No',
                $expense->financialAccount?->name,
                null,
            ]);

            $this->summary->addCashOut($day, $fromTill ? 'expenses' : 'other_expenses', (float) $expense->amount);
        }
    }

    private function writeTillExpenses(int $vendorId): void
    {
        [$from, $to] = $this->filters->bounds();

        $expenses = TillExpense::query()
            ->where('vendor_id', $vendorId)
            ->whereBetween('spent_at', [$from, $to])
            ->tap(fn (Builder $q) => $this->onlyStores($q, 'store_id'))
            ->when($this->filters->cashierId, fn (Builder $q, int $id) => $q->where('logged_by', $id))
            ->with('loggedBy:id,name')
            ->orderBy('spent_at')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($expenses as $expense) {
            $at = $this->local($expense->spent_at);

            $this->sink->row('cash_out', [
                $at->toDateString(),
                $at->format('H:i:s'),
                'Till expense',
                $expense->amount,
                $expense->reason,
                $expense->loggedBy?->name,
                null,
                $this->storeName($expense->store_id),
                'Logged',
                'Yes',
                null,
                null,
            ]);

            $this->summary->addCashOut($at->toDateString(), 'till_expenses', (float) $expense->amount);
        }
    }

    private function writeSubmissions(int $vendorId): void
    {
        [$from, $to] = $this->filters->bounds();

        $submissions = CashSubmission::query()
            ->where('vendor_id', $vendorId)
            ->whereBetween('handed_at', [$from, $to])
            ->tap(fn (Builder $q) => $this->onlyStores($q, 'store_id'))
            ->when($this->filters->cashierId, fn (Builder $q, int $id) => $q->where('submitted_by', $id))
            ->with(['submitter:id,name', 'receiver:id,name'])
            ->orderBy('handed_at')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($submissions as $submission) {
            // When the cash changed hands; a handover from the cash book is
            // filed on the book's day and says where it came from.
            $at       = $this->local($submission->handed_at ?? $submission->created_at);
            $accepted = $this->acceptedAmount($submission);
            $status   = (string) $submission->status;

            $this->sink->row('cash_out', [
                $at->toDateString(),
                $at->format('H:i:s'),
                $submission->isBackfill() ? 'Cash handed over (from the cash book)' : 'Cash handed over',
                $submission->amount,
                trim(implode(' — ', array_filter([$submission->reason, $submission->dispute_note, $submission->resolution_note]))),
                $submission->submitter?->name,
                $submission->receiverName(),
                $this->storeName($submission->store_id),
                ucfirst($status).($submission->resolution_outcome ? ' ('.str_replace('_', ' ', $submission->resolution_outcome).')' : ''),
                'No — a handover, not spending',
                $submission->reference,
                $accepted,
            ], highlight: in_array($status, [CashSubmission::STATUS_DISPUTED, CashSubmission::STATUS_RESOLVED], true));

            $this->summary->addSubmission($at->toDateString(), $accepted, round((float) $submission->amount - $accepted, 2));
        }
    }

    /** CashSubmission::EFFECTIVE_AMOUNT_SQL, for one row already in hand. */
    private function acceptedAmount(CashSubmission $submission): float
    {
        return match (true) {
            // Copied from the cash book and not yet confirmed by the owner.
            $submission->status === CashSubmission::STATUS_PENDING && $submission->isBackfill() => 0.0,
            in_array($submission->status, [CashSubmission::STATUS_PENDING, CashSubmission::STATUS_CONFIRMED], true) => (float) $submission->amount,
            $submission->status === CashSubmission::STATUS_RESOLVED && $submission->resolution_outcome === CashSubmission::OUTCOME_ACCEPTED => (float) $submission->amount,
            $submission->status === CashSubmission::STATUS_RESOLVED => (float) ($submission->disputed_amount ?? 0),
            default => 0.0,
        };
    }

    /**
     * Money a manager recorded as leaving a drawer while reviewing a cash-up.
     *
     * Listed so nothing that left a till is missing from this sheet, but not
     * taken off the expected cash: the same money is often also on the expense
     * log, and counting both would invent cash that was never there.
     */
    private function writeCorrections(int $vendorId): void
    {
        [$from, $to] = $this->filters->bounds();

        $corrections = CashUpRectification::query()
            ->where('vendor_id', $vendorId)
            ->whereIn('kind', [CashUpRectification::KIND_EXPENSE, CashUpRectification::KIND_CASH_OUT])
            ->whereBetween('created_at', [$from, $to])
            ->when($this->filters->restrictsStores(), fn (Builder $q) => $q->whereHas('session', fn (Builder $s) => $this->onlyStores($s, 'store_id')))
            ->when($this->filters->cashierId, fn (Builder $q, int $id) => $q->whereHas('session', fn (Builder $s) => $s->where('cashier_id', $id)))
            ->with(['session:id,store_id,cashier_id', 'session.cashier:id,name', 'creator:id,name'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($corrections as $correction) {
            $at = $this->local($correction->created_at);

            $this->sink->row('cash_out', [
                $at->toDateString(),
                $at->format('H:i:s'),
                $correction->kind === CashUpRectification::KIND_EXPENSE
                    ? 'Cash-up correction: spent from drawer'
                    : 'Cash-up correction: cash handed over',
                $correction->amount,
                trim(($correction->note ?? '').($correction->session?->cashier ? ' (drawer: '.$correction->session->cashier->name.')' : '')),
                $correction->creator?->name,
                null,
                $this->storeName($correction->session?->store_id),
                'Recorded on a cash-up',
                'No — may repeat an expense above',
                null,
                null,
            ]);

            $this->summary->addCashOut($at->toDateString(), 'corrections', (float) $correction->amount);
        }
    }

    // ── Debt repayments ──────────────────────────────────────────────────────

    private function writeRepayments(int $vendorId): void
    {
        $payments = PosDebtPayment::query()
            ->where('vendor_id', $vendorId)
            // whereDate, as CashUpExpectation reads it: the column holds a
            // day, and a driver that stores it with a time would drop the last one.
            ->whereDate('collected_at', '>=', $this->filters->from)
            ->whereDate('collected_at', '<=', $this->filters->to)
            ->tap(fn (Builder $q) => $this->onlyStores($q, 'store_id'))
            ->when($this->filters->cashierId, fn (Builder $q, int $id) => $q->where('collected_by', $id))
            ->with(['customer:id,name,phone', 'collector:id,name'])
            ->orderBy('collected_at')
            ->orderBy('id')
            ->lazy(self::CHUNK);

        foreach ($payments as $payment) {
            $day    = CarbonImmutable::parse($payment->collected_at)->toDateString();
            $method = (string) $payment->method;

            $this->sink->row('debt', [
                $day,
                $payment->created_at ? $this->local($payment->created_at)->format('H:i:s') : null,
                'Repayment',
                $payment->customer?->name,
                $payment->customer?->phone,
                $payment->amount,
                self::METHOD_LABELS[$method] ?? $method,
                null,
                $payment->collector?->name,
                $this->storeName($payment->store_id),
                $payment->note,
                null,
            ]);

            $this->summary->addRepayment($day, $method, (float) $payment->amount);
        }
    }

    // ── Layout ───────────────────────────────────────────────────────────────

    private function salesColumns(): array
    {
        $T = SpreadsheetSink::TEXT;
        $M = SpreadsheetSink::MONEY;
        $N = SpreadsheetSink::NUMBER;
        $Q = SpreadsheetSink::QTY;

        return [
            ['Date (Lagos)', $T, 12],
            ['Time (Lagos)', $T, 10],
            ['Completed at (UTC)', $T, 20],
            ['Till device time (UTC)', $T, 20],
            ['Till clock off by (min)', $N, 12],
            ['Sync delay (min)', $N, 12],
            ['Queued offline', $T, 10],
            ['Reference', $T, 16],
            ['Offline ID', $T, 24],
            ['Branch', $T, 18],
            ['Cashier', $T, 18],
            ['Customer', $T, 20],
            ['Customer phone', $T, 15],
            ['Items', $Q, 8],
            ['Subtotal', $M, 14],
            ['Discount', $M, 12],
            ['Discount type', $T, 12],
            ['Discount approved by', $T, 18],
            ['VAT', $M, 11],
            ['Total', $M, 14],
            ['Payment method', $T, 14],
            ['Amount tendered', $M, 14],
            ['Change given', $M, 12],
            ['Transfer reference', $T, 18],
            ['Status', $T, 15],
            ['Voided / refunded by', $T, 18],
            ['Void / refund reason', $T, 30],
            ['Void / refund time (Lagos)', $T, 20],
            ['Receipt link', $T, 40],
        ];
    }

    private function paymentColumns(): array
    {
        $T = SpreadsheetSink::TEXT;
        $M = SpreadsheetSink::MONEY;

        return [
            ['Date (Lagos)', $T, 12],
            ['Time (Lagos)', $T, 10],
            ['Sale reference', $T, 16],
            ['Branch', $T, 18],
            ['Cashier', $T, 18],
            ['Method', $T, 13],
            ['Amount', $M, 14],
            ['Received', $M, 14],
            ['Change given', $M, 12],
            ['Reference (transfer / card)', $T, 22],
            ['Sender name', $T, 18],
            ['Match key (amount|date|HH:MM)', $T, 28],
            ['Recorded as', $T, 26],
            ['Sale status', $T, 15],
            ['Voided', $T, 9],
            ['Counts in totals', $T, 10],
        ];
    }

    private function itemColumns(): array
    {
        $T = SpreadsheetSink::TEXT;
        $M = SpreadsheetSink::MONEY;
        $Q = SpreadsheetSink::QTY;

        $columns = [
            ['Date (Lagos)', $T, 12],
            ['Time (Lagos)', $T, 10],
            ['Sale reference', $T, 16],
            ['Cashier', $T, 18],
            ['Branch', $T, 18],
            ['Product', $T, 30],
            ['SKU', $T, 14],
            ['Barcode', $T, 16],
            ['Unit', $T, 10],
            ['Quantity', $Q, 9],
            ['Base units', $Q, 9],
            ['Sold unit price', $M, 14],
            ['Half price charged', $M, 12],
            ['Current price (this unit)', $M, 14],
            ['Differs from current price', $T, 12],
            ['Line discount', $M, 12],
            ['Line total', $M, 14],
        ];

        if ($this->filters->includeCosts) {
            array_push($columns, ['Unit cost', $M, 12], ['Line cost', $M, 12], ['Line profit', $M, 12]);
        }

        $columns[] = ['Sale status', $T, 15];

        return $columns;
    }

    private function reversalColumns(): array
    {
        $T = SpreadsheetSink::TEXT;

        return [
            ['Date (Lagos)', $T, 12],
            ['Time (Lagos)', $T, 10],
            ['Sale reference', $T, 16],
            ['Original sale date', $T, 12],
            ['Original sale time', $T, 10],
            ['Type', $T, 15],
            ['Amount', SpreadsheetSink::MONEY, 14],
            ['Refund method', $T, 13],
            ['Items returned', $T, 36],
            ['Reason', $T, 30],
            ['Done by', $T, 18],
            ['Approved by', $T, 18],
            ['Branch', $T, 18],
            ['Sale cashier', $T, 18],
        ];
    }

    private function cashOutColumns(): array
    {
        $T = SpreadsheetSink::TEXT;
        $M = SpreadsheetSink::MONEY;

        return [
            ['Date (Lagos)', $T, 12],
            ['Time (Lagos)', $T, 10],
            ['Type', $T, 30],
            ['Amount', $M, 14],
            ['Category / reason', $T, 36],
            ['Recorded by', $T, 18],
            ['Approved / received by', $T, 18],
            ['Branch', $T, 18],
            ['Status', $T, 18],
            ['Taken off expected cash', $T, 22],
            ['Account / reference', $T, 18],
            ['Accepted amount', $M, 14],
        ];
    }

    private function debtColumns(): array
    {
        $T = SpreadsheetSink::TEXT;

        return [
            ['Date (Lagos)', $T, 12],
            ['Time (Lagos)', $T, 10],
            ['Kind', $T, 12],
            ['Customer', $T, 22],
            ['Phone', $T, 15],
            ['Amount', SpreadsheetSink::MONEY, 14],
            ['Method', $T, 13],
            ['Sale reference', $T, 16],
            ['Cashier / collected by', $T, 18],
            ['Branch', $T, 18],
            ['Note', $T, 30],
            ['Sale status', $T, 15],
        ];
    }

    /** @return list<array{0: string, 1: string}> */
    private function header(Vendor $vendor, ?User $generatedBy): array
    {
        $f = $this->filters;

        return [
            ['Vendor', (string) $vendor->name],
            ['Branch', $f->storeId ? $this->storeName($f->storeId) : 'All branches'],
            ['Cashier', $f->cashierId ? (User::query()->whereKey($f->cashierId)->value('name') ?? 'Unknown') : 'All cashiers'],
            ['Payment method', $f->method ? (self::METHOD_LABELS[$f->method] ?? $f->method) : 'All'],
            ['Status', $f->status ? (self::STATUS_LABELS[$f->status] ?? $f->status) : 'All'],
            ['Date range (Lagos business days)', $f->from === $f->to ? $f->from : $f->from.' to '.$f->to],
            ['Generated by', $generatedBy?->name ?? '—'],
            ['Generated at (Lagos)', CarbonImmutable::now($this->timezone())->format('Y-m-d H:i:s')],
            ['Note', 'Cash is what was kept: received minus change. Split sales are counted by their parts. Refunds come off on the day they were paid back.'],
        ];
    }

    private function baseName(Vendor $vendor, PosSalesExportFilters $filters): string
    {
        return Str::slug((string) ($vendor->slug ?: $vendor->name)).'_pos-sales_'.$filters->from.'_'.$filters->to;
    }

    /**
     * Limit a query to the branch picked, or to the branches this person may
     * see. Sales with no branch at all are only in an unrestricted export.
     */
    private function onlyStores(Builder $query, string $column, ?PosSalesExportFilters $filters = null): Builder
    {
        $filters ??= $this->filters;

        if ($filters->storeId !== null) {
            return $filters->allowedStoreIds === null || in_array($filters->storeId, $filters->allowedStoreIds, true)
                ? $query->where($column, $filters->storeId)
                : $query->whereRaw('1 = 0');
        }

        return $filters->allowedStoreIds === null ? $query : $query->whereIn($column, $filters->allowedStoreIds);
    }

    private function storeName(?int $storeId): string
    {
        return $storeId ? ($this->storeNames[$storeId] ?? 'Branch #'.$storeId) : '—';
    }

    private function local(mixed $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at)->setTimezone($this->timezone());
    }

    private function utc(?CarbonInterface $at): ?string
    {
        return $at ? CarbonImmutable::parse($at)->utc()->format('Y-m-d H:i:s') : null;
    }

    private function timezone(): string
    {
        return (string) config('reporting.timezone', 'Africa/Lagos');
    }
}
