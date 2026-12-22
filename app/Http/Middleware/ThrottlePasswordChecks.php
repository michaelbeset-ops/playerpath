<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Begrenst elke plek waar een wachtwoord of herstelmail te proberen valt,
 * buiten het inloggen om (dat heeft zijn eigen limiter in Fortify).
 *
 * Twee soorten, met elk hun eigen tellers:
 *
 * - **Het eigen wachtwoord invullen terwijl je ingelogd bent.** Alle schermen
 *   die daarom vragen delen één teller per account: anders begint iemand achter
 *   een onbewaakte laptop op het volgende scherm gewoon opnieuw. Per account en
 *   niet per adres, want hij zit al in de sessie van precies dit account.
 * - **Wachtwoord vergeten.** Per e-mailadres én IP, zodat niemand een ander met
 *   mail kan bestoken, en per IP, zodat niemand een hele lijst adressen afloopt.
 *   De adresteller draagt het IP mee: zonder dat sluit een vreemde de echte
 *   eigenaar buiten door vijf keer zijn adres in te vullen.
 */
class ThrottlePasswordChecks
{
    /** Schermen waar je je huidige wachtwoord invult, met het veld waarin dat staat. */
    private const MET_WACHTWOORD = [
        'password.confirm.store' => 'password',
        'password.settings.update' => 'current_password',
        'profile.update' => 'current_password',
        'profile.destroy' => 'password',
        'sessions.destroy' => 'sessions_password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        [$emmers, $veld] = $this->emmers($request);

        foreach ($emmers as $sleutel => [$grens]) {
            if (RateLimiter::tooManyAttempts($sleutel, $grens)) {
                $minuten = (int) ceil(RateLimiter::availableIn($sleutel) / 60);

                throw ValidationException::withMessages([
                    $veld => 'Te veel pogingen. Probeer het over '.$minuten.' '.($minuten === 1 ? 'minuut' : 'minuten').' opnieuw.',
                ])->status(429);
            }
        }

        foreach ($emmers as $sleutel => [, $verval]) {
            RateLimiter::hit($sleutel, $verval);
        }

        return $next($request);
    }

    /** @return array{array<string, array{int, int}>, string} */
    private function emmers(Request $request): array
    {
        $veld = self::MET_WACHTWOORD[$request->route()?->getName()] ?? null;

        if ($veld !== null && $request->user() !== null && $request->filled($veld)) {
            $id = $request->user()->getAuthIdentifier();

            return [[
                'wachtwoordcontrole|minuut|'.$id => [5, 60],
                'wachtwoordcontrole|uur|'.$id => [20, 3600],
            ], $veld];
        }

        if ($request->isMethod('POST') && $request->routeIs('password.email', 'password.update')) {
            return [[
                'wachtwoordherstel|adres|'.mb_strtolower($request->string('email')->toString()).'|'.$request->ip() => [5, 3600],
                'wachtwoordherstel|ip|'.$request->ip() => [20, 3600],
            ], 'email'];
        }

        return [[], ''];
    }
}
