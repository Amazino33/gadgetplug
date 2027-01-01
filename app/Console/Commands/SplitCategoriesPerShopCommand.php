<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Categories\ShopCategorySplitter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One-off, after the make_categories_per_shop migration: every shop gets its
 * own copy of each category its products use. See ShopCategorySplitter.
 *
 * Without --force it runs the whole thing inside a transaction per shop and
 * rolls it back, so the report is exactly what the real run would do.
 */
class SplitCategoriesPerShopCommand extends Command
{
    protected $signature = 'categories:split-per-shop
                            {--vendor= : Only this vendor id}
                            {--undo : Move products back onto the shared categories and remove empty copies}
                            {--force : Actually write. Without this, only reports what would happen.}';

    protected $description = 'Give every shop its own categories (copies of the ones its products use)';

    public function handle(ShopCategorySplitter $splitter): int
    {
        $force = (bool) $this->option('force');
        $undo = (bool) $this->option('undo');

        $vendorIds = DB::table('products')
            ->when($this->option('vendor'), fn ($q, $id) => $q->where('vendor_id', (int) $id))
            ->distinct()
            ->orderBy('vendor_id')
            ->pluck('vendor_id');

        $names = DB::table('vendors')->whereIn('id', $vendorIds)->pluck('name', 'id');
        $rows = [];

        foreach ($vendorIds as $vendorId) {
            DB::beginTransaction();

            try {
                $result = $undo ? $splitter->undoVendor((int) $vendorId) : $splitter->splitVendor((int) $vendorId);
                $force ? DB::commit() : DB::rollBack();
            } catch (Throwable $e) {
                DB::rollBack();
                $this->error("Vendor {$vendorId}: {$e->getMessage()}");

                return self::FAILURE;
            }

            $rows[] = [$vendorId, $names[$vendorId] ?? '?', ...array_values($result)];
        }

        $this->table(
            $undo ? ['Vendor', 'Shop', 'Products moved back', 'Copies removed', 'Categories left'] : ['Vendor', 'Shop', 'Categories made', 'Products moved'],
            $rows,
        );

        if (! $force) {
            $this->warn('Nothing was written. Run again with --force to do it.');

            return self::SUCCESS;
        }

        if (! $undo) {
            $stray = $splitter->strayProducts($this->option('vendor') ? (int) $this->option('vendor') : null);

            if ($stray->isNotEmpty()) {
                $this->error('Products still on a category their shop does not own: '.$stray->map(fn ($n, $v) => "vendor {$v}: {$n}")->implode(', '));

                return self::FAILURE;
            }

            $this->info('Every product is on a category its own shop owns.');
        }

        return self::SUCCESS;
    }
}
