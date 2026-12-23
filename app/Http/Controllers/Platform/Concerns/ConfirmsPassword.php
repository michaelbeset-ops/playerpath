<?php

namespace App\Http\Controllers\Platform\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * De zwaarste knoppen van het beheer vragen eerst het wachtwoord opnieuw.
 *
 * Als iemand de laptop van de beheerder openklapt terwijl die ingelogd is,
 * of een gestolen sessiecookie heeft, kan hij anders met één klik in elke
 * school meekijken of een school wissen.
 *
 * Niet de middleware password.confirm: die stuurt na het bevestigen terug
 * naar de URL van het verzoek zelf, en dat is hier een POST of DELETE. Dan
 * landt de beheerder op een 405. Hier gaat hij terug naar de pagina waar
 * hij op de knop drukte, en drukt hij nog een keer.
 */
trait ConfirmsPassword
{
    protected function wachtwoordOpnieuw(Request $request): ?RedirectResponse
    {
        $bevestigd = (int) $request->session()->get('auth.password_confirmed_at', 0);

        if (time() - $bevestigd <= (int) config('auth.password_timeout', 10800)) {
            return null;
        }

        $request->session()->put('url.intended', url()->previous());

        return redirect()->route('password.confirm');
    }
}
