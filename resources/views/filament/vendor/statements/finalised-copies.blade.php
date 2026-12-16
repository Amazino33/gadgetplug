{{-- Finalised copies of the statement on screen, with their sends. Used by the
    vendor Monthly Statement and the admin Monthly Statements pages
    (HandlesStatementCopies). --}}
@php
    $copies = $this->finalised();
    $tz = \App\Support\Pos\BusinessDate::timezone();
@endphp

@if ($copies->isNotEmpty())
    <x-filament::section class="mt-6" heading="Finalised copies" description="Frozen when finalised; they never change. Below them is the live statement as it stands now.">
        <div class="space-y-4">
            @foreach ($copies as $copy)
                <div class="rounded-lg p-3 ring-1 ring-gray-950/5 dark:ring-white/10 {{ $copy->isReplaced() ? 'opacity-70' : '' }}">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                        <span class="font-semibold">Version {{ $copy->version }}</span>
                        <span class="font-mono text-xs text-gray-500">{{ $copy->reference }}</span>
                        @if ($copy->isReplaced())
                            <x-filament::badge color="gray">Replaced</x-filament::badge>
                        @else
                            <x-filament::badge color="success">Current</x-filament::badge>
                        @endif
                        @if ($copy->is_provisional)
                            <x-filament::badge color="danger">Provisional</x-filament::badge>
                        @endif
                        <span class="text-gray-500">
                            Finalised {{ $copy->finalised_at->copy()->setTimezone($tz)->format('j M Y, g:ia') }}
                            by {{ $copy->finaliser?->name }} ({{ $copy->roleLabel() }})
                        </span>
                        <span class="ms-auto flex gap-3">
                            {{ ($this->downloadFinalAction)(['id' => $copy->id]) }}
                            @unless ($copy->isReplaced())
                                {{ ($this->sendAction)(['id' => $copy->id]) }}
                            @endunless
                        </span>
                    </div>

                    @if ($copy->links->isNotEmpty())
                        <table class="mt-3 w-full text-xs">
                            <thead class="text-start text-gray-500">
                                <tr>
                                    <th class="py-1 text-start font-medium">Sent</th>
                                    <th class="py-1 text-start font-medium">To</th>
                                    <th class="py-1 text-start font-medium">By</th>
                                    <th class="py-1 text-start font-medium">Result</th>
                                    <th class="py-1 text-start font-medium">Link</th>
                                    <th class="py-1 text-start font-medium">Opened</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($copy->links as $link)
                                    <tr class="border-t border-gray-950/5 dark:border-white/10">
                                        <td class="py-1">{{ $link->sent_at->copy()->setTimezone($tz)->format('j M, g:ia') }}</td>
                                        <td class="py-1 font-mono">+{{ $link->recipient }} <span class="text-gray-500">({{ $link->channel }})</span></td>
                                        <td class="py-1">{{ $link->sender?->name }}</td>
                                        <td class="py-1">{{ ['sent' => 'Sent', 'failed' => 'Not sent', 'link_generated' => 'Link made', 'queued' => 'Waiting'][$link->send_status] ?? $link->send_status }}</td>
                                        <td class="py-1">
                                            @if ($link->isRevoked())
                                                Revoked {{ $link->revoked_at->copy()->setTimezone($tz)->format('j M') }}{{ $link->revoker ? ' by '.$link->revoker->name : '' }}
                                            @elseif ($link->isExpired())
                                                Expired {{ $link->expires_at->copy()->setTimezone($tz)->format('j M') }}
                                            @else
                                                Works until {{ $link->expires_at->copy()->setTimezone($tz)->format('j M') }}
                                            @endif
                                        </td>
                                        <td class="py-1">{{ $link->open_count ? $link->open_count.'×' : '—' }}</td>
                                        <td class="py-1 text-end">
                                            @if ($link->isLive())
                                                {{ ($this->revokeLinkAction)(['id' => $link->id]) }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            @endforeach
        </div>
    </x-filament::section>
@endif
