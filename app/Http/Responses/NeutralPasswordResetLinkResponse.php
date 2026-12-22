<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hetzelfde antwoord op "wachtwoord vergeten", of het adres nu bestaat of niet.
 *
 * Anders kan iemand van buiten nagaan wie hier een account heeft. Wat er echt
 * gebeurde staat in het log, zonder e-mailadres: genoeg om een storing te zien.
 */
class NeutralPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct(private readonly string $status) {}

    public function toResponse($request): Response
    {
        Log::info('Herstelmail niet verstuurd', ['reden' => $this->status]);

        return $request->wantsJson()
            ? response()->json(['message' => trans('passwords.sent')])
            : back()->with('status', trans('passwords.sent'));
    }
}
