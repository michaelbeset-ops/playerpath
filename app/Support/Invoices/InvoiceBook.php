<?php

namespace App\Support\Invoices;

use App\Enums\Feature;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\School;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Het factuurboek van een school: de enige plek die facturen opmaakt.
 *
 * - **Doorlopend genummerd per jaar**, zonder gaten. Daarom staat de school op
 *   slot tijdens het opmaken en bestaat verwijderen niet.
 * - **Eén geldige factuur per rekening.** Nog eens vragen geeft dezelfde terug;
 *   pas na een creditfactuur kan er een nieuwe komen.
 * - **Alleen als de school het aanzette** en haar eigen gegevens compleet zijn.
 *   Een factuur zonder KvK-nummer is geen factuur.
 */
class InvoiceBook
{
    public function __construct(protected Tenancy $tenancy) {}

    public function isReady(School $school): bool
    {
        $gegevens = EnrollmentSettings::for($school)->get('invoicing');

        return $gegevens['enabled']
            && Features::enabledFor($school, Feature::Betalingen)
            && collect(['name', 'address', 'city', 'kvk'])->every(fn (string $veld) => filled($gegevens[$veld]))
            && (filled($gegevens['vat_id']) || filled($gegevens['vat_note']));
    }

    /** De factuur die nu geldt voor deze rekening, dus niet gecrediteerd. */
    public function current(Payment $payment): ?Invoice
    {
        return $payment->invoices()->whereNull('credit_of_id')->whereDoesntHave('credit')->latest('id')->first();
    }

    /** Betaald: dan hoort er een factuur te zijn. Vervallen of terugbetaald: dan een creditfactuur. */
    public function follow(Payment $payment): void
    {
        match ($payment->status) {
            PaymentStatus::Paid => $this->issue($payment),
            PaymentStatus::Cancelled, PaymentStatus::Refunded => $this->credit($payment),
            default => null,
        };
    }

    public function issue(Payment $payment): ?Invoice
    {
        $school = $payment->school;

        if ($school === null || $payment->amount_cents <= 0 || $payment->player?->is_demo || ! $this->isReady($school)) {
            return null;
        }

        return $this->schrijf($school, function (School $school) use ($payment) {
            if (($bestaand = $this->current($payment)) !== null) {
                return $bestaand;
            }

            $klant = $payment->payer();
            $training = $payment->privateTrainings()->first();
            $gegevens = EnrollmentSettings::for($school)->get('invoicing');

            return $this->opmaken($gegevens, [
                'payment_id' => $payment->id,
                'player_id' => $payment->player_id,
                'customer_name' => $klant->name ?? $payment->player->full_name ?? 'Klant',
                'customer_email' => $klant?->email,
                'player_name' => $payment->player?->full_name,
                'description' => $payment->description,
                'service_date' => $training->starts_at ?? $payment->trainingEnrollment?->training?->starts_at ?? $payment->period_start,
                'amount_cents' => $payment->amount_cents,
                'vat_rate' => $payment->vat_rate,
                'seller' => [
                    ...collect($gegevens)->only(['name', 'address', 'city', 'kvk', 'vat_id', 'iban', 'vat_note'])->all(),
                    'email' => $school->contact_email,
                    'phone' => $school->contact_phone,
                ],
            ]);
        });
    }

    /** De geldende factuur terugdraaien, met hetzelfde bedrag negatief. */
    public function credit(Payment $payment): ?Invoice
    {
        $school = $payment->school;

        if ($school === null || $this->current($payment) === null) {
            return null;
        }

        return $this->schrijf($school, function (School $school) use ($payment) {
            $factuur = $this->current($payment);

            if ($factuur === null) {
                return null;
            }

            return $this->opmaken(EnrollmentSettings::for($school)->get('invoicing'), [
                ...$factuur->only([
                    'payment_id', 'player_id', 'customer_name', 'customer_email', 'player_name',
                    'service_date', 'vat_rate', 'seller',
                ]),
                'credit_of_id' => $factuur->id,
                'description' => mb_substr("Creditering van factuur {$factuur->number}: {$factuur->description}", 0, 255),
                'amount_cents' => -$factuur->amount_cents,
            ]);
        });
    }

    protected function schrijf(School $school, callable $werk): ?Invoice
    {
        return $this->tenancy->forSchool($school, fn () => DB::transaction(
            fn () => $werk(School::whereKey($school->id)->lockForUpdate()->firstOrFail()),
        ));
    }

    /**
     * @param  array<string, mixed>  $gegevens
     * @param  array<string, mixed>  $regel
     */
    protected function opmaken(array $gegevens, array $regel): Invoice
    {
        $jaar = now()->year;
        $laatste = (int) Invoice::where('year', $jaar)->max('sequence');

        // Een school die overstapt telt in dat ene jaar door vanaf haar eigen nummer.
        $volgende = max($laatste + 1, (int) $gegevens['start_year'] === $jaar ? (int) $gegevens['start_number'] : 1);

        return Invoice::create([
            ...$regel,
            'year' => $jaar,
            'sequence' => $volgende,
            'number' => $gegevens['prefix'].$jaar.'-'.str_pad((string) $volgende, 4, '0', STR_PAD_LEFT),
            'issued_on' => now()->toDateString(),
        ]);
    }
}
