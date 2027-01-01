<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\PosSyncRejection;
use App\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Remembers the offline sales the sync endpoint turns away.
 *
 * The till is told and keeps its copy, but until now the server kept nothing:
 * a sale whose goods had left could be missing from every report with no trace
 * on the server. One row per (vendor, offline_id), however often the till
 * retries; a later successful sync marks the row as got in.
 *
 * Never allowed to break a sync. Logging a refusal is bookkeeping about the
 * refusal — if it fails, the till still gets its answer and the failure goes to
 * the log file instead.
 */
class SyncRejectionLog
{
    public function record(Request $request, int $vendorId, array $payload, string $status, ?string $reason, ?string $code = null): void
    {
        try {
            $offlineId = (string) ($payload['offline_id'] ?? '');

            if ($offlineId === '') {
                return;
            }

            $now = now();
            $existing = PosSyncRejection::query()
                ->where('vendor_id', $vendorId)
                ->where('offline_id', $offlineId)
                ->first();

            if ($existing) {
                $existing->update([
                    'status' => $status,
                    'code' => $code,
                    'reason' => $reason,
                    'payload' => $payload,
                    'attempts' => $existing->attempts + 1,
                    'last_seen_at' => $now,
                ]);

                return;
            }

            PosSyncRejection::create([
                'vendor_id' => $vendorId,
                'store_id' => $this->storeOf($vendorId, $payload),
                'user_id' => $request->user()?->id,
                'device_id' => $this->clip($request->header('X-Device-Id') ?? $request->input('device_id'), 64),
                'ip_address' => $request->ip(),
                'user_agent' => $this->clip($request->userAgent(), 255),
                'offline_id' => Str::limit($offlineId, 100, ''),
                'status' => $status,
                'code' => $code,
                'reason' => $reason,
                'total' => is_numeric($payload['total'] ?? null) ? round((float) $payload['total'], 2) : null,
                'sale_completed_at' => $this->time($payload['completed_at'] ?? null),
                'payload' => $payload,
                'attempts' => 1,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]);
        } catch (Throwable $e) {
            Log::error('Could not record a refused offline sale.', [
                'vendor_id' => $vendorId,
                'offline_id' => $payload['offline_id'] ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A refused sale that later got in, itself or rung again, is no longer missing.
     *
     * @param  list<string>  $offlineIds
     */
    public function resolved(int $vendorId, array $offlineIds, ?int $saleId): void
    {
        try {
            PosSyncRejection::query()
                ->where('vendor_id', $vendorId)
                ->whereIn('offline_id', $offlineIds)
                ->whereNull('synced_at')
                ->update(['synced_at' => now(), 'pos_sale_id' => $saleId, 'updated_at' => now()]);
        } catch (Throwable $e) {
            Log::error('Could not mark a refused offline sale as synced.', [
                'vendor_id' => $vendorId,
                'offline_ids' => $offlineIds,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Only a branch of this vendor: a stray id must not fail the insert or point at another business. */
    private function storeOf(int $vendorId, array $payload): ?int
    {
        $storeId = $payload['store_id'] ?? null;

        if (! is_numeric($storeId)) {
            return null;
        }

        return Store::query()
            ->where('vendor_id', $vendorId)
            ->whereKey((int) $storeId)
            ->exists() ? (int) $storeId : null;
    }

    private function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function clip(mixed $value, int $length): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $length) : null;
    }
}
