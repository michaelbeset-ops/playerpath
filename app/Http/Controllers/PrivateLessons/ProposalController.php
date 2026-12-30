<?php

namespace App\Http\Controllers\PrivateLessons;

use App\Actions\PrivateLessons\ProposePrivateTraining;
use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Location;
use App\Models\School;
use App\Models\User;
use App\Rules\TrainerOfSchool;
use App\Support\Features\Features;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Het tegenvoorstel op een aanvraag: versturen doet de eigenaar, antwoorden
 * doet de klant via een ondertekende link, zonder in te loggen.
 */
class ProposalController extends Controller
{
    public function __construct(
        protected ProposePrivateTraining $voorstellen,
        protected Tenancy $tenancy,
    ) {}

    public function store(Request $request, Enrollment $enrollment): RedirectResponse
    {
        $this->authorize('update', $enrollment);

        $validated = $request->validate([
            'date' => ['required', 'date', 'after_or_equal:today'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'user_id' => ['nullable', 'integer', new TrainerOfSchool],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('school_id', $this->tenancy->id())],
            'message' => ['nullable', 'string', 'max:500'],
        ], [
            'date.after_or_equal' => 'Kies een datum vanaf vandaag.',
            'ends_at.after' => 'De eindtijd moet na de begintijd liggen.',
        ], [
            'date' => 'De datum', 'starts_at' => 'De begintijd', 'ends_at' => 'De eindtijd',
            'user_id' => 'De trainer', 'location_id' => 'De locatie', 'message' => 'Het bericht',
        ]);

        $dag = CarbonImmutable::parse($validated['date']);

        try {
            $this->voorstellen->send(
                $enrollment,
                $request->user(),
                $dag->setTimeFromTimeString($validated['starts_at']),
                $dag->setTimeFromTimeString($validated['ends_at']),
                isset($validated['user_id']) ? User::ofCurrentSchool()->find($validated['user_id']) : null,
                isset($validated['location_id']) ? Location::find($validated['location_id']) : null,
                $validated['message'] ?? null,
            );
        } catch (RuntimeException $e) {
            return back()->withErrors(['enrollment' => $e->getMessage()]);
        }

        return back()->with('status', "Het voorstel is verstuurd naar {$enrollment->guardian_name}. Je hoort het zodra er een antwoord is.");
    }

    public function show(int $enrollment, string $voorstel): Response
    {
        $aanvraag = $this->aanvraag($enrollment, $voorstel);
        $gegevens = $aanvraag->proposal;
        $start = CarbonImmutable::parse($gegevens['starts_at']);
        $parameters = ['enrollment' => $aanvraag->id, 'voorstel' => $voorstel];

        return Inertia::render('enrollments/Proposal', [
            // Niet 'school': dat is een gedeelde prop.
            'sender' => ['name' => $aanvraag->school->name, 'phone' => $aanvraag->school->contact_phone],
            'proposal' => [
                'child' => $aanvraag->first_name,
                'day' => $start->translatedFormat('l j F Y'),
                'time' => $start->format('H:i').' tot '.CarbonImmutable::parse($gegevens['ends_at'])->format('H:i'),
                'trainer' => $gegevens['user_id'] === null ? null : User::ofCurrentSchool()->find($gegevens['user_id'])?->name,
                'location' => $gegevens['location_id'] === null
                    ? $aanvraag->product?->location
                    : Location::find($gegevens['location_id'])?->name,
                'message' => $gegevens['message'],
                'status' => $gegevens['status'],
            ],
            'open' => $this->voorstellen->isOpen($aanvraag, $voorstel),
            'answerUrl' => URL::temporarySignedRoute('proposal.answer', now()->addDay(), $parameters),
        ]);
    }

    public function answer(Request $request, int $enrollment, string $voorstel): RedirectResponse
    {
        $aanvraag = $this->aanvraag($enrollment, $voorstel);

        $validated = $request->validate([
            'accept' => ['required', 'boolean'],
            'reply' => ['nullable', 'string', 'max:500'],
        ], [], ['reply' => 'Je bericht']);

        if ($this->voorstellen->isOpen($aanvraag, $voorstel)) {
            try {
                $validated['accept']
                    ? $this->voorstellen->accept($aanvraag)
                    : $this->voorstellen->decline($aanvraag, $validated['reply'] ?? null);
            } catch (RuntimeException $e) {
                return back()->withErrors(['answer' => $e->getMessage()]);
            }
        }

        return redirect()->to(URL::temporarySignedRoute(
            'proposal.show',
            now()->addDays(ProposePrivateTraining::DAGEN_GELDIG),
            ['enrollment' => $aanvraag->id, 'voorstel' => $voorstel],
        ));
    }

    /** De aanvraag achter de link, met de school erbij gezet. Een oud voorstel bestaat niet meer. */
    protected function aanvraag(int $id, string $sleutel): Enrollment
    {
        $aanvraag = Enrollment::withoutSchoolScope()->find($id);

        abort_if($aanvraag?->proposal === null || ! hash_equals($aanvraag->proposal['key'], $sleutel), 404);

        $school = School::findOrFail($aanvraag->school_id);
        abort_unless($school->is_active && Features::enabledFor($school, Feature::Inschrijvingen), 404);

        $this->tenancy->set($school);

        return $aanvraag->load(['product', 'school', 'player', 'guardian', 'slots.training']);
    }
}
