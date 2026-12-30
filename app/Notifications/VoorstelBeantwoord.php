<?php

namespace App\Notifications;

use App\Models\Enrollment;
use App\Notifications\Concerns\SendsFromSchool;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aan de eigenaar: wat de klant op het voorstel zei. */
class VoorstelBeantwoord extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    /** @var array<string, mixed> */
    public array $voorstel;

    public function __construct(public Enrollment $enrollment)
    {
        $this->voorstel = $enrollment->proposal ?? [];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $wanneer = CarbonImmutable::parse($this->voorstel['starts_at'])->translatedFormat('l j F \o\m H:i');

        $bericht = $this->schoolMail($notifiable)
            ->subject($this->titel())
            ->greeting($this->titel())
            ->line(match ($this->voorstel['status']) {
                'accepted' => "{$this->enrollment->guardian_name} is akkoord met {$wanneer}. De training staat in de agenda.",
                'taken' => "{$this->enrollment->guardian_name} was akkoord met {$wanneer}, maar op dat moment staat er inmiddels een andere training. Er is niets ingepland; stuur een nieuw voorstel.",
                default => "Voor {$this->enrollment->guardian_name} komt {$wanneer} niet uit.",
            });

        if (filled($this->voorstel['reply'])) {
            $bericht->line("Reactie: {$this->voorstel['reply']}");
        }

        return $bericht
            ->action('Bekijk de aanvraag', route('enrollments.index'))
            ->salutation($this->schoolSalutation($notifiable));
    }

    protected function titel(): string
    {
        return ($this->voorstel['status'] === 'accepted' ? 'Akkoord: ' : 'Nieuw moment nodig: ').$this->enrollment->child_name;
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'voorstel_beantwoord',
            'enrollment_id' => $this->enrollment->id,
            'title' => $this->titel(),
            'url' => '/enrollments',
        ];
    }
}
