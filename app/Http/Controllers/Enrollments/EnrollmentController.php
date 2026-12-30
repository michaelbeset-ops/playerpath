<?php

namespace App\Http\Controllers\Enrollments;

use App\Actions\Enrollments\ApproveEnrollment;
use App\Actions\Enrollments\CancelEnrollment;
use App\Actions\Enrollments\DeclineEnrollment;
use App\Actions\Enrollments\PlanPrivateTraining;
use App\Actions\Payments\PrivateLessonBilling;
use App\Enums\EnrollmentStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Location;
use App\Models\Payment;
use App\Models\User;
use App\Rules\TrainerOfSchool;
use App\Support\Money\Money;
use App\Support\Pagination\LoadMore;
use App\Support\Payments\PaymentLink;
use App\Support\Status\TransitionException;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * De inschrijvingen-inbox van de eigenaar.
 *
 * Gegroepeerd op wat er van de school gevraagd wordt: goedkeuren, wachten op
 * betaling (met de mogelijkheid de betaling te markeren), de wachtlijst, en
 * wat afgehandeld is. De statusmachine bepaalt welke knoppen er staan.
 */
class EnrollmentController extends Controller
{
    /** Afgehandeld groeit elk seizoen; dat komt per dertig. */
    public const AFGEHANDELD_PER_PAGINA = 30;

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Enrollment::class);

        $relaties = ['product', 'paymentOption', 'order.payments', 'slots.training'];

        // Wat nog om een handeling vraagt staat er altijd helemaal: een
        // aanvraag die op pagina drie staat wordt niet goedgekeurd.
        $openStatussen = collect(EnrollmentStatus::cases())
            ->filter(fn (EnrollmentStatus $s) => $s->isOpen())
            ->map(fn (EnrollmentStatus $s) => $s->value)
            ->values()
            ->all();

        $open = Enrollment::with($relaties)->whereIn('status', $openStatussen)->orderBy('created_at')->orderBy('id')->get();

        // Wat afgehandeld is groeit alleen maar; dat komt per pagina.
        [$afgehandeld, $afgehandeldPagina] = LoadMore::slice(
            Enrollment::with($relaties)->whereNotIn('status', $openStatussen)->orderByDesc('updated_at')->orderByDesc('id'),
            $request,
            'handled',
            self::AFGEHANDELD_PER_PAGINA,
        );

        $alle = $open->concat($afgehandeld);

        // Welke rekeningen openstaan zegt de scope op Payment; één query voor alles.
        $openstaand = Payment::query()
            ->outstanding()
            ->whereIn('order_id', $alle->pluck('order_id')->filter()->unique()->values())
            ->pluck('id')
            ->all();

        $achteraf = PrivateLessonBilling::paysAfter($request->user()->school);

        $vorm = fn (Enrollment $e) => [
            'id' => $e->id,
            'child_name' => $e->child_name,
            'age' => $e->age,
            'date_of_birth' => $e->date_of_birth->format('d-m-Y'),
            'position' => $e->position->label(),
            'guardian_name' => $e->guardian_name,
            'guardian_email' => $e->guardian_email,
            'guardian_phone' => $e->guardian_phone,
            'relationship' => $e->relationship,
            'plan' => $e->product?->name,
            'payment_option' => $e->paymentOption?->describe(),
            'order_total' => $e->order ? Money::format($e->order->total_cents) : null,
            'order_status' => $e->order?->status->label(),
            'waitlist' => $e->status === EnrollmentStatus::Waitlist,
            'payment_method' => $e->payment_method?->label(),
            'note' => $e->note,
            // De voorkeursdagen staan er apart bij, als dagen in plaats van losse sleutels.
            'details' => Arr::except($e->details ?? [], ['preferred_dates', 'preferred_dayparts']) ?: null,
            'preferred' => $e->preferredDates() === [] ? null : [
                'dates' => array_map(fn (CarbonImmutable $dag) => [
                    'value' => $dag->toDateString(),
                    'label' => $dag->translatedFormat('D j M'),
                    'past' => $dag->isBefore(today()),
                ], $e->preferredDates()),
                'dayparts' => $e->preferredDayparts(),
            ],
            'status' => $e->status->value,
            'status_label' => $e->status === EnrollmentStatus::AwaitingApproval && $e->isPrivateRequest()
                ? 'Nog inplannen'
                : $e->status->label(),
            'received' => $e->created_at->diffForHumans(),
            'handled_at' => $e->handled_at?->format('d-m-Y'),
            'player_id' => $e->player_id,
            // Een privétraining keur je niet goed maar plan je in.
            'can_approve' => $e->status === EnrollmentStatus::Waitlist
                || ($e->status === EnrollmentStatus::AwaitingApproval && ! $e->isPrivateRequest()),
            'can_plan' => $e->canBePlanned(),
            'location_id' => $e->product?->location_id,
            'proposal' => $e->proposal === null || ! $e->canBePlanned() ? null : [
                'when' => CarbonImmutable::parse($e->proposal['starts_at'])->translatedFormat('l j F \o\m H:i'),
                'status' => $e->proposal['status'],
                'reply' => $e->proposal['reply'],
            ],
            'pay_after' => $achteraf,
            'planned' => ($training = $e->isPrivateRequest() ? $e->plannedTraining() : null) === null ? null : [
                'id' => $training->id,
                'when' => $training->starts_at->translatedFormat('l j F').' · '.$training->starts_at->format('H:i').' – '.$training->ends_at->format('H:i'),
            ],
            'can_decline' => $e->status->canTransitionTo(EnrollmentStatus::Declined),
            // Een ingeplande privétraining moet je ook kunnen annuleren als er
            // nog niet betaald is; anders blijft hij in de agenda staan.
            'can_cancel' => $e->status->isSettled()
                || ($e->isPrivateRequest() && in_array($e->status, [EnrollmentStatus::AwaitingPayment, EnrollmentStatus::PaymentFailed], strict: true)),
            // Uit de geladen rekeningen, niet per regel een query.
            'first_payment_id' => $e->order?->payments
                ->filter(fn (Payment $p) => in_array($p->id, $openstaand, strict: true))
                ->sortBy([['due_on', 'asc'], ['id', 'asc']])
                ->first()?->id,
        ];

        $school = app(Tenancy::class)->schoolOrFail();

        return Inertia::render('enrollments/Index', [
            'pending' => $open->where('status', EnrollmentStatus::AwaitingApproval)->map($vorm)->values(),
            'awaitingPayment' => $open->whereIn('status', [EnrollmentStatus::AwaitingPayment, EnrollmentStatus::PaymentFailed])->map($vorm)->values(),
            'waitlist' => $open->where('status', EnrollmentStatus::Waitlist)->map($vorm)->values(),
            'handled' => Inertia::merge($afgehandeld->map($vorm)->values()),
            // Het tabblad telt alles wat afgehandeld is, niet alleen wat er geladen is.
            'handledPage' => $afgehandeldPagina,
            // Voor het inplannen van een aangevraagde privétraining.
            'trainers' => User::ofCurrentSchool()
                ->role([Role::Trainer->value, Role::Eigenaar->value])
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]),
            'locations' => Location::active()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Location $l) => ['id' => $l->id, 'name' => $l->name]),
            'formUrl' => route('enroll.show', $school),
        ]);
    }

    public function approve(Request $request, Enrollment $enrollment, ApproveEnrollment $approve): RedirectResponse
    {
        $this->authorize('update', $enrollment);

        try {
            $player = $approve->handle($enrollment, $request->user());
        } catch (RuntimeException $e) {
            return back()->withErrors(['enrollment' => $e->getMessage()]);
        }

        $melding = $enrollment->refresh()->status === EnrollmentStatus::AwaitingPayment
            ? "De inschrijving van {$player->full_name} is goedgekeurd. De ouder heeft een betaalverzoek gekregen."
            : "{$player->full_name} is ingeschreven. De ouder heeft bericht gekregen.";

        return back()->with('status', $melding);
    }

    /**
     * Een aangevraagde privétraining in de agenda zetten, met wat er met de
     * ouder is afgesproken. Dat is meteen de goedkeuring.
     */
    public function plan(Request $request, Enrollment $enrollment, PlanPrivateTraining $inplannen): RedirectResponse
    {
        $this->authorize('update', $enrollment);

        $validated = $request->validate([
            'date' => ['required', 'date', 'after_or_equal:today'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'user_id' => ['nullable', 'integer', new TrainerOfSchool],
            'location_id' => [
                'nullable', 'integer',
                Rule::exists('locations', 'id')->where('school_id', app(Tenancy::class)->id()),
            ],
        ], [
            'date.after_or_equal' => 'Kies een datum vanaf vandaag.',
            'ends_at.after' => 'De eindtijd moet na de begintijd liggen.',
        ], [
            'date' => 'De datum',
            'starts_at' => 'De begintijd',
            'ends_at' => 'De eindtijd',
            'user_id' => 'De trainer',
            'location_id' => 'De locatie',
        ]);

        $dag = CarbonImmutable::parse($validated['date']);

        try {
            $training = $inplannen->handle(
                $enrollment,
                $request->user(),
                $dag->setTimeFromTimeString($validated['starts_at']),
                $dag->setTimeFromTimeString($validated['ends_at']),
                isset($validated['user_id']) ? User::ofCurrentSchool()->find($validated['user_id']) : null,
                isset($validated['location_id']) ? Location::find($validated['location_id']) : null,
            );
        } catch (RuntimeException $e) {
            return back()->withErrors(['enrollment' => $e->getMessage()]);
        }

        return back()->with('status', "De privétraining van {$enrollment->first_name} staat in de agenda op {$training->starts_at->translatedFormat('l j F')} om {$training->starts_at->format('H:i')}. De ouder heeft bericht gekregen.");
    }

    public function decline(Request $request, Enrollment $enrollment, DeclineEnrollment $afwijzen): RedirectResponse
    {
        $this->authorize('update', $enrollment);

        try {
            $afwijzen->handle($enrollment, $request->user());
        } catch (TransitionException) {
            return back()->withErrors(['enrollment' => 'Deze aanmelding is al verder en kan niet meer worden afgewezen. Annuleer hem als dat nodig is.']);
        }

        return back()->with('status', 'De aanmelding is afgewezen. De ouder heeft bericht gekregen.');
    }

    /** Annuleren door de school, met hetzelfde restitutiebeleid als voor een ouder. */
    public function cancel(Request $request, Enrollment $enrollment, CancelEnrollment $annuleer): RedirectResponse
    {
        $this->authorize('cancel', $enrollment);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        try {
            $annuleer->handle($enrollment, $request->user(), $validated['reason'] ?? null);
        } catch (TransitionException $e) {
            return back()->withErrors(['enrollment' => $e->getMessage()]);
        }

        $restitutie = (int) ($enrollment->refresh()->refund_cents ?? 0);

        return back()->with('status', $restitutie > 0
            ? 'Geannuleerd. Volgens je beleid komt er '.Money::format($restitutie).' terug; dat betaal je zelf terug.'
            : 'De inschrijving is geannuleerd.');
    }

    /** De betaallink nog eens, bijvoorbeeld om zelf naar de ouder te sturen. */
    public function paymentLink(Enrollment $enrollment, PaymentLink $link): RedirectResponse
    {
        $this->authorize('update', $enrollment);

        $rekening = $enrollment->order?->payments()->outstanding()->orderBy('due_on')->first();

        abort_if($rekening === null, 404);

        return redirect()->to($link->for($rekening));
    }
}
