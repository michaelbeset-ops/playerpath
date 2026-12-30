<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Platform\ImpersonationController;
use App\Support\Platform\PlatformAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wie meekijkt komt niet aan het account waarin hij meekijkt.
 *
 * Bekijken als een ander is er voor hulp, niet om zijn wachtwoord,
 * e-mailadres, tweestapsverificatie of account te veranderen. Dat zou bovendien
 * op naam van de ander gebeuren. De schermen zelf blijven te bekijken, behalve
 * de tweestapsverificatie: daar staan geheimen op.
 */
class BlockAccountManagementWhileImpersonating
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && ImpersonationController::verlopen($request)) {
            return $request->expectsJson()
                ? abort(409, 'Het meekijken is gestopt.')
                : redirect('/beheer')->with('status', 'Het meekijken is na een uur vanzelf gestopt. Je bent terug in het platformbeheer.');
        }

        $geheim = $request->routeIs('two-factor.*', 'email.confirm');
        $wijziging = ! $request->isMethodSafe() && $request->routeIs(
            'profile.*',
            'password.settings.update',
            'password.confirm.store',
            'sessions.destroy',
            'notifications.preferences.update',
            // Waar het geld van de school heen gaat, bepaalt de school zelf.
            'payment-account.update',
            'payment-account.destroy',
        );

        if (($geheim || $wijziging) && $request->hasSession() && $request->session()->has(ImpersonationController::SESSIE)) {
            return redirect()->route('profile.edit')
                ->with('error', 'Tijdens het meekijken kun je dit account niet wijzigen.');
        }

        $response = $next($request);

        // Alles wat een beheerder tijdens het meekijken verandert, komt op
        // zijn naam in het logboek. Anders staat er later alleen dat "de
        // eigenaar" een speler verwijderde of een betaling op ontvangen zette.
        if (! $request->isMethodSafe()
            && ! $request->routeIs('impersonate.stop', 'platform.impersonate')
            && $request->hasSession()
            && $request->session()->has(ImpersonationController::SESSIE)
            && $request->user() !== null) {
            app(PlatformAudit::class)->account(
                $request->user(),
                'impersonation.action',
                $request->method().' '.($request->route()?->getName() ?? $request->path()),
                ['path' => '/'.ltrim($request->path(), '/'), 'status' => $response->getStatusCode()],
            );
        }

        return $response;
    }
}
