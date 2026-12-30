<?php

namespace App\Actions\Payments;

use App\Enums\MandateStatus;
use App\Enums\PaymentStatus;
use App\Models\Mandate;
use App\Models\Payment;
use App\Models\Player;
use App\Models\School;
use App\Models\User;
use App\Support\Security\AccountSecurity;
use Illuminate\Support\Facades\DB;

/**
 * De betaalrekening van een school koppelen, vervangen of loskoppelen.
 *
 * Een nieuwe sleutel van dezelfde rekening verandert verder niets. Een ándere
 * rekening wel: klantkenmerken en machtigingen gelden alleen op de rekening
 * waar ze zijn afgegeven, en een betaallink die al klaarstond zou het geld nog
 * naar de oude brengen.
 */
class ConnectPaymentAccount
{
    public function __construct(protected AccountSecurity $security) {}

    /** @param array{profile_id: string, name: string, live: bool, methods: list<string>} $rekening */
    public function connect(School $school, User $door, string $key, array $rekening): void
    {
        DB::transaction(function () use ($school, $key, $rekening) {
            if ($school->payment_profile_id !== $rekening['profile_id'] || (bool) $school->payment_live !== $rekening['live']) {
                $this->vergeetOudeRekening($school);
            }

            $school->forceFill([
                'payment_key' => $key,
                'payment_profile_id' => $rekening['profile_id'],
                'payment_profile_name' => mb_substr($rekening['name'], 0, 255),
                'payment_live' => $rekening['live'],
                'payment_connected_at' => now(),
            ])->save();
        });

        $this->security->paymentAccountChanged($door, "Betaalrekening gekoppeld: {$rekening['name']}".($rekening['live'] ? '' : ' (test)'));
    }

    public function disconnect(School $school, User $door): void
    {
        DB::transaction(function () use ($school) {
            $this->vergeetOudeRekening($school);

            $school->forceFill([
                'payment_key' => null, 'payment_profile_id' => null, 'payment_profile_name' => null,
                'payment_live' => false, 'payment_connected_at' => null,
                // Loskoppelen is uit. Niet stilletjes terug naar de gedeelde rekening.
                'uses_platform_payments' => false,
            ])->save();
        });

        $this->security->paymentAccountChanged($door, 'Betaalrekening losgekoppeld');
    }

    protected function vergeetOudeRekening(School $school): void
    {
        Mandate::withoutSchoolScope()->where('school_id', $school->id)->whereNot('status', MandateStatus::Revoked->value)
            ->update(['status' => MandateStatus::Revoked->value, 'customer_reference' => null, 'revoked_at' => now()]);

        Player::withoutSchoolScope()->where('school_id', $school->id)->whereNotNull('payment_customer_reference')
            ->update(['payment_customer_reference' => null]);

        // Het kenmerk blijft staan: betaalt iemand nog via de oude pagina, dan
        // is de betaling zo terug te vinden.
        Payment::withoutSchoolScope()->where('school_id', $school->id)
            ->where('status', PaymentStatus::Open->value)->whereNotNull('checkout_url')
            ->update(['checkout_url' => null]);
    }
}
