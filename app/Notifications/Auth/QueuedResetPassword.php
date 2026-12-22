<?php

namespace App\Notifications\Auth;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Wachtwoord vergeten, via de wachtrij.
 *
 * Direct versturen kostte een paar honderd milliseconden, en alleen als het
 * adres een account had. Aan de responstijd kon je dus aflezen welke
 * e-mailadressen bij PlayerPath bekend zijn, ook al is de melding op het
 * scherm voor iedereen dezelfde. De tekst komt uit ResetPassword::toMailUsing
 * (FortifyServiceProvider) en verandert niet.
 */
class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;
}
