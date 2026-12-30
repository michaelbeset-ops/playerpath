<?php

namespace App\Notifications;

use App\Models\MatchAnalysis;
use App\Notifications\Concerns\SendsFromSchool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aan de klant: de wedstrijdanalyse staat klaar. */
class WedstrijdanalyseKlaar extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    public function __construct(public MatchAnalysis $analysis) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable->wantsEmail('rapport') ? ['mail', 'database'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $naam = $this->analysis->player->first_name;
        $kop = "De wedstrijdanalyse van {$naam} staat klaar";

        $bericht = $this->schoolMail($notifiable)->subject($kop)->greeting($kop)
            ->line("De trainer heeft gekeken naar de wedstrijd tegen {$this->analysis->opponent} op {$this->analysis->played_on->translatedFormat('j F')}.");

        // Zonder account is er niets om op in te loggen; de analyse zelf hoort
        // niet in een mail.
        $bericht = $notifiable->is_guest ?? false
            ? $this->accountAanbod($bericht->line('Je leest hem in je account.'))
            : $bericht->action('Lees de analyse', route('trajectories.show', $this->analysis->player_id));

        return $bericht->salutation($this->schoolSalutation($notifiable));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'wedstrijdanalyse',
            'title' => "De wedstrijdanalyse van {$this->analysis->player->first_name} staat klaar",
            'body' => 'Tegen '.$this->analysis->opponent,
            'url' => "/players/{$this->analysis->player_id}/traject",
        ];
    }
}
