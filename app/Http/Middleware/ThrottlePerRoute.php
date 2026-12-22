<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:N,M` met een teller per route in plaats van één per gebruiker.
 *
 * Laravel telt voor een ingelogde gebruiker alleen op zijn id. Alle routes met
 * een limiet delen dan één teller, en elke route legt die naast zijn eigen
 * maximum: wie veel deed op een ruime route liep vast op een krappe. Hier komt
 * de route erbij, zodat elke limiet over zijn eigen route gaat. Benoemde
 * limiters (`throttle:login`) houden hun eigen sleutel.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();

        return sha1(parent::resolveRequestSignature($request).'|'.($route?->getName() ?? $route?->uri() ?? ''));
    }
}
