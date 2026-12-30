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

    /** @param  list<Training>  $reeks  alle trainingen, als er meer tegelijk zijn ingepland */
    public function __construct(
        public Training $training,
        public Player $player,
        public ?Payment $payment = null,
        public array $reeks = [],
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        // Gaat altijd uit: dit is een afspraak, geen nieuwsbrief.
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $trainer = $this->training->trainers()->pluck('name')->join(' en ');
        $meer = count($this->reeks) > 1;
        $kop = $meer ? 'De privétrainingen staan gepland' : 'De privétraining staat gepland';

        $bericht = $this->schoolMail($notifiable)->subject($kop)->greeting($kop);

        if ($meer) {
            $bericht->line("{$this->player->first_name} heeft ".count($this->reeks).' keer privétraining:');

            foreach ($this->reeks as $training) {
                $bericht->line('- '.$this->wanneer($training));
            }
        } else {
            $bericht->line("{$this->player->first_name} heeft privétraining op {$this->wanneer($this->training)}.");
        }

        if ($this->training->location) {
            $bericht->line("Locatie: {$this->training->location}.");
        }

        if ($trainer !== '') {
            $bericht->line("Trainer: {$trainer}.");
        }

        $bericht->line('Komt het toch niet uit? Laat het ons dan op tijd weten.');

        $bedrag = $this->payment === null ? null : Money::format($this->payment->amount_cents).($meer ? ' per training' : '');

        if ($this->payment?->pay_after) {
            // De rekening ligt klaar, maar daar vragen we pas na afloop om.
            $bericht->line("Je betaalt achteraf: na de training krijg je een betaalverzoek van **{$bedrag}**.");
        } elseif ($this->payment?->method?->isOffline()) {
            $bericht->line("Er staat **{$bedrag}** open. Dat reken je af bij de school.");
        } elseif ($this->payment !== null) {
            return $bericht
                ->line("Er staat **{$bedrag}** open.")
                ->action($meer ? 'De eerste training betalen' : 'Nu betalen', app(PaymentLink::class)->for($this->payment))
                ->line('De betaallink is '.PaymentLink::DAGEN_GELDIG.' dagen geldig en werkt zonder in te loggen.')
                ->salutation($this->schoolSalutation($notifiable));
        }

        if ($notifiable->is_guest ?? false) {
            return $this->accountAanbod($bericht)->salutation($this->schoolSalutation($notifiable));
        }

        return $bericht
            ->action('Bekijk de training', route('trainings.show', $this->training))
            ->salutation($this->schoolSalutation($notifiable));
    }

    protected function wanneer(Training $training): string
    {
        return "**{$training->starts_at->translatedFormat('l j F')}**, van **{$training->starts_at->format('H:i')} tot {$training->ends_at->format('H:i')}**";
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'privetraining_ingepland',
            'player_id' => $this->player->id,
            'title' => (count($this->reeks) > 1 ? count($this->reeks).' privétrainingen, de eerste' : 'Privétraining')." van {$this->player->first_name} op ".$this->training->starts_at->translatedFormat('l j F').' om '.$this->training->starts_at->format('H:i'),
            'url' => '/trainings/'.$this->training->id,
        ];
    }
}
