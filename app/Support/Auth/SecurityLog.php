<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Str;

/**
 * Sign-ins and password changes, written into the Activity Log of every shop
 * the person works for, so an owner can answer "who got into my shop, and
 * when?" without asking the platform.
 *
 * A sign-in belongs to no one shop, which is why the same line is written
 * once per shop the person works for. Someone who works for no shop (a market
 * customer, a super admin) is not written anywhere: no shop owner has any
 * business seeing them.
 *
 * Kept under log name 'security', which is what the Activity Log's
 * "Sign-ins & passwords" filter looks for.
 */
class SecurityLog
{
    public const LOG_NAME = 'security';

    public static function record(
        ?User $about,
        string $event,
        string $description,
        array $properties = [],
        ?User $by = null,
        ?Vendor $onlyVendor = null,
    ): void {
        $vendorIds = $onlyVendor
            ? [$onlyVendor->id]
            : ($about ? self::vendorIdsFor($about) : []);

        if ($vendorIds === []) {
            return;
        }

        $properties = array_filter([
            ...$properties,
            'ip' => request()?->ip(),
            'device' => self::device(request()?->userAgent()),
        ], fn ($value) => filled($value));

        foreach ($vendorIds as $vendorId) {
            $log = activity(self::LOG_NAME)
                ->event($event)
                ->withProperties($properties)
                ->tap(function ($activity) use ($vendorId) {
                    $activity->vendor_id = $vendorId;
                });

            if ($about) {
                $log->performedOn($about);
            }

            if ($by ?? $about) {
                $log->causedBy($by ?? $about);
            }

            $log->log($description);
        }
    }

    /** @return array<int, int> */
    public static function vendorIdsFor(User $user): array
    {
        return rescue(fn () => $user->businessIds(), [], false);
    }

    /**
     * Enough of the browser to tell "my phone" from "the shop PC", and no more.
     * The full user agent is long and says nothing an owner can use.
     */
    public static function device(?string $userAgent): ?string
    {
        if (blank($userAgent)) {
            return null;
        }

        $ua = Str::lower($userAgent);

        $system = match (true) {
            str_contains($ua, 'iphone') => 'iPhone',
            str_contains($ua, 'ipad') => 'iPad',
            str_contains($ua, 'android') => 'Android',
            str_contains($ua, 'windows') => 'Windows',
            str_contains($ua, 'mac os') => 'Mac',
            str_contains($ua, 'cros') => 'Chromebook',
            str_contains($ua, 'linux') => 'Linux',
            default => null,
        };

        $browser = match (true) {
            str_contains($ua, 'edg/') => 'Edge',
            str_contains($ua, 'opr/'),
            str_contains($ua, 'opera') => 'Opera',
            str_contains($ua, 'chrome/') => 'Chrome',
            str_contains($ua, 'firefox/') => 'Firefox',
            str_contains($ua, 'safari/') => 'Safari',
            default => null,
        };

        return collect([$browser, $system])->filter()->implode(' on ') ?: null;
    }
}
