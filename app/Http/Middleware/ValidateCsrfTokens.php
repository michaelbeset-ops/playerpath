<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as Base;
use Illuminate\Http\Request;

/**
 * De gewone CSRF-controle, met één uitzondering: het openbare
 * inschrijfformulier zonder sessie.
 *
 * Een school zet dat formulier in een iframe op haar eigen site. Daar slaat
 * de browser de cookies van PlayerPath niet op (SameSite=lax), dus is er
 * geen sessie en geen CSRF-token. Elke inzending kreeg een 419 en de ouder
 * kwam op de startpagina uit.
 *
 * CSRF beschermt een sessie tegen een verzoek dat een andere site namens de
 * gebruiker doet. Een verzoek zónder sessiecookie heeft geen sessie om te
 * misbruiken: het is een anoniem formulier, zoals elk contactformulier. Het
 * indienen logt niemand in (zie SubmitEnrollment). Mét sessiecookie, dus ook
 * een ingelogde ouder, geldt de controle gewoon.
 */
class ValidateCsrfTokens extends Base
{
    /** @var list<string> */
    private const ZONDER_SESSIE = ['enroll.store', 'enroll.preview'];

    protected function inExceptArray($request): bool
    {
        return parent::inExceptArray($request) || self::anoniemFormulier($request);
    }

    public static function anoniemFormulier(Request $request): bool
    {
        return $request->routeIs(...self::ZONDER_SESSIE)
            && ! $request->cookies->has(config('session.cookie'));
    }
}
