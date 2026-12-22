<?php

namespace App\Notifications\Concerns;

use App\Models\School;
use App\Support\Mail\MailBrand;

/**
 * Mail over een account, verstuurd naar een los e-mailadres.
 *
 * De ontvanger is hier een adres en geen gebruiker, dus de school komt van het
 * account (`$this->account`). Een eigenaar is klant van PlayerPath en niet van
 * zijn eigen school; die krijgt de mail van ons, net als bij het wachtwoord.
 */
trait SendsToAccount
{
    use SendsFromSchool;

    protected function schoolFor(object $notifiable): ?School
    {
        return $this->account->isEigenaar() ? null : $this->account->school;
    }

    protected function groet(object $notifiable): string
    {
        return 'Met vriendelijke groet, '.($this->schoolName($notifiable) ?? MailBrand::PLATFORM_AFZENDER);
    }
}
