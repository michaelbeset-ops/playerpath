<?php

namespace App\Support\Exports;

use App\Models\Invoice;

/**
 * Het factuurboek voor de boekhouder: per factuur één regel, met de klant
 * erbij. Creditfacturen staan er als negatief bedrag tussen, zodat de som klopt.
 */
class InvoicesExport implements Export, FormattedExport
{
    public function key(): string
    {
        return 'invoices';
    }

    public function title(): string
    {
        return 'Facturen';
    }

    public function description(): string
    {
        return 'Elke factuur en creditfactuur in een periode, met klant, omschrijving, btw en of hij betaald is.';
    }

    public function supportsDateRange(): bool
    {
        return true;
    }

    public function headings(): array
    {
        return ['Nummer', 'Factuurdatum', 'Klant', 'E-mailadres', 'Speler', 'Omschrijving', 'Datum training', 'Excl. btw', 'Btw %', 'Btw', 'Incl. btw', 'Status', 'Betaald op'];
    }

    public function types(): array
    {
        return ['text', 'date', 'text', 'text', 'text', 'text', 'date', 'money', 'int', 'money', 'money', 'text', 'date'];
    }

    public function totals(): array
    {
        return [7, 9, 10];
    }

    public function rows(array $filters): iterable
    {
        $facturen = Invoice::query()
            ->with(['payment', 'credit'])
            ->when($filters['from'] ?? null, fn ($q, $van) => $q->whereDate('issued_on', '>=', $van))
            ->when($filters['to'] ?? null, fn ($q, $tot) => $q->whereDate('issued_on', '<=', $tot))
            ->orderBy('year')
            ->orderBy('sequence')
            ->lazy();

        foreach ($facturen as $factuur) {
            yield [
                $factuur->number,
                $factuur->issued_on->format('d-m-Y'),
                $factuur->customer_name,
                $factuur->customer_email,
                $factuur->player_name,
                $factuur->description,
                $factuur->service_date?->format('d-m-Y'),
                $factuur->amountExclVatCents() / 100,
                $factuur->vat_rate,
                $factuur->vatCents() / 100,
                $factuur->amount_cents / 100,
                match (true) {
                    $factuur->isCredit() => 'Creditfactuur',
                    $factuur->credit !== null => 'Gecrediteerd met '.$factuur->credit->number,
                    default => $factuur->payment?->status->label(),
                },
                $factuur->isCredit() ? null : $factuur->payment?->paid_at?->format('d-m-Y'),
            ];
        }
    }
}
