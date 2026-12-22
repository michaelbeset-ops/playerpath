<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uitloggen ruimt ook op wat de browser nog van je bewaart.
 *
 * Op een gedeelde telefoon haalde "terug" anders de vorige pagina's weer
 * tevoorschijn. Inertia gooit de sleutel van zijn versleutelde geschiedenis
 * weg (zie config/inertia.php) en de browser wist zijn cache van deze site.
 */
class LogoutResponse implements LogoutResponseContract
{
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            $response = new JsonResponse('', 204);
        } else {
            Inertia::clearHistory();
            $response = redirect(Fortify::redirects('logout', '/'));
        }

        $response->headers->set('Clear-Site-Data', '"cache"');

        return $response;
    }
}
