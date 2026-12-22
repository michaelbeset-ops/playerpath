<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Security\AccountSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Een nieuw e-mailadres bevestigen, of er toch van afzien.
 *
 * De link in de mail is ondertekend, een dag geldig, en werkt alleen als je
 * ingelogd bent op het account waar hij bij hoort. Zonder die laatste eis zou
 * een mailscanner die links alvast opent de wissel zelf doorvoeren.
 */
class EmailChangeController extends Controller
{
    public function confirm(Request $request, string $hash, AccountSecurity $accounts): RedirectResponse
    {
        $gelukt = $accounts->confirmEmailChange($request->user(), $hash);

        return $gelukt
            ? to_route('profile.edit')->with('status', 'Je nieuwe e-mailadres is ingesteld. Vanaf nu log je daarmee in.')
            : to_route('profile.edit')->with('error', 'Deze link werkt niet meer. Vul je nieuwe e-mailadres nog een keer in.');
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['pending_email' => null])->save();

        return to_route('profile.edit')->with('status', 'Je e-mailadres blijft zoals het was.');
    }
}
