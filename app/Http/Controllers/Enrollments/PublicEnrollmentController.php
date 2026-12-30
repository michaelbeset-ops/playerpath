<?php

namespace App\Http\Controllers\Enrollments;

use App\Actions\Enrollments\SubmitEnrollment;
use App\Actions\Payments\PrivateLessonBilling;
use App\Enums\Daypart;
use App\Enums\Feature;
use App\Enums\PlayerPosition;
use App\Enums\ProductType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ValidateCsrfTokens;
use App\Models\ConsentDocument;
use App\Models\PaymentOption;
use App\Models\Product;
use App\Models\School;
use App\Models\User;
use App\Support\Branding\Branding;
use App\Support\Enrollment\EnrollmentForm;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Enrollment\OrderBuilder;
use App\Support\Features\Features;
use App\Support\Money\Money;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * De openbare inschrijfflow van een school: /inschrijven/{slug}.
 *
 * Geen inlog vooraf. De school komt uit de slug in de URL - dat is hier wél
 * de bron, want er is geen ingelogde gebruiker. Een ouder kiest een aanbod,
 * vult zijn kind(eren) in, maakt onderweg een account, geeft toestemmingen,
 * kiest hoe hij betaalt en ziet vóór het bevestigen precies wat hij betaalt
 * en waarvoor. Is hij al ingelogd, dan staan naam, e-mail en kinderen klaar.
 *
 * Wat hier gecontroleerd wordt en nergens anders: leeftijd en positie ten
 * opzichte van het aanbod, en of het vol zit. Allebei server-side, binnen de
 * school; een pagina die iemand in een tabblad had staan weet niet dat de
 * laatste plek net weg is.
 */
class PublicEnrollmentController extends Controller
{
    public function __construct(
        protected Tenancy $tenancy,
        protected Branding $branding,
        protected EnrollmentForm $form,
        protected OrderBuilder $orders,
        protected SubmitEnrollment $indienen,
    ) {}

    public function show(Request $request, School $school): Response
    {
        $this->openVoorInschrijving($school);

        return $this->pagina($request, $school, session('enrollment_submitted'));
    }

    /**
     * De pagina zelf. Ook het antwoord op een inzending zonder sessie: zie
     * store(). Dan komen de fouten of de bevestiging direct mee, omdat een
     * redirect met een flash-melding zonder sessie niets meer weet.
     *
     * @param  array<string, mixed>|null  $ingediend
     * @param  array<string, string>  $fouten
     */
    protected function pagina(Request $request, School $school, ?array $ingediend, array $fouten = []): Response
    {
        $ouder = $this->ouder($request, $school);

        return $this->tenancy->forSchool($school, function () use ($request, $school, $ouder, $ingediend, $fouten) {
            $instellingen = EnrollmentSettings::for($school);

            $aanbod = Product::query()
                ->where('is_active', true)
                ->with('paymentOptions')
                ->withSpotsTaken()
                ->orderByRaw("type = 'proefles' desc")
                ->orderByRaw('starts_on is null')
                ->orderBy('starts_on')
                ->orderBy('amount_cents')
                ->get()
                // Vol aanbod blijft staan (met wachtlijst, als de school die
                // aan heeft); gesloten en onzichtbaar aanbod verdwijnt.
                ->filter(fn (Product $p) => $p->status->acceptsSignups() && ($instellingen->hasWaitlist() || ! $p->isFull()))
                ->map(fn (Product $p) => $this->form->product($p))
                ->values();

            return Inertia::render('enrollments/Public', [
                // Niet 'school': dat is een gedeelde prop.
                'enrollSchool' => [
                    'name' => $school->name,
                    'slug' => $school->slug,
                    'logo' => $school->logo_path === null ? null : Storage::url($school->logo_path),
                ],
                'products' => $aanbod,
                'selected' => $request->integer('aanbod') ?: null,
                'config' => $this->form->for($school, $instellingen, $ouder),
                // Na het inloggen terug naar deze pagina, met het gekozen aanbod.
                'loginUrl' => route('login', ['redirect' => '/'.ltrim($request->getRequestUri(), '/')]),
                'submitted' => $ingediend,
                ...($fouten === [] ? [] : ['errors' => $fouten]),
            ]);
        });
    }

    public function onSubdomain(Request $request): Response
    {
        $school = $this->branding->fromHost($request->getHost());

        abort_if($school === null, 404);

        return $this->show($request, $school);
    }

