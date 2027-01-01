<x-filament-panels::page>
    @if ($mustChange)
        <div class="rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-300">
            <p class="font-semibold">Choose your own password to continue.</p>
            <p class="mt-1">You were given a temporary password. Type it below, then choose a new one that only you know. The rest of the shop opens once you have.</p>
        </div>
    @endif

    {{-- Password first while a temporary one is in use: it is the only thing to do. --}}
    <x-filament::section
        heading="Password"
        description="Changing it signs you out of every other browser and till."
        icon="heroicon-o-key"
    >
        <form wire:submit="changePassword" class="space-y-4">
            {{ $this->passwordForm }}

            <x-filament::button type="submit" icon="heroicon-m-check">
                Change password
            </x-filament::button>
        </form>
    </x-filament::section>

    @unless ($mustChange)
        <x-filament::section heading="Your details" icon="heroicon-o-user-circle">
            <form wire:submit="saveDetails" class="space-y-4">
                {{ $this->detailsForm }}

                <x-filament::button type="submit" icon="heroicon-m-check">
                    Save details
                </x-filament::button>
            </form>
        </x-filament::section>

        <x-filament::section
            heading="Two-factor sign-in"
            description="After your password, sign-in also asks for a 6-digit code from an app on your phone. Someone who learns your password still cannot get in."
            icon="heroicon-o-shield-check"
        >
            <div class="space-y-4">
                <div class="flex items-center gap-2 text-sm">
                    @if ($twoFactorOn)
                        <x-filament::badge color="success" icon="heroicon-m-check-circle">On</x-filament::badge>
                        <span class="text-gray-600 dark:text-gray-400">Your account asks for a code from your phone when you sign in.</span>
                    @else
                        <x-filament::badge color="gray">Off</x-filament::badge>
                        <span class="text-gray-600 dark:text-gray-400">Your account is protected by your password only.</span>
                    @endif
                </div>

                @if (count($recoveryCodes))
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white">Recovery codes</p>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            If you lose your phone, each of these signs you in once. Write them down or save them somewhere safe, away from your phone.
                        </p>
                        <ul class="mt-3 grid grid-cols-2 gap-2 font-mono text-sm text-gray-900 sm:grid-cols-4 dark:text-white">
                            @foreach ($recoveryCodes as $code)
                                <li class="rounded bg-white px-2 py-1 text-center ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">{{ $code }}</li>
                            @endforeach
                        </ul>
                        <x-filament::button wire:click="hideRecoveryCodes" color="gray" size="sm" class="mt-3">
                            I have saved them
                        </x-filament::button>
                    </div>
                @endif

                <div class="flex flex-wrap gap-2">
                    {{ $this->enableTwoFactorAction }}
                    {{ $this->showRecoveryCodesAction }}
                    {{ $this->newRecoveryCodesAction }}
                    {{ $this->disableTwoFactorAction }}
                </div>
            </div>
        </x-filament::section>

        <x-filament::section
            heading="Where you are signed in"
            description="If you think someone else has used your account, sign out everywhere else and change your password."
            icon="heroicon-o-device-phone-mobile"
        >
            <div class="space-y-4">
                <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    <li>This browser</li>
                    @if (! is_null($signedIn['other_browsers']))
                        <li>{{ $signedIn['other_browsers'] }} other {{ \Illuminate\Support\Str::plural('browser', $signedIn['other_browsers']) }}</li>
                    @endif
                    <li>{{ $signedIn['tills'] }} {{ \Illuminate\Support\Str::plural('till', $signedIn['tills']) }}</li>
                </ul>

                {{ $this->signOutElsewhereAction }}
            </div>
        </x-filament::section>
    @endunless
</x-filament-panels::page>
