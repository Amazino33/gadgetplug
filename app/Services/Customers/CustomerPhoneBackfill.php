<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Models\PosCustomer;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Rewrites every stored customer phone into its one canonical form, and only
 * then makes (vendor_id, phone) unique.
 *
 * Two records that turn out to be the same number are never merged here. Each
 * may carry its own sales and its own debt, and deciding which one is the real
 * customer is the shop's call, not a migration's. They are left as they are and
 * reported, and the unique index waits until they are sorted out.
 */
class CustomerPhoneBackfill
{
    public const UNIQUE_INDEX = 'pos_customers_vendor_phone_unique';

    private const OLD_INDEX = 'pos_customers_vendor_id_phone_index';

    /**
     * @return array{
     *   changes: Collection<int, array{id:int, vendor_id:int, name:string, from:string, to:string}>,
     *   duplicates: Collection<int, array{vendor_id:int, phone:string, customers:Collection}>,
     *   unreadable: Collection<int, array{id:int, vendor_id:int, name:string, phone:string}>
     * }
     */
    public function scan(?int $vendorId = null): array
    {
        $rows = DB::table('pos_customers')
            ->whereNotNull('phone')
            ->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))
            ->orderBy('id')
            ->get(['id', 'vendor_id', 'name', 'phone'])
            ->map(fn ($r) => [
                'id'        => (int) $r->id,
                'vendor_id' => (int) $r->vendor_id,
                'name'      => (string) $r->name,
                'from'      => (string) $r->phone,
                'to'        => PosCustomer::normalisePhone($r->phone),
            ]);

        $duplicates = $rows
            ->filter(fn ($r) => $r['to'] !== null)
            // Lower case: to MySQL "N/A" and "n/a" are the same phone.
            ->groupBy(fn ($r) => $r['vendor_id'].'|'.mb_strtolower($r['to']))
            ->filter(fn (Collection $group) => $group->count() > 1)
            ->map(fn (Collection $group) => [
                'vendor_id' => $group->first()['vendor_id'],
                'phone'     => $group->first()['to'],
                'customers' => $group->values(),
            ])
            ->values();

        $clashing = $duplicates->flatMap(fn ($d) => $d['customers']->pluck('id'))->flip();

        return [
            'changes'    => $rows
                ->filter(fn ($r) => $r['to'] !== $r['from'] && ! $clashing->has($r['id']))
                ->values(),
            'duplicates' => $duplicates,
            'unreadable' => $rows
                ->filter(fn ($r) => PosCustomer::phoneProblem($r['from']) !== null)
                ->map(fn ($r) => ['id' => $r['id'], 'vendor_id' => $r['vendor_id'], 'name' => $r['name'], 'phone' => $r['from']])
                ->values(),
        ];
    }

    /**
     * Normalises every phone that clashes with nothing, then adds the unique
     * index if no clashes remain anywhere.
     *
     * @return array{changes: Collection, duplicates: Collection, unreadable: Collection, indexed: bool}
     */
    public function apply(): array
    {
        $report = $this->scan();

        DB::transaction(function () use ($report) {
            foreach ($report['changes'] as $change) {
                DB::table('pos_customers')->where('id', $change['id'])->update(['phone' => $change['to']]);
            }
        });

        $report['indexed'] = $report['duplicates']->isEmpty() && $this->addUniqueIndex();

        return $report;
    }

    public function hasUniqueIndex(): bool
    {
        return Schema::hasIndex('pos_customers', self::UNIQUE_INDEX);
    }

    private function addUniqueIndex(): bool
    {
        if ($this->hasUniqueIndex()) {
            return true;
        }

        try {
            Schema::table('pos_customers', function (Blueprint $table) {
                $table->unique(['vendor_id', 'phone'], self::UNIQUE_INDEX);
            });
        } catch (QueryException $e) {
            // Two the database calls the same and scan() did not. The till
            // works without the index; a deploy stopped half way does not.
            Log::warning('The one-customer-per-number index could not be added.', ['error' => $e->getMessage()]);

            return false;
        }

        // The unique index answers every lookup the plain one did.
        if (Schema::hasIndex('pos_customers', self::OLD_INDEX)) {
            Schema::table('pos_customers', fn (Blueprint $table) => $table->dropIndex(self::OLD_INDEX));
        }

        return true;
    }
}
