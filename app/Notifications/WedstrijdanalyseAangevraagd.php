<?php

namespace App\Notifications;

use App\Models\MatchAnalysis;
use App\Notifications\Concerns\SendsFromSchool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aan de school: een klant wil dat je naar een wedstrijd kijkt. */
class WedstrijdanalyseAangevraagd extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    public function __construct(public MatchAnalysis $analysis) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $naam = $this->analysis->player->first_name;
        $kop = "{$naam} vraagt een wedstrijdanalyse aan";

        $bericht = $this->schoolMail($notifiable)->subject($kop)->greeting($kop)
            ->line("Het gaat om de wedstrijd tegen {$this->analysis->opponent} op {$this->analysis->played_on->translatedFormat('j F')}.");

        if (filled($this->analysis->question)) {
            $bericht->line("Vraag: {$this->analysis->question}");
        }

        if (filled($this->analysis->video_url)) {
            $bericht->line('De link naar de beelden staat bij de aanvraag.');
        }

        return $bericht->action('Bekijk de aanvraag', route('trajectories.show', $this->analysis->player_id))
            ->salutation($this->schoolSalutation($notifiable));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'wedstrijdanalyse',
            'title' => "{$this->analysis->player->first_name} vraagt een wedstrijdanalyse aan",
            'body' => 'Tegen '.$this->analysis->opponent,
            'url' => "/players/{$this->analysis->player_id}/traject",
        ];
    }
}
