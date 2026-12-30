<?php

namespace App\Console\Commands;

use App\Actions\Payments\SyncPayment;
use App\Enums\Feature;
use App\Enums\PaymentMethod;
use App\Models\Payment;
use App\Models\School;
use App\Support\Features\Features;
use App\Support\Money\Money;
use App\Support\Payments\Mandates;
use App\Support\Payments\PaymentGateway;
use App\Support\Tenancy\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * De incassoronde: openstaande rekeningen afschrijven op een bestaand mandaat.
 *
 * Een mandaat ontstaat bij de eerste betaling die de ouder zelf doet; daarna
 * hoeft er niemand meer iets te doen. Vier regels die dat veilig houden:
 *
 * 1. **Alleen incasso-abonnementen.** Wie op iDEAL of overboeking staat, wordt
 *    met rust gelaten; die betaalt zelf.
 * 2. **Alleen als er nu een geldig mandaat is.** Dat vragen we per ronde aan de
 *    provider en onthouden we niet: een bank of een ouder kan het intrekken, en
 *    afschrijven zonder mandaat levert een stornering plus boze ouder op.
 * 3. **Alleen wat vervallen is**, en nooit iets waar al een poging voor loopt.
 * 4. **Eén fout stopt de ronde niet.** Een mislukte incasso bij het ene gezin
 *    mag de rest niet tegenhouden; hij wordt gelogd en de ronde gaat door.
 */
class CollectDuePayments extends Command
{
    protected $signature = 'payments:collect {--dry-run : Alleen tonen wat er zou gebeuren}';

    protected $description = 'Schrijft vervallen betalingen af op een bestaand incassomandaat';

    public function handle(Tenancy $tenancy, PaymentGateway $gateway, SyncPayment $sync, Mandates $mandates): int
    {
        $droog = (bool) $this->option('dry-run');
        $totaal = 0;

        $mislukt = false;

        foreach (School::where('is_active', true)->cursor() as $school) {
            // Eén school die misgaat (een fout in haar gegevens, een
            // provider die niet antwoordt) mag de rest niet tegenhouden.
            try {
                // Staat de functie uit voor deze school, dan gebeurt er ook in de
                // achtergrond niets. Alleen het scherm verbergen zou betekenen dat
                // de incassoronde gewoon doorloopt bij een school die er niet voor betaalt.
                if (! Features::enabledFor($school, Feature::Betalingen)) {
                    continue;
                }

                $tenancy->forSchool($school, function () use ($school, $gateway, $sync, $mandates, $droog, &$totaal) {
                    // Elke school heeft haar eigen betaalrekening.
                    if (! $gateway->isConnected()) {
                        $this->line("  {$school->name}: geen betaalprovider aangesloten");

                        return;
                    }

                    $betalingen = Payment::query()
                        ->outstanding()
                        ->whereDate('due_on', '<=', now())
                        // Nog geen poging gedaan: anders zou een lopende incasso
                        // een tweede keer de deur uitgaan.
                        ->whereNull('external_reference')
                        // Nooit zonder vooraankondiging, en minstens veertien dagen erna.
                        ->where('prenotified_at', '<=', now()->subDays(PrenotifyDirectDebits::DAGEN_VOORAF))
                        // Bij een abonnement beslist het abonnement; bij een orderbetaling
                        // de betaling zelf.
                        ->where(fn ($q) => $q
                            ->where(fn ($o) => $o->whereNull('subscription_id')->where('method', PaymentMethod::DirectDebit->value))
                            ->orWhereHas('subscription', fn ($s) => $s->where('payment_method', PaymentMethod::DirectDebit->value)))
                        ->with(['player', 'order.user'])
                        ->get();

                    foreach ($betalingen as $betaling) {
                        $speler = $betaling->player;

                        // Het mandaat van de ouder die betaalt gaat voor; het oude
                        // klantkenmerk op de speler blijft werken voor wat er al liep.
                        $klant = $betaling->order?->user !== null
                            ? $mandates->validFor($betaling->order->user)?->customer_reference
                            : $speler?->payment_customer_reference;

                        if ($klant === null) {
                            continue;
                        }

                        try {
                            if (! $gateway->hasValidMandate($klant)) {
                                $this->line("  overgeslagen (geen mandaat): {$speler->full_name}");

                                continue;
                            }

                            $this->line("  {$betaling->description} - {$speler->full_name} - ".Money::format($betaling->amount_cents));

                            if ($droog) {
                                continue;
                            }

                            $remote = $gateway->charge($betaling, $klant, route('webhooks.mollie', ['school' => $betaling->school_id]));
                            // Eerst het kenmerk vastleggen. Loopt het verwerken
                            // hierna mis, dan ziet de ronde van morgen dat er al
                            // een incasso loopt, en schrijft hij niet nog eens af.
                            $betaling->forceFill(['external_reference' => $remote->reference])->save();
                            $sync->handle($betaling, $remote);
                            $totaal++;
                        } catch (Throwable $e) {
                            Log::error('Incasso mislukt', ['payment' => $betaling->id, 'exception' => $e]);
                            $this->error("  mislukt voor {$speler->full_name}: {$e->getMessage()}");
                        }
                    }
                });
            } catch (Throwable $e) {
                report($e);
                $this->error("  {$school->name}: mislukt, zie het foutenlog.");
                $mislukt = true;
            }
        }

        $this->info($droog ? 'Proefdraai: er is niets geïncasseerd.' : "Klaar. {$totaal} incasso('s) aangeboden.");

        return $mislukt ? self::FAILURE : self::SUCCESS;
    }
}
