<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\SendsToAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Er is iets veranderd aan je account": zodat je het merkt als jij het niet was.
 *
 * Niet uit te zetten bij de meldingsvoorkeuren. Wie in een account zit zou deze
 * mail anders als eerste uitzetten.
 */
class BeveiligingGewijzigd extends Notification implements ShouldQueue
{
    use Queueable, SendsToAccount;

    public const WACHTWOORD = 'wachtwoord';

    public const EMAIL = 'email';

    public const TWEESTAPS_AAN = 'tweestaps_aan';

    public const TWEESTAPS_UIT = 'tweestaps_uit';

    public const BETAALREKENING = 'betaalrekening';

    public function __construct(public User $account, public string $soort) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$kop, $regel] = match ($this->soort) {
            self::WACHTWOORD => ['Je wachtwoord is gewijzigd', 'Het wachtwoord van je account is zojuist gewijzigd. Op andere apparaten ben je uitgelogd.'],
            self::EMAIL => ['Je e-mailadres wordt gewijzigd', 'Voor je account is een ander e-mailadres opgegeven. Zodra dat bevestigd is, log je daarmee in.'],
            self::TWEESTAPS_AAN => ['Tweestapsverificatie staat aan', 'Bij het inloggen vragen we voortaan ook om een code uit de app op je telefoon.'],
            self::TWEESTAPS_UIT => ['Tweestapsverificatie staat uit', 'Bij het inloggen vragen we alleen nog om je wachtwoord.'],
            self::BETAALREKENING => ['De betaalrekening van je school is gewijzigd', 'Op je school is een andere rekening ingesteld voor online betalingen, of de koppeling is weggehaald.'],
        };

        return $this->schoolMail($notifiable)
            ->subject($kop)
            ->greeting($kop)
            ->line($regel)
            ->line('Heb je dit zelf gedaan? Dan hoef je niets te doen.')
            ->line('Was jij het niet? Kies dan meteen een nieuw wachtwoord en neem contact met ons op.')
            ->action('Nieuw wachtwoord kiezen', route('password.request'))
            ->salutation($this->groet($notifiable));
    }
}
