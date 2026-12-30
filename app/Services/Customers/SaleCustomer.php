<?php

declare(strict_types=1);

namespace App\Services\Customers;

use App\Models\PosCustomer;
use App\Models\Vendor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which of the shop's customers a till sale belongs to.
 *
 * A till that was offline may name a customer the server has never heard of,
 * so a sale carries the customer's own details beside the id:
 *
 *   customer_id           the server's id, when the till knew one
 *   customer.client_ref   the till's reference for someone added on it
 *   customer.name, .phone, .email
 *
 * Tried in that order: the id, the reference, the phone however it is written;
 * only then is a new customer made. The goods have already left the shop, so
 * nothing about a customer may ever stop the sale being recorded: this never
 * throws, and answers null when there is nobody to attach.
 *
 * Nobody is ever invented. A new customer needs a real name and a phone number
 * that can be read; without those the sale is recorded with no customer, and if
 * it was on credit the debt waits in Needs review (see ChargeCustomerDebtAction).
 */
final class SaleCustomer
{
    /** @param  array<string, mixed>  $sale  one sale as the till sent it */
    public static function for(Vendor $vendor, array $sale): ?int
    {
        try {
            return self::resolve($vendor, $sale);
        } catch (Throwable $e) {
            Log::warning('A sale\'s customer could not be worked out; the sale is recorded without one.', [
                'vendor_id'  => $vendor->id,
                'offline_id' => $sale['offline_id'] ?? null,
                'error'      => $e->getMessage(),
            ]);

            return null;
        }
    }

    private static function resolve(Vendor $vendor, array $sale): ?int
    {
        $id   = $sale['customer_id'] ?? null;
        $sent = is_array($sale['customer'] ?? null) ? $sale['customer'] : [];
        $text = fn (string $key, int $max): ?string => is_scalar($sent[$key] ?? null) && trim((string) $sent[$key]) !== ''
            ? mb_substr(trim((string) $sent[$key]), 0, $max)
            : null;

        if (is_numeric($id)) {
            // Deleted since is still who bought it. Another shop's is nobody.
            if ($known = PosCustomer::withTrashed()->where('vendor_id', $vendor->id)->find((int) $id)) {
                self::fillPhone($known, $text('phone', 20));

                return $known->id;
            }

            Log::warning('A sale named a customer this shop does not have.', [
                'vendor_id'   => $vendor->id,
                'offline_id'  => $sale['offline_id'] ?? null,
                'customer_id' => $id,
            ]);
        }

        $ref   = $text('client_ref', 64);
        $name  = $text('name', 100);
        $phone = $text('phone', 20);

        $find = fn (): ?PosCustomer => self::match($vendor->id, $ref, $phone);

        if ($customer = $find()) {
            return $customer->id;
        }

        if ($name === null || $phone === null || PosCustomer::phoneProblem($phone) !== null) {
            return null;
        }

        try {
            return PosCustomer::create([
                'vendor_id'  => $vendor->id,
                'client_ref' => $ref,
                'name'       => $name,
                'phone'      => $phone,
                'email'      => filter_var($text('email', 100), FILTER_VALIDATE_EMAIL) ?: null,
            ])->id;
        } catch (UniqueConstraintViolationException $e) {
            // Another till, or this one's own upload, added them a moment ago.
            return $find()?->id ?? throw $e;
        }
    }

    /**
     * A number asked for at the till with no signal, for someone who had none.
     * Only ever fills a gap: a number we could already call is never replaced
     * by a sale, nor one that is somebody else's taken.
     */
    private static function fillPhone(PosCustomer $customer, ?string $phone): void
    {
        if ($phone === null || PosCustomer::phoneProblem($phone) !== null
            || (filled($customer->phone) && PosCustomer::phoneProblem($customer->phone) === null)
            || PosCustomer::findByPhone($customer->vendor_id, $phone, withTrashed: true)) {
            return;
        }

        try {
            $customer->update(['phone' => $phone]);
        } catch (UniqueConstraintViolationException) {
            return; // Somebody else was saved with it a moment ago.
        }

        activity()->causedBy(auth()->user())
            ->performedOn($customer)
            ->withProperties(['attributes' => ['phone' => $customer->phone]])
            ->tap(fn ($activity) => $activity->vendor_id = $customer->vendor_id)
            ->log('Customer details changed at the till');
    }

    /**
     * The shop's customer a till is describing, by its reference and then by
     * phone. Someone deleted or hidden who has come back is a customer again.
     */
    public static function match(int $vendorId, ?string $clientRef, ?string $phone): ?PosCustomer
    {
        $customer = PosCustomer::findByClientRef($vendorId, $clientRef)
            ?? PosCustomer::findByPhone($vendorId, $phone, withTrashed: true);

        if (! $customer) {
            return null;
        }

        if ($customer->trashed()) {
            $customer->restore();
        }

        // Take on the till's reference too, so its other sales to this person
        // still find them if the number is later corrected.
        $customer->fill(['is_active' => true, 'client_ref' => $customer->client_ref ?: $clientRef]);

        if ($customer->isDirty()) {
            $customer->save();
        }

        return $customer;
    }
}
