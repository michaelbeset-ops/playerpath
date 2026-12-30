<?php

namespace App\Notifications;

use App\Actions\PrivateLessons\ProposePrivateTraining;
use App\Models\Enrollment;
use App\Models\Location;
use App\Notifications\Concerns\SendsFromSchool;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * De school stelt een moment voor op een aanvraag. Antwoorden gaat via een
 * ondertekende link, zonder in te loggen.
 */
class TrainingVoorstel extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    /** @var array<string, mixed> het voorstel van nu; een later voorstel heeft een eigen bericht */
    public array $voorstel;

    public function __construct(public Enrollment $enrollment)
    {
        $this->voorstel = $enrollment->proposal ?? [];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        // Gaat altijd uit: de klant moet hierop antwoorden.
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $start = CarbonImmutable::parse($this->voorstel['starts_at']);
        $eind = CarbonImmutable::parse($this->voorstel['ends_at']);
        $locatie = $this->voorstel['location_id'] === null
            ? $this->enrollment->product?->location
            : Location::whereKey($this->voorstel['location_id'])->value('name');

        $bericht = $this->schoolMail($notifiable)
            ->subject('Een voorstel voor je privétraining')
            ->greeting('Komt dit moment uit?')
            ->line("Voor {$this->enrollment->first_name} stellen we voor: **{$start->translatedFormat('l j F')}**, van **{$start->format('H:i')} tot {$eind->format('H:i')}**.");

        if ($locatie) {
            $bericht->line("Locatie: {$locatie}.");
        }

        if (filled($this->voorstel['message'])) {
            $bericht->line($this->voorstel['message']);
        }

        return $bericht
            ->action('Bekijk het voorstel', $this->url())
            ->line('Daar zeg je of het uitkomt. De training staat pas vast als je akkoord gaat. Je hoeft niet in te loggen.')
            ->salutation($this->schoolSalutation($notifiable));
    }

    protected function url(): string
    {
        return URL::temporarySignedRoute('proposal.show', now()->addDays(ProposePrivateTraining::DAGEN_GELDIG), [
            'enrollment' => $this->enrollment->id,
            'voorstel' => $this->voorstel['key'],
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'training_voorstel',
            'enrollment_id' => $this->enrollment->id,
            'title' => 'Voorstel voor een privétraining op '.CarbonImmutable::parse($this->voorstel['starts_at'])->translatedFormat('l j F \o\m H:i'),
            'url' => $this->url(),
        ];
    }
}
