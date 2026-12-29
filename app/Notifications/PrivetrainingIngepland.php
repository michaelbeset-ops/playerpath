<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Models\Player;
use App\Models\Training;
use App\Notifications\Concerns\SendsFromSchool;
use App\Support\Money\Money;
use App\Support\Payments\PaymentLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "De privétraining staat gepland": de afspraak zwart op wit, met datum, tijd,
 * plek en trainer, en als er iets openstaat meteen hoe je betaalt.
 */
class PrivetrainingIngepland extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    public function __construct(
        public Training $training,
        public Player $player,
        public ?Payment $payment = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        // Gaat altijd uit: dit is een afspraak, geen nieuwsbrief.
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $dag = $this->training->starts_at->translatedFormat('l j F');
        $tijd = $this->training->starts_at->format('H:i').' tot '.$this->training->ends_at->format('H:i');
        $trainer = $this->training->trainers()->pluck('name')->join(' en ');

        $bericht = $this->schoolMail($notifiable)
            ->subject('De privétraining staat gepland')
            ->greeting('De privétraining staat gepland')
            ->line("{$this->player->first_name} heeft privétraining op **{$dag}**, van **{$tijd}**.");

        if ($this->training->location) {
            $bericht->line("Locatie: {$this->training->location}.");
        }

        if ($trainer !== '') {
            $bericht->line("Trainer: {$trainer}.");
        }

        $bericht->line('Komt het toch niet uit? Laat het ons dan op tijd weten.');

        if ($this->payment === null) {
            return $bericht
                ->action('Bekijk de training', route('trainings.show', $this->training))
                ->salutation($this->schoolSalutation($notifiable));
        }

        $bedrag = Money::format($this->payment->amount_cents);

        if ($this->payment->method?->isOffline()) {
            return $bericht
                ->line("Er staat **{$bedrag}** open. Dat reken je af bij de school.")
                ->action('Bekijk de training', route('trainings.show', $this->training))
                ->salutation($this->schoolSalutation($notifiable));
        }

        return $bericht
            ->line("Er staat **{$bedrag}** open.")
            ->action('Nu betalen', app(PaymentLink::class)->for($this->payment))
            ->line('De betaallink is '.PaymentLink::DAGEN_GELDIG.' dagen geldig en werkt zonder in te loggen.')
            ->salutation($this->schoolSalutation($notifiable));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'privetraining_ingepland',
            'player_id' => $this->player->id,
            'title' => "Privétraining van {$this->player->first_name} op ".$this->training->starts_at->translatedFormat('l j F').' om '.$this->training->starts_at->format('H:i'),
            'url' => '/trainings/'.$this->training->id,
        ];
    }
}
