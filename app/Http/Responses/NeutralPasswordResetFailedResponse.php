<?php

namespace App\Http\Responses;

use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Een herstellink die niet werkt krijgt altijd dezelfde uitleg, ook als het
 * adres niet bestaat. Zie NeutralPasswordResetLinkResponse.
 */
class NeutralPasswordResetFailedResponse implements FailedPasswordResetResponse
{
    public function __construct(string $status) {}

    public function toResponse($request): Response
    {
        throw ValidationException::withMessages(['email' => trans('passwords.token')]);
    }
}
