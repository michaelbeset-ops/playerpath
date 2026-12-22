<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;

/**
 * Tweestapsverificatie: naast je wachtwoord een code uit een app op je telefoon.
 *
 * Het rekenwerk is van Fortify; dit zijn alleen onze schermen en meldingen. De
 * hele groep staat achter `password.confirm`, want hier staan de sleutel en de
 * herstelcodes op het scherm.
 *
 * De mail en de regel in het logboek hangen aan de gebeurtenissen van Fortify
 * (zie FortifyServiceProvider), zodat ze er ook zijn als het langs een andere
 * weg aan- of uitgaat.
 *
 * Aanzetten gaat in twee stappen: eerst de sleutel, en pas na een goede code
 * geldt hij. Anders sluit wie de QR-code niet goed scande zichzelf buiten.
 */
class TwoFactorController extends Controller
{
    public function show(Request $request): Response
    {
        $gebruiker = $request->user();
        $aan = $gebruiker->hasEnabledTwoFactorAuthentication();
        $bezig = ! $aan && $gebruiker->two_factor_secret !== null;

        return Inertia::render('settings/TwoFactor', [
            'enabled' => $aan,
            // Alleen tijdens het instellen: daarna komt de sleutel nergens meer.
            'setup' => $bezig ? [
                'url' => $gebruiker->twoFactorQrCodeUrl(),
                'secret' => Fortify::currentEncrypter()->decrypt($gebruiker->two_factor_secret),
            ] : null,
            'recoveryCodes' => $aan ? $gebruiker->recoveryCodes() : [],
        ]);
    }

    public function store(Request $request, EnableTwoFactorAuthentication $enable): RedirectResponse
    {
        if (! $request->user()->hasEnabledTwoFactorAuthentication()) {
            $enable($request->user(), true);
        }

        return to_route('two-factor.show');
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']], [], ['code' => 'De code']);

        try {
            $confirm($request->user(), str_replace(' ', '', $request->string('code')->toString()));
        } catch (ValidationException) {
            throw ValidationException::withMessages(['code' => 'Deze code klopt niet. Kijk in de app of er al een nieuwe staat.']);
        }

        return to_route('two-factor.show')->with('status', 'Tweestapsverificatie staat aan. Bewaar je herstelcodes.');
    }

    public function recoveryCodes(Request $request, GenerateNewRecoveryCodes $generate): RedirectResponse
    {
        abort_unless($request->user()->hasEnabledTwoFactorAuthentication(), 404);

        $generate($request->user());

        return to_route('two-factor.show')->with('status', 'Je hebt nieuwe herstelcodes. De oude werken niet meer.');
    }

    public function destroy(Request $request, DisableTwoFactorAuthentication $disable): RedirectResponse
    {
        $stondAan = $request->user()->hasEnabledTwoFactorAuthentication();

        $disable($request->user());

        return $stondAan
            ? to_route('password.edit')->with('status', 'Tweestapsverificatie staat uit.')
            : to_route('password.edit');
    }
}