    /** Het overzicht: wat betaal je en waarvoor, nog vóór je bevestigt. */
    public function preview(Request $request, School $school): JsonResponse
    {
        $this->openVoorInschrijving($school);

        $ouder = $this->ouder($request, $school);

        return $this->tenancy->forSchool($school, function () use ($request, $school, $ouder) {
            $instellingen = EnrollmentSettings::for($school);
            $validated = $request->validate($this->kindRegels($school, alleenKeuze: true), self::kindMeldingen(), self::kindAttributen());

            $regels = $this->regels($validated['children'], $ouder, $instellingen->hasWaitlist());

            return response()->json($this->orders->build($instellingen, $regels, $ouder, $request->input('code')));
        });
    }

    public function store(Request $request, School $school): RedirectResponse|Response
    {
        $this->openVoorInschrijving($school);

        // Ingesloten op de site van de school (een iframe) is er geen sessie:
        // de browser bewaart de cookie daar niet. Een redirect met een
        // melding in de sessie komt dan leeg aan. Dus het antwoord direct.
        if (ValidateCsrfTokens::anoniemFormulier($request) && $request->header('X-Inertia')) {
            try {
                $this->indienen($request, $school);
            } catch (ValidationException $e) {
                return $this->pagina($request, $school, null, array_map(fn (array $m) => $m[0], $e->errors()));
            }

            return $this->pagina($request, $school, $this->laatsteInzending);
        }

        $this->indienen($request, $school);

        return redirect()
            ->route('enroll.show', $school)
            ->with('enrollment_submitted', $this->laatsteInzending);
    }

