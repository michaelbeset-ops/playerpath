<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\SendsToAccount;
use App\Support\Security\AccountSecurity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/** Naar het nieuwe adres: klik om het te bevestigen. */
class NieuwEmailadres extends Notification implements ShouldQueue
{
    use Queueable, SendsToAccount;

    public string $url;

    public function __construct(public User $account, string $email)
    {
        // Hier en niet in toMail(): de link hoort bij de aanvraag van nu.
        $this->url = URL::temporarySignedRoute('email.confirm', now()->addDay(), [
            'hash' => AccountSecurity::emailHash($account, $email),
        ]);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->schoolMail($notifiable)
            ->subject('Bevestig je nieuwe e-mailadres')
            ->greeting('Bevestig je nieuwe e-mailadres')
            ->line('Klik hieronder om voortaan met dit adres in te loggen op PlayerPath.')
            ->action('E-mailadres bevestigen', $this->url)
            ->line('Moet je eerst inloggen? Gebruik dan nog je oude e-mailadres. De link is een dag geldig.')
            ->line('Heb je dit niet aangevraagd? Dan hoef je niets te doen.')
            ->salutation($this->groet($notifiable));
    }
}
