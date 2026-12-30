<?php

namespace App\Actions\PrivateLessons;

use App\Actions\Enrollments\PlanPrivateTraining;
use App\Enums\Role;
use App\Models\Enrollment;
use App\Models\Location;
use App\Models\User;
use App\Notifications\TrainingVoorstel;
use App\Notifications\VoorstelBeantwoord;
use App\Support\Trainings\AgendaCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Een tegenvoorstel op een aanvraag: de school noemt een ander moment, de
 * klant zegt ja of nee. Pas bij een ja komt de training in de agenda.
 *
 * Elk voorstel heeft een eigen sleutel die in de link zit. Stuurt de school een
 * nieuw voorstel, dan werkt de link van het vorige niet meer.
 */
class ProposePrivateTraining
{
    public const DAGEN_GELDIG = 14;

    public function __construct(
        protected PlanPrivateTraining $inplannen,
        protected AgendaCheck $agenda,
    ) {}

    public function send(
        Enrollment $enrollment,
        User $door,
        CarbonImmutable $start,
        CarbonImmutable $eind,
        ?User $trainer = null,
        ?Location $locatie = null,
        ?string $bericht = null,
    ): void {
        if (! $enrollment->canBePlanned() || $enrollment->guardian === null) {
            throw new RuntimeException('Voor deze aanvraag kun je geen voorstel meer sturen.');
        }

        $enrollment->forceFill(['proposal' => [
            'key' => Str::random(20),
            'starts_at' => $start->toDateTimeString(),
            'ends_at' => $eind->toDateTimeString(),
            'user_id' => $trainer?->id,
            'location_id' => $locatie?->id,
            'message' => $bericht,
            'by' => $door->id,
            'status' => 'open',
            'reply' => null,
        ]])->save();

        $enrollment->guardian->notify(new TrainingVoorstel($enrollment));
    }

    /** Is dit het voorstel dat nu geldt, en kan er nog op geantwoord worden? */
    public function isOpen(Enrollment $enrollment, string $sleutel): bool
    {
        $voorstel = $enrollment->proposal;

        return $voorstel !== null
            && hash_equals($voorstel['key'], $sleutel)
            && $voorstel['status'] === 'open'
            && CarbonImmutable::parse($voorstel['starts_at'])->isFuture()
            && $enrollment->canBePlanned();
    }

    /** @return bool of de training nu in de agenda staat */
    public function accept(Enrollment $enrollment): bool
    {
        $voorstel = $enrollment->proposal;
        $start = CarbonImmutable::parse($voorstel['starts_at']);
        $eind = CarbonImmutable::parse($voorstel['ends_at']);

        // Er kan iets tussen zijn gekomen sinds het voorstel de deur uit ging.
        if ($this->agenda->overlapping($start, $eind, $voorstel['user_id'])->isNotEmpty()) {
            $this->antwoord($enrollment, 'taken', null);

            return false;
        }

        $this->inplannen->handle(
            $enrollment,
            User::ofCurrentSchool()->findOrFail($voorstel['by']),
            $start,
            $eind,
            $voorstel['user_id'] === null ? null : User::ofCurrentSchool()->find($voorstel['user_id']),
            $voorstel['location_id'] === null ? null : Location::find($voorstel['location_id']),
        );

        $this->antwoord($enrollment->refresh(), 'accepted', null);

        return true;
    }

    public function decline(Enrollment $enrollment, ?string $reactie): void
    {
        $this->antwoord($enrollment, 'declined', $reactie);
    }

    protected function antwoord(Enrollment $enrollment, string $status, ?string $reactie): void
    {
        $enrollment->forceFill(['proposal' => [...$enrollment->proposal, 'status' => $status, 'reply' => $reactie]])->save();

        Notification::send(
            User::ofCurrentSchool()->role(Role::Eigenaar->value)->get(),
            new VoorstelBeantwoord($enrollment),
        );
    }
}
