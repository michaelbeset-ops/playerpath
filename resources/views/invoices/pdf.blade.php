@php
    use App\Support\Money\Money;
    $s = $invoice->seller;
@endphp
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->isCredit() ? 'Creditfactuur' : 'Factuur' }} {{ $invoice->number }}</title>
    <style>
        @page { margin: 48px 52px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #0f172a; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; text-align: left; padding: 0; }
        .zacht { color: #5a677d; }
        .rechts { text-align: right; }
        h1 { font-size: 22px; margin: 34px 0 14px; }
        .regels th { font-size: 9px; color: #5a677d; border-bottom: 1px solid #cbd5e1; padding: 8px 0; }
        .regels td { border-bottom: 1px solid #e2e8f0; padding: 10px 0; }
        .totaal td { padding: 4px 0; }
        .totaal .eind td { border-top: 1px solid #0f172a; font-weight: bold; font-size: 13px; padding-top: 8px; }
        .voet { margin-top: 40px; padding-top: 14px; border-top: 1px solid #e2e8f0; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 55%">
                @if ($logo)
                    <img src="{{ $logo }}" style="max-height: 64px; max-width: 200px" alt="">
                @else
                    <strong style="font-size: 16px">{{ $s['name'] }}</strong>
                @endif
            </td>
            <td class="rechts zacht">
                <strong style="color: #0f172a">{{ $s['name'] }}</strong><br>
                {{ $s['address'] }}<br>
                {{ $s['city'] }}<br>
                @if (filled($s['email'] ?? null)) {{ $s['email'] }}<br> @endif
                @if (filled($s['phone'] ?? null)) {{ $s['phone'] }}<br> @endif
                KvK {{ $s['kvk'] }}
                @if (filled($s['vat_id'])) <br>Btw-id {{ $s['vat_id'] }} @endif
            </td>
        </tr>
    </table>

    <h1>{{ $invoice->isCredit() ? 'Creditfactuur' : 'Factuur' }}</h1>

    <table>
        <tr>
            <td style="width: 55%">
                <span class="zacht">Aan</span><br>
                <strong>{{ $invoice->customer_name }}</strong>
                @if ($invoice->customer_email) <br>{{ $invoice->customer_email }} @endif
            </td>
            <td>
                <table>
                    <tr><td class="zacht">Factuurnummer</td><td class="rechts"><strong>{{ $invoice->number }}</strong></td></tr>
                    <tr><td class="zacht">Factuurdatum</td><td class="rechts">{{ $invoice->issued_on->format('d-m-Y') }}</td></tr>
                    @if ($invoice->creditOf)
                        <tr><td class="zacht">Hoort bij factuur</td><td class="rechts">{{ $invoice->creditOf->number }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="regels" style="margin-top: 28px">
        <tr>
            <th style="width: 52%">Omschrijving</th>
            <th>Datum training</th>
            <th class="rechts">Btw</th>
            <th class="rechts">Bedrag excl. btw</th>
        </tr>
        <tr>
            <td>
                {{ $invoice->description }}
                @if ($invoice->player_name && $invoice->player_name !== $invoice->customer_name)
                    <br><span class="zacht">Voor {{ $invoice->player_name }}</span>
                @endif
            </td>
            <td>{{ $invoice->service_date?->format('d-m-Y') ?? '-' }}</td>
            <td class="rechts">{{ $invoice->vat_rate }}%</td>
            <td class="rechts">{{ Money::format($invoice->amountExclVatCents()) }}</td>
        </tr>
    </table>

    <table class="totaal" style="margin-top: 14px; margin-left: 55%; width: 45%">
        <tr><td class="zacht">Totaal excl. btw</td><td class="rechts">{{ Money::format($invoice->amountExclVatCents()) }}</td></tr>
        <tr><td class="zacht">Btw {{ $invoice->vat_rate }}%</td><td class="rechts">{{ Money::format($invoice->vatCents()) }}</td></tr>
        <tr class="eind"><td>Totaal</td><td class="rechts">{{ Money::format($invoice->amount_cents) }}</td></tr>
    </table>

    <div class="voet zacht">
        @if ($invoice->vat_rate === 0 && filled($s['vat_note'])) {{ $s['vat_note'] }}<br> @endif
        @if (! $invoice->isCredit() && filled($s['iban']))
            Betaal je per overboeking? Rekening {{ $s['iban'] }} op naam van {{ $s['name'] }}, onder vermelding van {{ $invoice->number }}.
        @endif
    </div>
</body>
</html>