    /**
     * Wat de bevestiging over de laatste inzending laat zien.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $laatsteInzending = null;

    protected function indienen(Request $request, School $school): void
    {
        $ouder = $this->ouder($request, $school);

        $this->tenancy->forSchool($school, function () use ($request, $school, $ouder) {
            $instellingen = EnrollmentSettings::for($school);
            $verplicht = collect(ConsentDocument::allForSchool())->where('required', true)->pluck('key')->all();
            $methoden = array_column($this->form->betaalmethoden($school), 'value');

            // Bij een privétraining neemt de school contact op om een moment af
            // te spreken; zonder nummer kan ze dat niet.
            $soorten = Product::query()
                ->whereIn('id', collect($request->input('children'))->pluck('product_id')->filter(fn ($id) => is_numeric($id)))
                ->pluck('type');
            $aanvraag = $soorten->contains(ProductType::Privetraining);

            // Alleen een aanvraag: dan vragen we geen toestemmingen. Er is nog
            // niets afgesproken, en wat niet gevraagd is leggen we ook niet vast.
            $alleenAanvraag = $aanvraag && $soorten->every(fn (ProductType $soort) => $soort === ProductType::Privetraining);

            // Eén training aanvragen zonder account, als de school dat goed vindt.
            $zonderAccount = $alleenAanvraag && $ouder === null && $instellingen->privateLessons('guest_requests');
            // Betaal je na de training, dan valt er nu niets te kiezen.
            $achteraf = $alleenAanvraag && PrivateLessonBilling::paysAfter($school);
            $totEnMet = $aanvraag ? $this->form->requestUntil($instellingen, $ouder) : null;

            $validated = $request->validate([
                ...$this->kindRegels($school),
                'guardian_name' => [Rule::requiredIf($ouder === null), 'nullable', 'string', 'max:255'],
                'guardian_email' => [Rule::requiredIf($ouder === null), 'nullable', 'email', 'max:255'],
                'guardian_phone' => [Rule::requiredIf($aanvraag), 'nullable', 'string', 'max:40'],
                'relationship' => ['nullable', 'string', 'max:50'],
                'password' => [$zonderAccount ? 'prohibited' : Rule::requiredIf($ouder === null), 'nullable', 'string', Password::defaults(), 'max:200'],
                'consents' => ['nullable', 'array'],
                'consents.*' => ['string', Rule::in(array_keys(ConsentDocument::SOORTEN))],
                'payment_method' => [Rule::requiredIf($methoden !== [] && ! $achteraf), 'nullable', Rule::in($methoden)],
                'code' => ['nullable', 'string', 'max:40'],
                'note' => ['nullable', 'string', 'max:2000'],
                'preferred_dates' => [Rule::requiredIf($aanvraag), 'nullable', 'array', 'max:10'],
                'preferred_dates.*' => ['date_format:Y-m-d', 'distinct', 'after_or_equal:today', 'before:'.now()->addMonths(7)->toDateString(), ...($totEnMet === null ? [] : ['before_or_equal:'.$totEnMet->toDateString()])],
                'preferred_dayparts' => ['nullable', 'array'],
                'preferred_dayparts.*' => ['distinct', Rule::enum(Daypart::class)],
            ], [
                ...self::kindMeldingen(),
                'guardian_phone.required' => 'Vul je telefoonnummer in; de school belt je om een moment af te spreken.',
                'preferred_dates.required' => 'Kies in de agenda minstens één dag die uitkomt.',
                'preferred_dates.max' => 'Kies hooguit tien dagen.',
                'preferred_dates.*.before_or_equal' => $totEnMet === null ? '' : "Kies dagen tot en met {$totEnMet->translatedFormat('j F')}.",
                'preferred_dates.*' => 'Kies dagen vanaf vandaag, uit de agenda.',
                'preferred_dayparts.*' => 'Kies ochtend, middag of avond.',
            ], [
                'guardian_name' => 'Je naam',
                'guardian_email' => 'Je e-mailadres',
                'guardian_phone' => 'Je telefoonnummer',
                'password' => 'Het wachtwoord',
                'payment_method' => 'De betaalmethode',
                'code' => 'De kortingscode',
                'note' => 'De opmerking',
                ...self::kindAttributen(),
            ]);

            // Verplichte toestemmingen zijn verplicht, welke dat zijn zegt de school.
            $toestemmingen = $alleenAanvraag ? [] : ($validated['consents'] ?? []);
            $ontbreekt = $alleenAanvraag ? [] : array_diff($verplicht, $toestemmingen);

            if ($ontbreekt !== []) {
                throw ValidationException::withMessages([
                    'consents' => 'Ga akkoord met '.collect(ConsentDocument::allForSchool())->whereIn('key', $ontbreekt)->pluck('title')->join(', ', ' en ').'.',
                ]);
            }

            // Leeftijd, positie en of het aanbod nog openstaat: hier, niet in het formulier.
            $this->regels($validated['children'], $ouder, $instellingen->hasWaitlist());

            try {
                $uitkomst = $this->indienen->handle(
                    $instellingen,
                    $ouder,
                    [
                        'name' => $validated['guardian_name'] ?? $ouder?->name,
                        'email' => $validated['guardian_email'] ?? $ouder?->email,
                        'phone' => $validated['guardian_phone'] ?? null,
                        'relationship' => $validated['relationship'] ?? null,
                        'password' => $validated['password'] ?? null,
                        'payment_method' => $achteraf ? null : ($validated['payment_method'] ?? null),
                    ],
                    $validated['children'],
                    $toestemmingen,
                    $validated['code'] ?? null,
                    $validated['note'] ?? null,
                    $request->ip(),
                    [
                        'preferred_dates' => collect($validated['preferred_dates'] ?? [])->sort()->values()->all(),
                        'preferred_dayparts' => $validated['preferred_dayparts'] ?? [],
                    ],
                );
            } catch (RuntimeException $e) {
                // Een bestaand account krijgt een eigen sleutel: het formulier
                // toont dan een vraag met een knop Inloggen, geen rode fout.
                throw ValidationException::withMessages([
                    $e->getMessage() === SubmitEnrollment::BESTAAND_ACCOUNT ? 'guardian_account' : 'guardian_email' => $e->getMessage(),
                ]);
            }

            $eerste = $uitkomst['enrollments'][0];

            $this->laatsteInzending = [
                'status' => $eerste->status->value,
                'is_request' => $eerste->isPrivateRequest(),
                'names' => collect($uitkomst['enrollments'])->pluck('first_name')->join(', ', ' en '),
                'new_account' => $uitkomst['new_account'],
                'total' => $uitkomst['order']?->total_cents ? Money::format($uitkomst['order']->total_cents) : null,
                'pay_after' => $achteraf,
                'offline' => ($validated['payment_method'] ?? null) === 'cash',
            ];
        });
    }

    /**
     * De validatieregels voor de kinderen. Rule::exists gaat buiten de scope om,
     * dus de school staat er expliciet bij.
     *
     * @return array<string, mixed>
     */
    protected function kindRegels(School $school, bool $alleenKeuze = false): array
    {
        $instellingen = EnrollmentSettings::for($school);
        $veld = fn (string $naam) => match ($instellingen->field($naam)) {
            'required' => ['required', 'string', 'max:200'],
            'optional' => ['nullable', 'string', 'max:200'],
            default => ['prohibited'],
        };

        $regels = [
            'children' => ['required', 'array', 'min:1', 'max:6'],
            'children.*.player_id' => ['nullable', 'integer'],
            'children.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('school_id', $school->id)->where('is_active', true)],
            'children.*.payment_option_id' => ['required', 'integer', Rule::exists('payment_options', 'id')->where('school_id', $school->id)->whereNull('archived_at')],
        ];

        if ($alleenKeuze) {
            $regels['children.*.first_name'] = ['nullable', 'string', 'max:255'];
            $regels['children.*.date_of_birth'] = ['nullable', 'date'];
            $regels['children.*.position'] = ['nullable', Rule::enum(PlayerPosition::class)];

            return $regels;
        }

        return [
            ...$regels,
            'children.*.first_name' => ['required_without:children.*.player_id', 'nullable', 'string', 'max:255'],
            'children.*.last_name' => ['required_without:children.*.player_id', 'nullable', 'string', 'max:255'],
            'children.*.date_of_birth' => ['required_without:children.*.player_id', 'nullable', 'date', 'before:today', 'after:'.now()->subYears(30)->toDateString()],
            'children.*.position' => [
                // Uit of optioneel: leeg mag; SubmitEnrollment kiest dan zelf.
                $instellingen->field('positie') === 'required' ? 'required_without:children.*.player_id' : 'nullable',
                'nullable', Rule::enum(PlayerPosition::class),
            ],
            'children.*.details' => ['nullable', 'array'],
            'children.*.details.kledingmaat' => $veld('kledingmaat'),
            'children.*.details.niveau' => $veld('niveau'),
            'children.*.details.medisch' => $instellingen->field('medisch') === 'off' ? ['prohibited'] : ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Meldingen voor de kindvelden. Zonder deze staat er "children.0.first_name"
     * in de melding, en dat leest een ouder niet.
     *
     * @return array<string, string>
     */
    protected static function kindMeldingen(): array
    {
        return [
            'children.required' => 'Vul de gegevens van minstens één kind in.',
            'children.max' => 'Je kunt hooguit zes kinderen tegelijk inschrijven.',
            'children.*.first_name.required_without' => 'Vul de voornaam in.',
            'children.*.last_name.required_without' => 'Vul de achternaam in.',
            'children.*.date_of_birth.required_without' => 'Vul de geboortedatum in.',
            'children.*.date_of_birth.date' => 'Vul een geldige geboortedatum in.',
            'children.*.date_of_birth.before' => 'De geboortedatum moet in het verleden liggen.',
            'children.*.date_of_birth.after' => 'Controleer de geboortedatum: die ligt wel erg ver terug.',
            'children.*.position.required_without' => 'Kies een positie.',
            'children.*.position.enum' => 'Kies een positie.',
            'children.*.product_id.required' => 'Kies eerst een aanbod.',
            'children.*.product_id.exists' => 'Dit aanbod bestaat niet meer. Kies een ander aanbod.',
            'children.*.payment_option_id.required' => 'Kies een betaalvorm.',
            'children.*.payment_option_id.exists' => 'Kies een betaalvorm van dit aanbod.',
            'children.*.details.kledingmaat.required' => 'Vul de kledingmaat in.',
            'children.*.details.niveau.required' => 'Vul het niveau in.',
            'children.*.details.*.prohibited' => 'Dit veld hoort niet bij het formulier.',
        ];
    }

    /** @return array<string, string> */
    protected static function kindAttributen(): array
    {
        return [
            'children' => 'de kinderen',
            'children.*.player_id' => 'het kind',
            'children.*.first_name' => 'de voornaam',
            'children.*.last_name' => 'de achternaam',
            'children.*.date_of_birth' => 'de geboortedatum',
            'children.*.position' => 'de positie',
            'children.*.product_id' => 'het aanbod',
            'children.*.payment_option_id' => 'de betaalvorm',
            'children.*.details' => 'de aanvullende gegevens',
            'children.*.details.kledingmaat' => 'de kledingmaat',
            'children.*.details.niveau' => 'het niveau',
            'children.*.details.medisch' => 'de medische bijzonderheden',
        ];
    }

    /**
     * De regels voor OrderBuilder, met de controles die alleen de server kan
     * doen: past de leeftijd, past de positie, staat het aanbod nog open.
     *
     * @param  list<array<string, mixed>>  $kinderen
     * @return list<array{product: Product, option: PaymentOption, child_name: string, player_id: int|null}>
     */
    protected function regels(array $kinderen, ?User $ouder, bool $wachtlijst = true): array
    {
        $regels = [];
        $gevraagd = [];

        foreach ($kinderen as $i => $kind) {
            $aanbod = Product::with('paymentOptions')->findOrFail($kind['product_id']);
            $optie = $aanbod->paymentOptions->firstWhere('id', (int) $kind['payment_option_id']);

            if ($optie === null) {
                throw ValidationException::withMessages(["children.{$i}.payment_option_id" => 'Kies een betaalvorm van dit aanbod.']);
            }

            if (! $aanbod->status->acceptsSignups()) {
                throw ValidationException::withMessages(["children.{$i}.product_id" => 'Voor dit aanbod kun je je op dit moment niet meer aanmelden.']);
            }

            // Zonder wachtlijst moet er voor elk kind in deze aanmelding een plek zijn.
            $gevraagd[$aanbod->id] = ($gevraagd[$aanbod->id] ?? 0) + 1;

            if (! $wachtlijst && $aanbod->capacity !== null && $aanbod->spotsLeft() < $gevraagd[$aanbod->id]) {
                throw ValidationException::withMessages(["children.{$i}.product_id" => 'Dit aanbod zit vol. Kies een ander aanbod.']);
            }

            $bestaand = ! empty($kind['player_id']) && $ouder !== null ? $ouder->children()->find($kind['player_id']) : null;

            if (! empty($kind['player_id']) && $bestaand === null) {
                throw ValidationException::withMessages(["children.{$i}.player_id" => 'Dit kind hoort niet bij jouw account.']);
            }

            $geboren = $bestaand?->date_of_birth ?? (isset($kind['date_of_birth']) ? CarbonImmutable::parse($kind['date_of_birth']) : null);
            $positie = $bestaand?->position ?? (isset($kind['position']) ? PlayerPosition::from($kind['position']) : null);

            if ($geboren !== null && ! $aanbod->fitsAge($geboren->age)) {
                throw ValidationException::withMessages(["children.{$i}.date_of_birth" => $this->leeftijdsfout($aanbod)]);
            }

            if ($positie !== null && ! $aanbod->fitsPosition($positie)) {
                throw ValidationException::withMessages(["children.{$i}.position" => "Dit aanbod is voor {$aanbod->audience->label()}."]);
            }

            $regels[] = [
                'product' => $aanbod,
                'option' => $optie,
                'child_name' => $bestaand?->first_name ?? (($kind['first_name'] ?? '') ?: 'je kind'),
                'player_id' => $bestaand?->id,
            ];
        }

        return $regels;
    }

    protected function leeftijdsfout(Product $aanbod): string
    {
        if ($aanbod->min_age !== null && $aanbod->max_age !== null) {
            return "Dit aanbod is voor kinderen van {$aanbod->min_age} tot en met {$aanbod->max_age} jaar.";
        }

        if ($aanbod->min_age !== null) {
            return "Dit aanbod is vanaf {$aanbod->min_age} jaar.";
        }

        return "Dit aanbod is tot en met {$aanbod->max_age} jaar.";
    }

    /** De ingelogde ouder van déze school; iemand van een andere school telt als bezoeker. */
    protected function ouder(Request $request, School $school): ?User
    {
        $user = $request->user();

        return $user !== null && $user->school_id === $school->id && $user->isOuder() ? $user : null;
    }

    /**
     * Een school die uit staat, of die inschrijven niet aan heeft: dan bestaat
     * dit formulier niet. Zonder deze controle schreven gezinnen zich toch in
     * (met account, speler, order en rekening) bij een school die de functie
     * niet heeft, en kreeg de eigenaar een mail met een link naar een 404.
     */
    protected function openVoorInschrijving(School $school): void
    {
        abort_unless($school->is_active && Features::enabledFor($school, Feature::Inschrijvingen), 404);
    }
}
