<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Een Referer van een andere site telt niet als "vorige pagina".
 *
 * `back()` stuurt naar de Referer, wat daar ook staat. Komt iemand via een
 * vreemde site binnen op een route die terugstuurt, dan zou de app hem
 * terugsturen naar díé site, met het vertrouwen van ons adres erop. Zonder
 * vreemde Referer valt `back()` terug op de vorige pagina uit de sessie.
 */
class IgnoreForeignReferer
{
    public function handle(Request $request, Closure $next): Response
    {
        $referer = $request->headers->get('referer');

        if (filled($referer)) {
            $host = parse_url($referer, PHP_URL_HOST);

            if (! is_string($host) || strcasecmp($host, $request->getHost()) !== 0) {
                $request->headers->remove('referer');
            }
        }

        return $next($request);
    }
}
