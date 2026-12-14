{{--
    Blank form for copying one month of the paper cash book.

    Deliberately carries NO system figures — no expected cash, no takings, no
    totals. Staff copy the book onto it line for line, then type each line in
    with "Copy from the cash book". The monthly statement compares the book
    with the system afterwards; showing the system's figure here would turn
    copying into agreeing with it.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Cash book — {{ $store->name }} — {{ $period->label() }}</title>
    @include('settlements.partials.paper-styles')
    <style>
        @page { margin: 14mm 12mm; }
        table.book { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.book th, table.book td { border: 1px solid #444; padding: 0 4px; font-size: 10px; }
        table.book th { background: #eee; text-align: left; height: 18px; font-family: "DejaVu Sans", sans-serif; }
        table.book td { height: 20px; }
        table.book td.day { width: 17%; white-space: nowrap; }
        table.book td.sun { background: #f4f4f4; }
        .w-amount { width: 16%; } .w-name { width: 19%; } .w-sign { width: 13%; } .w-note { width: 16%; }
        .signoff { margin-top: 16px; width: 100%; }
        .signoff td { font-size: 10px; padding: 10px 6px 2px 0; border-bottom: 1px solid #444; }
    </style>
</head>
<body>
    <h1>Cash book — handovers</h1>
    <p class="sub"><strong>{{ $store->name }}</strong> · {{ $store->vendor?->name }} · {{ $period->label() }}</p>
    <p class="muted">
        Copy every handover exactly as the cash book has it, one line per handover. If a day had
        two handovers, use the spare lines at the end. Leave a day blank if the book has nothing for it.
        Do not fill anything in from the system.
    </p>

    <table class="book">
        <thead>
            <tr>
                <th>Day</th>
                <th class="w-amount">Amount handed over (naira)</th>
                <th class="w-name">Handed over by</th>
                <th class="w-name">Handed to</th>
                <th class="w-sign">Signature</th>
                <th class="w-note">Book page / note</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($days as $date)
                @php $d = \Carbon\CarbonImmutable::parse($date); @endphp
                <tr>
                    <td class="day {{ $d->isSunday() ? 'sun' : '' }}">{{ $d->format('D j M Y') }}</td>
                    <td></td><td></td><td></td><td></td><td></td>
                </tr>
            @endforeach
            @for ($i = 0; $i < 6; $i++)
                <tr><td class="day">Date: ____________</td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
        </tbody>
    </table>

    <table class="signoff">
        <tr>
            <td style="width:34%">Copied by (name)</td><td style="width:33%">Signature</td><td>Date</td>
        </tr>
        <tr>
            <td>Checked by the owner (name)</td><td>Signature</td><td>Date</td>
        </tr>
    </table>
</body>
</html>
