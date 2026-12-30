<?php

namespace App\Notifications;

use App\Actions\Payments\PrivateLessonBilling;
use App\Models\Enrollment;
use App\Notifications\Concerns\SendsFromSchool;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Er is een nieuwe inschrijving." Naar de eigenaar, in de app en per mail.
 */
class NieuweInschrijving extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    public function __construct(public Enrollment $enrollment) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Een privétraining vraagt iets anders van de school: eerst bellen, dan inplannen.
        if ($this->enrollment->isPrivateRequest()) {
            $dagen = collect($this->enrollment->preferredDates())->map(fn ($dag) => $dag->translatedFormat('l j F'))->join(', ', ' of ');
            $dagdelen = $this->enrollment->preferredDayparts();

            return $this->schoolMail($notifiable)
                ->subject("Aanvraag privétraining: {$this->enrollment->child_name}")
                ->greeting("Aanvraag privétraining: {$this->enrollment->child_name}")
                ->line("{$this->enrollment->guardian_name} vraagt een privétraining aan voor {$this->enrollment->child_name} ({$this->enrollment->position->label()}, {$this->enrollment->age} jaar).")
                ->when($dagen !== '', fn (MailMessage $mail) => $mail->line('Dit komt uit: '.$dagen.($dagdelen === null ? '.' : ", in de {$dagdelen}.")))
                ->line('Neem contact op om een moment af te spreken en zet de training daarna in de agenda. Telefoonnummer en e-mailadres van de ouder staan bij de aanvraag.')
                ->action('Bekijk de aanvraag', route('enrollments.index'))
                ->line(PrivateLessonBilling::paysAfter($this->enrollment->school)
                    ? 'De ouder krijgt het betaalverzoek na de training.'
                    : 'Er is nog niets betaald. De ouder krijgt het betaalverzoek zodra je de training inplant.')
                ->salutation($this->schoolSalutation($notifiable));
        }

        return $this->schoolMail($notifiable)
            ->subject("Nieuwe inschrijving: {$this->enrollment->child_name}")
            ->greeting("Nieuwe inschrijving: {$this->enrollment->child_name}")
            ->line("{$this->enrollment->guardian_name} heeft {$this->enrollment->child_name} ({$this->enrollment->position->label()}, {$this->enrollment->age} jaar) ingeschreven.")
            ->line($this->enrollment->product ? "Gewenst tarief: {$this->enrollment->product->name}." : 'Er is nog geen tarief gekozen.')
            ->action('Bekijk de inschrijving', route('enrollments.index'))
            ->line('Zolang je hem niet goedkeurt is er niets betaald en staat het kind niet in een groep.')
            ->salutation($this->schoolSalutation($notifiable));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'nieuwe_inschrijving',
            'enrollment_id' => $this->enrollment->id,
            'title' => ($this->enrollment->isPrivateRequest() ? 'Aanvraag privétraining: ' : 'Nieuwe inschrijving: ').$this->enrollment->child_name,
            'url' => '/enrollments',
        ];
    }
}
