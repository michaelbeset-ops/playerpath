<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\Security\AccountSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Password', [
            'twoFactorEnabled' => $request->user()->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    /**
     * Het wachtwoord wijzigen, en meteen alle andere apparaten uitloggen.
     *
     * Wie zijn wachtwoord wijzigt omdat er iemand meekijkt, moet die ander daar
     * ook echt mee kwijt zijn.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $gebruiker = $request->user();

        $gebruiker->forceFill([
            'password' => Hash::make($validated['password']),
            'pending_email' => null,
        ])->save();

        Auth::logoutOtherDevices($validated['password']);
        app(AccountSecurity::class)->passwordChanged($gebruiker);

        return back()->with('status', 'Je wachtwoord is gewijzigd. Op andere apparaten ben je uitgelogd.');
    }

    /**
     * Overal anders uitloggen zonder een nieuw wachtwoord te kiezen: voor de
     * telefoon die kwijt is of de laptop die op de club openbleef.
     */
    public function logoutOthers(Request $request): RedirectResponse
    {
        $request->validate(
            ['sessions_password' => ['required', 'string', 'current_password']],
            ['sessions_password.current_password' => 'Dit wachtwoord klopt niet.'],
            ['sessions_password' => 'Je wachtwoord'],
        );

        Auth::logoutOtherDevices($request->string('sessions_password')->toString());
        app(AccountSecurity::class)->loggedOutElsewhere($request->user());

        return back()->with('status', 'Je bent op alle andere apparaten uitgelogd.');
    }
}
