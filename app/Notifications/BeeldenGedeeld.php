<?php

namespace App\Notifications;

use App\Models\Player;
use App\Notifications\Concerns\SendsFromSchool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aan de klant: er staan nieuwe foto's of video's. Het beeld zelf gaat nooit mee. */
class BeeldenGedeeld extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    public function __construct(public Player $player) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable->wantsEmail('rapport') ? ['mail', 'database'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $kop = "Nieuwe beelden van {$this->player->first_name}";

        $bericht = $this->schoolMail($notifiable)->subject($kop)->greeting($kop)
            ->line('De trainer heeft beelden met je gedeeld. Alleen jullie en de school kunnen ze zien.');

        $bericht = $notifiable->is_guest ?? false
            ? $this->accountAanbod($bericht->line('Je bekijkt ze in je account.'))
            : $bericht->action('Bekijk de beelden', route('trajectories.show', $this->player));

        return $bericht->salutation($this->schoolSalutation($notifiable));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'beelden',
            'title' => "Nieuwe beelden van {$this->player->first_name}",
            'url' => "/players/{$this->player->id}/traject",
        ];
    }
}
