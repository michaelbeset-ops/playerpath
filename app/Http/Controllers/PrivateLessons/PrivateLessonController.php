<?php

namespace App\Http\Controllers\PrivateLessons;

use App\Actions\Payments\PrivateLessonBilling;
use App\Actions\PrivateLessons\CreateCustomer;
use App\Actions\PrivateLessons\PlanPrivateLessons;
use App\Actions\Trajectories\StartTrajectory;
use App\Enums\PlayerPosition;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\Player;
use App\Models\Product;
use App\Models\Training;
use App\Models\User;
use App\Rules\TrainerOfSchool;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Money\Money;
use App\Support\Tenancy\Tenancy;
use App\Support\Trainings\AgendaCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * De eigenaar zet zelf een privétraining in de agenda en hangt er een klant
 * aan: een bestaande speler, of een nieuwe klant met alleen een naam en een
 * e-mailadres. Er hoort een rekening bij, dus dit is van de eigenaar.
 */
class PrivateLessonController extends Controller
{
    public function create(Request $request, AgendaCheck $agenda): Response
    {
        $this->authorize('create', Product::class);

        // "Volgende week weer": dezelfde klant, dag en tijd, een week later.
        $vorige = $request->integer('vervolg')
            ? Training::with(['slot', 'trainers'])->whereNotNull('slot_id')->find($request->integer('vervolg'))
            : null;
        $speler = $vorige?->slot?->player_id ?? ($request->integer('speler') ?: null);

        $dag = $this->dag($request->string('datum')->toString())
            ?? ($vorige === null ? null : $this->eerstvolgende($vorige->starts_at->toImmutable(), $speler));

        return Inertia::render('trainings/PlanPrivate', [
            'products' => $this->aanbod()->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'amount' => Money::format($p->amount_cents),
                'is_free' => $p->amount_cents === 0,
                'location_id' => $p->location_id,
            ])->values(),
            'players' => Player::query()->active()->with(['guardians:id,name', 'trajectories' => fn ($q) => $q->active()->latest('starts_on')])->orderBy('first_name')->orderBy('last_name')->get()
                ->map(fn (Player $p) => [
                    'id' => $p->id,
                    'name' => $p->full_name,
                    'guardian' => $p->guardians->first()?->name,
                    'is_regular' => $p->is_regular,
                    'trajectory' => $p->trajectories->first()?->only(['id', 'name']),
                ]),
            'useTrajectories' => EnrollmentSettings::for($request->user()->school)->privateLessons('trajectories'),
            'trainers' => User::ofCurrentSchool()
                ->role([Role::Trainer->value, Role::Eigenaar->value])
                ->whereNull('deactivated_at')
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]),
            'locations' => Location::active()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Location $l) => ['id' => $l->id, 'name' => $l->name]),
            'positions' => PlayerPosition::options(),
            'payAfter' => PrivateLessonBilling::paysAfter($request->user()->school),
            'preset' => [
                'player_id' => $speler,
                'product_id' => $vorige?->slot?->product_id,
                'date' => $dag?->toDateString(),
                'starts_at' => $vorige?->starts_at->format('H:i'),
                'ends_at' => $vorige?->ends_at->format('H:i'),
                'user_id' => $vorige?->trainers->first()?->id,
                'location_id' => $vorige?->location_id,
            ],
            // Wat er die dag al staat; het scherm vraagt dit opnieuw op bij een andere datum.
            'agenda' => $dag === null ? null : ['date' => $dag->toDateString(), 'items' => $agenda->day($dag)],
        ]);
    }

    public function store(Request $request, CreateCustomer $klant, PlanPrivateLessons $inplannen, AgendaCheck $agenda, StartTrajectory $traject): RedirectResponse
    {
        $this->authorize('create', Product::class);

        $schoolId = app(Tenancy::class)->id();
        $nieuw = $request->input('player_id') === null;

        $validated = $request->validate([
            'player_id' => ['nullable', 'integer', Rule::exists('players', 'id')->where('school_id', $schoolId)->where('is_active', true)],
            'guardian_name' => [Rule::requiredIf($nieuw), 'nullable', 'string', 'max:255'],
            'guardian_email' => [Rule::requiredIf($nieuw), 'nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'first_name' => [Rule::requiredIf($nieuw), 'nullable', 'string', 'max:255'],
            'last_name' => [Rule::requiredIf($nieuw), 'nullable', 'string', 'max:255'],
            'date_of_birth' => [Rule::requiredIf($nieuw), 'nullable', 'date', 'before:today', 'after:'.now()->subYears(80)->toDateString()],
            'position' => [Rule::requiredIf($nieuw), 'nullable', Rule::enum(PlayerPosition::class)],
            'is_regular' => ['boolean'],
            'product_id' => ['required', 'integer', Rule::in($this->aanbod()->modelKeys())],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
            'weeks' => ['required', 'integer', 'between:1,26'],
            'user_id' => ['nullable', 'integer', new TrainerOfSchool],
            // Bij een traject zetten: geen, het lopende, of een nieuw.
            'trajectory' => ['nullable', 'in:none,current,new'],
            'trajectory_name' => ['required_if:trajectory,new', 'nullable', 'string', 'max:80'],
            'trajectory_goal' => ['nullable', 'string', 'max:1000'],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('school_id', $schoolId)],
        ], [
            'player_id.exists' => 'Kies een klant uit de lijst.',
            'guardian_email.unique' => 'Dit e-mailadres is al van een klant of medewerker. Kies de klant uit de lijst, of gebruik een ander adres.',
            'product_id.in' => 'Kies een privétraining uit je aanbod.',
            'date.after_or_equal' => 'Kies een datum vanaf vandaag.',
            'trajectory_name.required_if' => 'Geef het traject een naam.',
            'ends_at.after' => 'De eindtijd moet na de begintijd liggen.',
            'date_of_birth.before' => 'De geboortedatum moet in het verleden liggen.',
        ], [
            'player_id' => 'De klant', 'guardian_name' => 'De naam', 'guardian_email' => 'Het e-mailadres',
            'first_name' => 'De voornaam', 'last_name' => 'De achternaam', 'date_of_birth' => 'De geboortedatum',
            'position' => 'De positie', 'product_id' => 'Het aanbod', 'date' => 'De datum',
            'starts_at' => 'De begintijd', 'ends_at' => 'De eindtijd', 'weeks' => 'Het aantal weken',
            'user_id' => 'De trainer', 'location_id' => 'De locatie',
            'trajectory_name' => 'De naam van het traject', 'trajectory_goal' => 'Het doel',
        ]);

        $dag = CarbonImmutable::parse($validated['date']);
        $start = $dag->setTimeFromTimeString($validated['starts_at']);
        $eind = $dag->setTimeFromTimeString($validated['ends_at']);
        $weken = (int) $validated['weeks'];
        $trainer = isset($validated['user_id']) ? User::ofCurrentSchool()->find($validated['user_id']) : null;

        // Vooraf kijken: hierna staat de training er zelf tussen.
        $dubbel = collect(range(0, $weken - 1))
            ->filter(fn (int $week) => $agenda->overlapping($start->addWeeks($week), $eind->addWeeks($week), $trainer?->id)->isNotEmpty())
            ->map(fn (int $week) => $start->addWeeks($week)->translatedFormat('j F'));

        [$speler, $trainingen] = DB::transaction(function () use ($validated, $nieuw, $klant, $inplannen, $start, $eind, $weken, $trainer, $request, $traject) {
            $speler = $nieuw
                ? $klant->handle($validated['guardian_name'], $validated['guardian_email'], [
                    'first_name' => $validated['first_name'],
                    'last_name' => $validated['last_name'],
                    'date_of_birth' => $validated['date_of_birth'],
                    'position' => $validated['position'],
                    'is_regular' => (bool) ($validated['is_regular'] ?? false),
                ])
                : Player::findOrFail($validated['player_id']);

            $trainingen = $inplannen->handle(
                $speler,
                Product::findOrFail($validated['product_id']),
                $start,
                $eind,
                $weken,
                $trainer,
                isset($validated['location_id']) ? Location::find($validated['location_id']) : null,
            );

            $this->bijTraject($request, $traject, $speler, $trainingen, $validated);

            return [$speler, $trainingen];
        });

        $melding = $trainingen->count() === 1
            ? "De training van {$speler->first_name} staat in de agenda op {$start->translatedFormat('l j F')} om {$start->format('H:i')}."
            : "Er staan {$trainingen->count()} trainingen van {$speler->first_name} in de agenda, vanaf {$start->translatedFormat('l j F')}.";

        $melding .= $speler->guardians()->exists() ? ' De klant heeft bericht gekregen.' : ' Er is nog geen ouder gekoppeld, dus er is geen bericht verstuurd.';

        if ($dubbel->isNotEmpty()) {
            $melding .= " Let op: op {$dubbel->join(', ', ' en ')} stond er al iets op die tijd.";
        }

        return redirect()->route('trainings.show', $trainingen->first())->with('status', $melding);
    }

    /**
     * @param  iterable<int, Training>  $trainingen
     * @param  array<string, mixed>  $validated
     */
    protected function bijTraject(Request $request, StartTrajectory $traject, Player $speler, iterable $trainingen, array $validated): void
    {
        if (! EnrollmentSettings::for($request->user()->school)->privateLessons('trajectories')) {
            return;
        }

        $wat = $validated['trajectory'] ?? 'none';

        if ($wat === 'new') {
            $data = collect($trainingen);
            $traject->handle($speler, [
                'name' => $validated['trajectory_name'],
                'goal' => $validated['trajectory_goal'] ?? null,
                'starts_on' => $data->min('starts_at')->toDateString(),
                'ends_on' => $data->max('starts_at')->toDateString(),
            ]);
        } elseif ($wat === 'current' && ($lopend = $speler->trajectories()->active()->latest('starts_on')->first()) !== null) {
            $traject->add($lopend, $trainingen);
        }
    }

    /** Een vaste klant kijkt verder vooruit in de agenda; zie Instellingen privétraining. */
    public function regular(Request $request, Player $player): RedirectResponse
    {
        $this->authorize('update', $player);

        $vast = $request->validate(['is_regular' => ['required', 'boolean']])['is_regular'];
        $player->update(['is_regular' => $vast]);

        return back()->with('status', $vast ? "{$player->first_name} is nu een vaste klant." : "{$player->first_name} is geen vaste klant meer.");
    }

    /** @return Collection<int, Product> */
    protected function aanbod()
    {
        return Product::query()
            ->where('type', ProductType::Privetraining->value)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->reject(fn (Product $p) => $p->isRecurring());
    }

    protected function dag(string $datum): ?CarbonImmutable
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum) && strtotime($datum) !== false ? CarbonImmutable::parse($datum) : null;
    }

    /** De eerste week waarin deze klant op dit moment nog niet staat. */
    protected function eerstvolgende(CarbonImmutable $dag, ?int $speler): CarbonImmutable
    {
        do {
            $dag = $dag->addWeek();
        } while ($dag->isPast() || Training::whereNull('cancelled_at')
            ->where('starts_at', $dag)
            ->whereHas('slot', fn ($q) => $q->where('player_id', $speler))
            ->exists());

        return $dag;
    }
}
