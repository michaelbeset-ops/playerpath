<?php

namespace App\Support\Payments;

use App\Models\Payment;
use App\Models\Player;
use App\Models\School;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\Encryption\DecryptException;
use Mollie\Api\Exceptions\NotFoundException;

/**
 * Elke school haar eigen betaalrekening.
 *
 * De app praat met één PaymentGateway; deze klasse zoekt er per vraag de
 * rekening van de school bij. Zo komt het geld van een ouder bij zijn eigen
 * school terecht en nooit bij een andere, en ook niet bij PlayerPath.
 *
 * - **Een school zonder eigen sleutel kan niet online laten betalen.** Er is
 *   bewust geen terugval op een gedeelde rekening.
 * - **Eén uitzondering:** een school die al online liet betalen voordat elke
 *   school haar eigen rekening had (`uses_platform_payments`), houdt de sleutel
 *   uit `.env` tot ze zelf koppelt. Daarna blijft die alleen nog nodig om de
 *   stand van oude betalingen op te vragen.
 */
class SchoolGateway implements PaymentGateway
{
    public function __construct(
        protected Tenancy $tenancy,
        protected MollieAccount $account,
    ) {}

    public function isConnected(): bool
    {
        return $this->for($this->tenancy->school())->isConnected();
    }

    /** Draait deze school op de nagebootste betaalprovider? */
    public function isDemo(): bool
    {
        return config('services.payments.demo') && $this->for($this->tenancy->school()) instanceof DemoGateway;
    }

    public function name(): string
    {
        return $this->for($this->tenancy->school())->name();
    }

    public function statusMessage(): string
    {
        return $this->for($this->tenancy->school())->statusMessage();
    }

    public function start(Payment $payment, string $returnUrl, string $webhookUrl, ?string $customerReference = null): RemotePayment
    {
        return $this->for($payment->school)->start($payment, $returnUrl, $webhookUrl, $customerReference);
    }

    public function fetch(string $reference): RemotePayment
    {
        $school = $this->tenancy->school();

        try {
            return $this->for($school)->fetch($reference);
        } catch (NotFoundException $e) {
            // Een betaling van vóór de eigen rekening staat nog op de oude.
            if ($school?->uses_platform_payments && $this->ownKey($school) !== null && ($oud = $this->platform()) !== null) {
                return $oud->fetch($reference);
            }

            throw $e;
        }
    }

    public function ensureCustomer(Player $player): string
    {
        return $this->for($player->school)->ensureCustomer($player);
    }

    public function ensureCustomerFor(User $user): string
    {
        return $this->for($user->school)->ensureCustomerFor($user);
    }

    public function hasValidMandate(string $customerReference): bool
    {
        return $this->for($this->tenancy->school())->hasValidMandate($customerReference);
    }

    public function charge(Payment $payment, string $customerReference, string $webhookUrl): RemotePayment
    {
        return $this->for($payment->school)->charge($payment, $customerReference, $webhookUrl);
    }

    /** De provider van deze school; zonder school alleen de oude, gedeelde rekening. */
    public function for(?School $school): PaymentGateway
    {
        $sleutel = $school === null ? null : $this->ownKey($school);

        if ($sleutel !== null) {
            return new MollieGateway($this->account->client($sleutel));
        }

        if ($school === null || $school->uses_platform_payments) {
            $gedeeld = $this->platform();

            if ($gedeeld !== null) {
                return $gedeeld;
            }
        }

        // De demo bestaat alleen zonder echte sleutel: naast Mollie zou een
        // nagebootste betaling een echte rekening op betaald zetten. En nooit
        // op productie: een vergeten PAYMENTS_DEMO=true mag geen schade doen.
        return config('services.payments.demo') && blank(config('services.mollie.key')) && ! app()->isProduction()
            ? new DemoGateway
            : new NotConnectedGateway;
    }

    protected function platform(): ?MollieGateway
    {
        $sleutel = (string) config('services.mollie.key');

        return $sleutel === '' ? null : new MollieGateway($this->account->client($sleutel));
    }

    protected function ownKey(School $school): ?string
    {
        try {
            return $school->payment_key ?: null;
        } catch (DecryptException $e) {
            // Versleuteld met een andere APP_KEY. Dan liever niet online
            // betalen dan een fout op elk scherm.
            report($e);

            return null;
        }
    }
}
