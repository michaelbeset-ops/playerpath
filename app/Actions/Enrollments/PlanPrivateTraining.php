<?php

namespace App\Actions\Enrollments;

use App\Actions\Payments\PrivateLessonBilling;
use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\Location;
use App\Models\Payment;
use App\Models\Slot;
use App\Models\Training;
use App\Models\User;
use App\Notifications\PrivetrainingIngepland;
use App\Support\Invoices\InvoiceBook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Een aangevraagde privétraining inplannen.
 *
 * Een ouder vraagt aan zonder moment te kiezen; de school neemt contact op en
 * legt hier vast wat er is afgesproken. Inplannen is meteen de goedkeuring:
 * pas nu ontstaat de rekening, want betalen voor een training zonder datum is
 * precies waar een ouder over belt.
 *
 * De afspraak wordt een geboekt moment (Slot) met een echte training eraan,
 * net als bij BookSlot. Agenda, aanwezigheid en rapporten werken dus vanzelf.
 *
 * Is de training verwijderd of afgezegd, dan kan dezelfde aanvraag opnieuw
 * ingepland worden, zonder tweede rekening.
 */
class PlanPrivateTraining
{
    public function __construct(
        protected ApproveEnrollment $goedkeuren,
        protected PrivateLessonBilling $rekening,
        protected InvoiceBook $facturen,
    ) {}

    public function handle(
        Enrollment $enrollment,
        User $eigenaar,
        CarbonImmutable $start,
        CarbonImmutable $eind,
        ?User $trainer = null,
        ?Location $locatie = null,
    ): Training {
        $training = DB::transaction(function () use ($enrollment, $eigenaar, $start, $eind, $trainer, $locatie) {
            // Vers en op slot: twee keer tikken mag geen twee trainingen geven.
            $vers = Enrollment::whereKey($enrollment->id)->lockForUpdate()->firstOrFail();

            if (! $vers->canBePlanned()) {
                throw new RuntimeException('Deze aanvraag is al ingepland of afgehandeld.');
            }

            if ($vers->player === null) {
                throw new RuntimeException('Bij deze aanvraag hoort geen speler meer.');
            }

            $aanbod = $vers->product;

            // Een moment waarvan de training is verwijderd: dat was de vorige poging.
            $vers->slots()->whereDoesntHave('training')->delete();

            $locatie ??= $aanbod->venue;

            $moment = Slot::create([
                'product_id' => $aanbod->id,
                'user_id' => $trainer?->id,
                'starts_at' => $start,
                'ends_at' => $eind,
                'location_id' => $locatie?->id,
                'location' => $locatie?->name ?? $aanbod->location,
                'player_id' => $vers->player_id,
                'enrollment_id' => $vers->id,
                'booked_at' => now(),
            ]);

            $training = Training::create([
                'group_id' => null,
                'slot_id' => $moment->id,
                'starts_at' => $start,
                'ends_at' => $eind,
                'location_id' => $moment->location_id,
                'location' => $moment->location,
            ]);

            if ($trainer !== null) {
                $training->trainers()->sync([$trainer->id]);
            }

            if ($vers->status === EnrollmentStatus::AwaitingApproval) {
                // Zonder eigen mail: het bericht hieronder zegt alles in één keer.
                $this->goedkeuren->handle($vers, $eigenaar, notify: false);
            } else {
                // Opnieuw ingepland: de rekening die met de vorige training verviel komt terug.
                $this->rekening->restore($moment);
            }

            // Een rekening die je vooraf betaalt krijgt meteen haar factuur.
            $vers->order?->payments()->outstanding()->requested()->get()
                ->each(fn (Payment $rekening) => $this->facturen->issue($rekening));

            return $training;
        });

        // Na de transactie: een mislukte opslag mag nooit alsnog een mail opleveren.
        $enrollment->refresh();

        $rekening = $enrollment->order?->payments()->outstanding()->orderBy('due_on')->orderBy('id')->first();
        $enrollment->guardian?->notify(new PrivetrainingIngepland($training, $enrollment->player, $rekening));

        return $training;
    }
}
