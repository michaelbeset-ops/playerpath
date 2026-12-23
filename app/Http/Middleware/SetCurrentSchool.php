<?php

namespace App\Http\Middleware;

use App\Support\Tenancy\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zet de actieve school op basis van de ingelogde gebruiker.
 *
 * De school komt nadrukkelijk NIET uit de URL, een subdomein of een
 * formulierveld - alleen uit het account waarmee je bent ingelogd. Daarmee
 * valt er niets te knoeien.
 */
class SetCurrentSchool
{
    public function __construct(protected Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            // Niet ingelogd: geen school. De scope levert dan niets op.
            $this->tenancy->forget();

            return $next($request);
        }

        // Terugkeren uit "bekijken als" moet altijd kunnen, ook als de
        // bekeken school of gebruiker ondertussen uit is gezet: anders zit de
        // beheerder vast in andermans account. De controller controleert zelf.
        if ($request->routeIs('impersonate.stop')) {
            $this->tenancy->forget();

            return $next($request);
        }

        // Een gedeactiveerd account komt nergens meer bij, ook een beheerder
        // niet. Hier en niet in de inlogflow, want een sessie die al liep moet
        // net zo goed stoppen.
        if (! $user->isActief()) {
            return $this->buiten($request, 'Dit account is gedeactiveerd. Neem contact op met je schoolbeheerder.');
        }

        // Een platformbeheerder hoort bij geen enkele school. Hij krijgt hier
        // dus ook geen school, en de scope blijft voor hem fail-closed: in de
        // gewone app ziet hij niets. Over scholen heen kijken kan alleen in
        // /beheer, en één school bekijken alleen via impersonatie.
        if ($user->isPlatformbeheerder() && $user->school_id === null) {
            $this->tenancy->forget();

            return $next($request);
        }

        if ($user->school_id === null) {
            return $this->buiten($request, 'Je account is niet aan een school gekoppeld. Neem contact op met je schoolbeheerder.');
        }

        $school = $user->school;

        if ($school === null || ! $school->is_active) {
            return $this->buiten($request, 'Deze school is niet actief. Neem contact op met je schoolbeheerder.');
        }

        $this->tenancy->set($school);

        return $next($request);
    }

    /**
     * Uitloggen en naar het inlogscherm, met de reden erbij.
     *
     * Een kale 403 op elke pagina (ook op uitloggen zelf) liet iemand vastzitten
     * in een sessie die nergens meer heen kon.
     */
    protected function buiten(Request $request, string $reden): Response
    {
        $this->tenancy->forget();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            abort(403, $reden);
        }

        return redirect()->route('login')->with('status', $reden);
    }
}
