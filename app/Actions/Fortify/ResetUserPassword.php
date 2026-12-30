<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\Security\AccountSecurity;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        // Kiest iemand hier zijn allereerste wachtwoord, dan is er niets gewijzigd.
        $wasInGebruik = $user->email_verified_at !== null;

        $user->forceFill([
            'password' => Hash::make($input['password']),
            // Wie via de link in zijn mail een wachtwoord kiest, heeft daarmee
            // bewezen dat het adres van hem is. Zonder dit bleef een account dat
            // platformbeheer aanmaakte op "nog niet bevestigd" staan, ook nadat
            // de eigenaar allang was ingelogd - en dan kun je aan de lijst niet
            // zien of iemand zijn account in gebruik heeft genomen.
            'email_verified_at' => $user->email_verified_at ?? now(),
            // Een nieuw e-mailadres dat nog op bevestiging wachtte vervalt: wie
            // zijn account terugpakt wil niet dat die wissel alsnog doorgaat.
            'pending_email' => null,
            // Vroeg eerder iets aan zonder account: vanaf nu heeft hij er een.
            'is_guest' => false,
        ])->save();

        if ($wasInGebruik) {
            app(AccountSecurity::class)->passwordChanged($user, 'hersteld via de mail');
        }
    }
}
