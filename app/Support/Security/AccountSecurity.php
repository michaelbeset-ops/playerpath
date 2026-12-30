<?php

namespace App\Support\Security;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\BeveiligingGewijzigd;
use App\Notifications\NieuwEmailadres;
use App\Support\Platform\PlatformAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Wat er verandert aan hoe iemand inlogt.
 *
 * Eén plek, omdat er bij elke wijziging hetzelfde hoort te gebeuren: een mail
 * aan de eigenaar van het account, zodat hij het merkt als hij het niet zelf
 * was, en een regel in het logboek.
 *
 * Een kind-account heeft geen mailbox en krijgt dus geen mail.
 */
class AccountSecurity
{
    public function __construct(protected PlatformAudit $logboek) {}

    /**
     * Een nieuw e-mailadres klaarzetten. Het oude blijft gelden tot de link in
     * de mail aan het nieuwe adres is aangeklikt.
     */
    public function requestEmailChange(User $user, string $email): void
    {
        $user->forceFill(['pending_email' => $email])->save();

        // Naar het adres zelf en niet via het account: tegen de tijd dat de
        // wachtrij draait kan het adres op het account al gewijzigd zijn.
        Notification::route('mail', $email)->notify(new NieuwEmailadres($user, $email));
        $this->mail($user, BeveiligingGewijzigd::EMAIL);

        $this->logboek->account($user, 'account.email_requested', "{$user->name} wil een ander e-mailadres");
    }

    public function confirmEmailChange(User $user, string $hash): bool
    {
        $nieuw = $user->pending_email;

        if ($nieuw === null || ! hash_equals(self::emailHash($user, $nieuw), $hash)) {
            return false;
        }

        // Intussen kan een ander het adres hebben genomen.
        if (User::query()->where('email', $nieuw)->whereKeyNot($user->id)->exists()) {
            $user->forceFill(['pending_email' => null])->save();

            return false;
        }

        $oud = $user->email;

        DB::transaction(function () use ($user, $nieuw, $oud) {
            $user->forceFill([
                'email' => $nieuw,
                'pending_email' => null,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            // Een herstellink die nog naar het oude adres ging is nu waardeloos.
            DB::table('password_reset_tokens')->whereIn('email', array_filter([$oud, $nieuw]))->delete();
        });

        $this->logboek->account($user, 'account.email_changed', "{$user->name} heeft een ander e-mailadres", ['oud' => $oud, 'nieuw' => $nieuw]);

        return true;
    }

    /** Hoort bij dit account, dit oude en dit nieuwe adres; na de wissel klopt hij dus niet meer. */
    public static function emailHash(User $user, string $email): string
    {
        return hash_hmac('sha256', $user->id.'|'.$user->email.'|'.$email, (string) config('app.key'));
    }

    public function passwordChanged(User $user, string $hoe = 'gewijzigd'): void
    {
        $this->mail($user, BeveiligingGewijzigd::WACHTWOORD);
        $this->logboek->account($user, 'account.password', "Wachtwoord van {$user->name} {$hoe}");
    }

    public function loggedOutElsewhere(User $user): void
    {
        $this->logboek->account($user, 'account.sessions', "{$user->name} is op andere apparaten uitgelogd");
    }

    public function twoFactorEnabled(User $user): void
    {
        $this->mail($user, BeveiligingGewijzigd::TWEESTAPS_AAN);
        $this->logboek->account($user, 'account.2fa_on', "Tweestapsverificatie aangezet door {$user->name}");
    }

    public function twoFactorDisabled(User $user): void
    {
        $this->mail($user, BeveiligingGewijzigd::TWEESTAPS_UIT);
        $this->logboek->account($user, 'account.2fa_off', "Tweestapsverificatie uitgezet voor {$user->name}");
    }

    /**
     * Waar het geld van de school heen gaat. Alle eigenaren horen het, ook als
     * een van hen het zelf deed: dit is wat een indringer als eerste zou doen.
     */
    public function paymentAccountChanged(User $door, string $wat): void
    {
        User::query()->where('school_id', $door->school_id)->role(Role::Eigenaar->value)->get()
            ->each(fn (User $eigenaar) => $this->mail($eigenaar, BeveiligingGewijzigd::BETAALREKENING));

        $this->logboek->account($door, 'school.payment_account', $wat);
    }

    private function mail(User $user, string $soort): void
    {
        if (blank($user->email) || $user->isKindAccount()) {
            return;
        }

        Notification::route('mail', $user->email)->notify(new BeveiligingGewijzigd($user, $soort));
    }
}
