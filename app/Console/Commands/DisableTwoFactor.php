<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Tweestapsverificatie uitzetten voor iemand die zijn telefoon én zijn
 * herstelcodes kwijt is.
 *
 * Bewust alleen via de commandoregel. Controleer eerst of je echt met de
 * eigenaar van het account praat, bijvoorbeeld door terug te bellen op het
 * nummer dat je al had; hij krijgt er ook een mail over.
 */
class DisableTwoFactor extends Command
{
    protected $signature = 'playerpath:2fa-uit {email : Het adres waarmee diegene inlogt}';

    protected $description = 'Zet tweestapsverificatie uit voor een account';

    public function handle(DisableTwoFactorAuthentication $disable): int
    {
        $user = User::where('email', mb_strtolower((string) $this->argument('email')))->first();

        if ($user === null || ! $user->hasEnabledTwoFactorAuthentication()) {
            $this->error('Er is geen account met dit adres waar tweestapsverificatie aanstaat.');

            return self::FAILURE;
        }

        $disable($user);

        $this->info("Tweestapsverificatie staat uit voor {$user->name}. Er is een mail gestuurd.");

        return self::SUCCESS;
    }
}
