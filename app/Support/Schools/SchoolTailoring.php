<?php

namespace App\Support\Schools;

use App\Actions\Offerings\SyncTrialOffering;
use App\Actions\Schools\ChangeCardMode;
use App\Enums\Addon;
use App\Enums\Feature;
use App\Enums\ProductType;
use App\Enums\SchoolType;
use App\Models\School;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\Money\Money;
use App\Support\Rating\Grade;
use App\Support\Rating\RatingSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Een school op maat inrichten vanuit het platformbeheer.
 *
 * Dit is **de ene lijst met vragen** achter het scherm Op maat. Het scherm
 * tekent wat hier staat, de controle volgt eruit en het overzicht "dit
 * verandert er" ook. Een vraag erbij is één regel in questions(), één in
 * values() en één in apply().
 *
 * Er wordt hier niets eigens opgeslagen: elk antwoord gaat naar de plek waar
 * de school het zelf ook instelt (inschrijven, privétraining, spelerskaart,
 * functies). Zo kan het beheer nooit iets anders zeggen dan de school ziet.
 *
 * Alleen wat je wijzigt wordt geschreven. Het scherm stuurt dus alleen de
 * aangepaste antwoorden; wat de eigenaar intussen zelf veranderde blijft staan.
 */
class SchoolTailoring
{
    public function __construct(
        protected Features $features,
        protected ChangeCardMode $cardMode,
        protected SyncTrialOffering $trial,
    ) {}

    /**
     * De vragen, in de volgorde van het scherm.
     *
     * `kind`: multi (meerdere), choice (één), bool (ja/nee) of number (mag
     * leeg als `nullable`). `only` zegt bij welk antwoord op een andere vraag
     * deze hoort; `more` zet hem achter "Meer instellingen".
     *
     * @return list<array<string, mixed>>
     */
    public function questions(?School $school = null): array
    {
        $prive = ['key' => 'offering_types', 'values' => [ProductType::Privetraining->value]];

        return [
            [
                'key' => 'offering_types', 'group' => 'Aanbod', 'kind' => 'multi',
                'label' => 'Wat biedt de school aan?',
                'help' => 'Alleen dit kan de school aanmaken. Aanbod dat er al staat blijft staan.',
                'options' => array_values(array_map(
                    fn (ProductType $t) => ['value' => $t->value, 'label' => $t->label(), 'hint' => $t->description()],
                    array_filter(ProductType::cases(), fn (ProductType $t) => $t !== ProductType::Overig),
                )),
            ],

            [
                'key' => 'private_booking', 'group' => 'Privétraining', 'kind' => 'choice', 'only' => $prive,
                'label' => 'Wie zet de privétraining in de agenda?',
                'options' => [
                    ['value' => 'school', 'label' => 'De school', 'hint' => 'De klant vraagt aan, de trainer plant in.'],
                    ['value' => 'client', 'label' => 'De klant mag ook zelf boeken', 'hint' => 'Op momenten die de trainer klaarzet.'],
                ],
            ],
            [
                'key' => 'private_payment', 'group' => 'Privétraining', 'kind' => 'choice', 'only' => $prive,
                'label' => 'Wanneer betaalt de klant een privétraining?',
                'options' => [
                    ['value' => 'before', 'label' => 'Meteen bij het inplannen', 'hint' => 'Het betaalverzoek gaat mee met de bevestiging.'],
                    ['value' => 'after', 'label' => 'Na de training', 'hint' => 'Het betaalverzoek gaat vanzelf uit na afloop.'],
                ],
            ],
            [
                'key' => 'private_guest', 'group' => 'Privétraining', 'kind' => 'bool', 'only' => $prive,
                'label' => 'Aanvragen zonder account',
                'help' => 'De klant vult alleen naam, e-mail en telefoon in.',
            ],
            [
                'key' => 'private_phone', 'group' => 'Privétraining', 'kind' => 'bool', 'only' => $prive,
                'label' => 'Belknop voor klanten',
                'help' => $school !== null && blank($school->contact_phone)
                    ? 'Verschijnt zodra het telefoonnummer van de school is ingevuld.'
                    : 'Het telefoonnummer van de school staat bij de klant in beeld.',
            ],
            [
                'key' => 'private_weeks_new', 'group' => 'Privétraining', 'kind' => 'number', 'only' => $prive, 'more' => true,
                'label' => 'Hoe ver vooruit mag een nieuwe klant kiezen?', 'unit' => 'weken',
                'min' => 1, 'max' => 26, 'nullable' => true, 'help' => 'Leeg is geen grens.',
            ],
            [
                'key' => 'private_weeks_regular', 'group' => 'Privétraining', 'kind' => 'number', 'only' => $prive, 'more' => true,
                'label' => 'En een vaste klant?', 'unit' => 'weken',
                'min' => 1, 'max' => 26, 'nullable' => true, 'help' => 'Leeg is geen grens.',
            ],
            [
                'key' => 'trajectories', 'group' => 'Privétraining', 'kind' => 'bool', 'only' => $prive,
                'label' => 'Trajecten',
                'help' => 'Een pagina per klant met zijn trainingen, wedstrijdanalyses, foto\'s en video\'s.',
            ],

            [
                'key' => 'approval', 'group' => 'Inschrijven', 'kind' => 'choice',
                'label' => 'Wat gebeurt er met een aanmelding?',
                'options' => [
                    ['value' => 'manual', 'label' => 'De school keurt eerst goed', 'hint' => 'Daarna krijgt de ouder het betaalverzoek.'],
                    ['value' => 'automatic', 'label' => 'Betaald is ingeschreven', 'hint' => 'Zonder tussenkomst van de school.'],
                ],
            ],
            [
                'key' => 'single_training', 'group' => 'Inschrijven', 'kind' => 'bool', 'more' => true,
                'label' => 'Nieuwe trainingen staan open voor losse aanmelding',
                'help' => 'Per training kan de school daarvan afwijken.',
            ],
            [
                'key' => 'waitlist', 'group' => 'Inschrijven', 'kind' => 'bool', 'more' => true,
                'label' => 'Wachtlijst als iets vol is',
            ],

            [
                'key' => 'payment_types', 'group' => 'Betalen', 'kind' => 'multi',
                'label' => 'Hoe betalen klanten het aanbod?',
                'help' => 'Kies je er meer, dan kiest de klant bij het inschrijven.',
                'options' => [
                    ['value' => 'upfront', 'label' => 'In één keer vooraf'],
                    ['value' => 'installments', 'label' => 'In termijnen'],
                    ['value' => 'monthly', 'label' => 'Elke maand'],
                ],
            ],
            [
                'key' => 'notice_months', 'group' => 'Betalen', 'kind' => 'number', 'more' => true,
                'only' => ['key' => 'payment_types', 'values' => ['monthly']],
                'label' => 'Opzegtermijn', 'unit' => 'maanden', 'min' => 0, 'max' => 12,
            ],

            [
                'key' => 'card', 'group' => 'Spelerskaart', 'kind' => 'choice',
                'label' => 'Werkt de school met spelerskaarten?',
                'help' => $school !== null && $school->package !== null
                    ? 'Spelerskaarten kosten '.Money::format(Addon::Spelerskaarten->priceCents()).' per maand extra. Dat past zich vanzelf aan.'
                    : null,
                'options' => array_values(array_filter([
                    ['value' => 'none', 'label' => 'Nee', 'hint' => 'Geen rapporten, kaart en doelen.'],
                    // Alleen zolang er nog niets gekozen is; daarna valt er
                    // niets meer terug te geven.
                    $school === null || $this->kaartNogOpen($school)
                        ? ['value' => 'open', 'label' => 'Ja, de school kiest zelf welke', 'hint' => 'Die vraag krijgt de eigenaar bij het inrichten.']
                        : null,
                    ['value' => RatingSettings::INZET, 'label' => 'Ja, de inzetkaart', 'hint' => 'Beloont komen en je best doen. Zonder cijfers.'],
                    ['value' => RatingSettings::PRESTATIE, 'label' => 'Ja, de prestatiekaart', 'hint' => 'Een cijfer per onderdeel, uit de rapporten.'],
                ])),
            ],
            [
                'key' => 'grading', 'group' => 'Spelerskaart', 'kind' => 'choice',
                'only' => ['key' => 'card', 'values' => [RatingSettings::PRESTATIE]],
                'label' => 'Wat vult de trainer in een rapport in?',
                'options' => [
                    ['value' => Grade::CIJFERS, 'label' => 'Cijfers van 1 tot 10'],
                    ['value' => Grade::KLEUREN, 'label' => 'Vier kleuren', 'hint' => 'Werkpunt, op weg, goed of top.'],
                ],
            ],
        ];
    }

    /**
     * Hoe de school nu staat, op dezelfde sleutels als de vragen.
     *
     * @return array<string, mixed>
     */
    public function values(School $school): array
    {
        $s = EnrollmentSettings::for($school);
        $prive = $s->get('private_lessons');

        // Een proefles die uit staat biedt de school niet aan, ook al staat de
        // soort nog in de lijst.
        $soorten = array_values(array_filter(
            array_column($s->offeringTypes(), 'value'),
            fn (string $t) => $t !== ProductType::Overig->value && ($t !== ProductType::Proefles->value || $s->trialEnabled()),
        ));

        return [
            'offering_types' => $soorten,
            'private_booking' => $prive['self_booking'] ? 'client' : 'school',
            'private_payment' => $prive['pay_after'] ? 'after' : 'before',
            'private_guest' => (bool) $prive['guest_requests'],
            'private_phone' => (bool) $prive['show_phone'],
            'trajectories' => (bool) $prive['trajectories'],
            'private_weeks_new' => $prive['weeks_new'] === null ? null : (int) $prive['weeks_new'],
            'private_weeks_regular' => $prive['weeks_regular'] === null ? null : (int) $prive['weeks_regular'],
            'approval' => $s->approvesManually() ? 'manual' : 'automatic',
            'single_training' => $s->trainingDefaults()['open'],
            'waitlist' => $s->hasWaitlist(),
            'payment_types' => $s->paymentTypes(),
            'notice_months' => $s->noticeMonths(),
            'card' => $this->card($school),
            'grading' => RatingSettings::for($school)->grading(),
        ];
    }

    /** Van een andere school overnemen: alles behalve een kaart die nog open staat. */
    public function valuesToCopy(School $school): array
    {
        $waarden = $this->values($school);

        if ($waarden['card'] === 'open') {
            unset($waarden['card']);
        }

        return $waarden;
    }

    public function type(School $school): ?SchoolType
    {
        return SchoolType::tryFrom((string) EnrollmentSettings::for($school)->get('school_type'));
    }

    /** @return list<array<string, mixed>> */
    public function types(): array
    {
        return array_map(fn (SchoolType $t) => [
            'value' => $t->value,
            'label' => $t->label(),
            'description' => $t->description(),
            'answers' => $t->answers(),
            'summary' => $this->describe($t->answers()),
        ], SchoolType::cases());
    }

    /**
     * De controle volgt uit de vragen; er is geen tweede lijst die achterloopt.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(School $school): array
    {
        $vragen = $this->questions($school);
        $regels = ['answers' => ['sometimes', 'array:'.implode(',', array_column($vragen, 'key'))]];

        foreach ($vragen as $vraag) {
            $veld = 'answers.'.$vraag['key'];
            $waarden = array_column($vraag['options'] ?? [], 'value');

            $regels[$veld] = match ($vraag['kind']) {
                'multi' => ['sometimes', 'required', 'array', 'min:1'],
                'choice' => ['sometimes', 'required', 'string', Rule::in($waarden)],
                'bool' => ['sometimes', 'required', 'boolean'],
                'number' => ['sometimes', ($vraag['nullable'] ?? false) ? 'nullable' : 'required', 'integer', "between:{$vraag['min']},{$vraag['max']}"],
            };

            if ($vraag['kind'] === 'multi') {
                $regels[$veld.'.*'] = ['string', 'distinct', Rule::in($waarden)];
            }
        }

        return $regels;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'answers.*.min' => 'Kies er minstens één.',
            'answers.*.required' => 'Maak hier een keuze.',
            'answers.*.in' => 'Deze keuze bestaat niet.',
            'answers.*.between' => 'Kies een getal tussen :min en :max.',
            'answers.*.integer' => 'Vul een heel getal in.',
        ];
    }

    /**
     * Antwoorden opslaan. Geeft in leesbare zinnen terug wat er echt veranderde.
     *
     * @param  array<string, mixed>  $antwoorden  alleen wat je wilt wijzigen
     * @return list<string>
     */
    public function apply(School $school, array $antwoorden, ?SchoolType $type = null): array
    {
        $voor = $this->values($school);
        $nieuw = array_filter(
            array_intersect_key($antwoorden, $voor),
            fn ($waarde, $sleutel) => $this->genormaliseerd($waarde) !== $this->genormaliseerd($voor[$sleutel]),
            ARRAY_FILTER_USE_BOTH,
        );

        DB::transaction(function () use ($school, $nieuw, $type) {
            $inschrijven = $this->inschrijven($nieuw);

            if ($type !== null) {
                $inschrijven['school_type'] = $type->value;
            }

            if ($inschrijven !== []) {
                EnrollmentSettings::save($school, $inschrijven);
            }

            if (isset($nieuw['card'])) {
                $this->zetKaart($school, $nieuw['card']);
            }

            if (isset($nieuw['grading'])) {
                $school->forceFill([
                    'rating_settings' => array_merge($school->rating_settings ?? [], ['grading' => $nieuw['grading']]),
                ])->save();
            }

            // Tijdens het inrichten maakt de wizard de proefles zelf aan.
            if (isset($nieuw['offering_types']) && EnrollmentSettings::for($school)->isCompleted()) {
                $this->trial->handle($school);
            }
        });

        return array_map(
            fn (array $regel) => $regel['label'].': '.$regel['value'],
            $this->describe($nieuw, $school),
        );
    }

    /**
     * Antwoorden als leesbare regels. Een vraag die bij de rest van de
     * antwoorden niet aan de orde is, valt weg.
     *
     * @param  array<string, mixed>  $antwoorden
     * @return list<array{key: string, label: string, value: string}>
     */
    public function describe(array $antwoorden, ?School $school = null): array
    {
        $regels = [];

        foreach ($this->questions($school) as $vraag) {
            if (! array_key_exists($vraag['key'], $antwoorden)) {
                continue;
            }

            $only = $vraag['only'] ?? null;

            if ($only !== null && isset($antwoorden[$only['key']])
                && array_intersect($only['values'], (array) $antwoorden[$only['key']]) === []) {
                continue;
            }

            $regels[] = [
                'key' => $vraag['key'],
                'label' => $vraag['label'],
                'value' => $this->tekst($vraag, $antwoorden[$vraag['key']]),
            ];
        }

        return $regels;
    }

    /** @param array<string, mixed> $vraag */
    protected function tekst(array $vraag, mixed $waarde): string
    {
        $labels = array_column($vraag['options'] ?? [], 'label', 'value');

        return match ($vraag['kind']) {
            'multi' => implode(', ', array_map(fn ($w) => $labels[$w] ?? $w, (array) $waarde)),
            'choice' => (string) ($labels[$waarde] ?? $waarde),
            'bool' => $waarde ? 'Ja' : 'Nee',
            'number' => $waarde === null ? 'Geen grens' : $waarde.' '.$vraag['unit'],
        };
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    protected function inschrijven(array $a): array
    {
        $uit = [];

        if (isset($a['offering_types'])) {
            $uit['offering_types'] = array_values($a['offering_types']);
            $uit['trial']['enabled'] = in_array(ProductType::Proefles->value, $a['offering_types'], true);
        }

        if (isset($a['payment_types'])) {
            $vormen = array_values(array_intersect(EnrollmentSettings::BETAALVORMEN, $a['payment_types']));
            $uit['default_payment'] = ['types' => $vormen, 'type' => $vormen[0]];
        }

        if (isset($a['approval'])) {
            $uit['approval'] = $a['approval'];
        }

        if (isset($a['notice_months'])) {
            $uit['notice_months'] = (int) $a['notice_months'];
        }

        if (isset($a['waitlist'])) {
            $uit['capacity']['waitlist'] = (bool) $a['waitlist'];
        }

        if (isset($a['single_training'])) {
            $uit['training_enrollment']['open'] = (bool) $a['single_training'];
        }

        if (isset($a['private_booking'])) {
            $uit['private_lessons']['self_booking'] = $a['private_booking'] === 'client';
        }

        if (isset($a['private_payment'])) {
            $uit['private_lessons']['pay_after'] = $a['private_payment'] === 'after';
        }

        foreach (['private_guest' => 'guest_requests', 'private_phone' => 'show_phone', 'trajectories' => 'trajectories'] as $van => $naar) {
            if (isset($a[$van])) {
                $uit['private_lessons'][$naar] = (bool) $a[$van];
            }
        }

        // Leeg is een echt antwoord (geen grens), dus niet met isset.
        foreach (['private_weeks_new' => 'weeks_new', 'private_weeks_regular' => 'weeks_regular'] as $van => $naar) {
            if (array_key_exists($van, $a)) {
                $uit['private_lessons'][$naar] = $a[$van] === null ? null : (int) $a[$van];
            }
        }

        return $uit;
    }

    /** none, open (de school kiest nog), inzet of prestatie. */
    protected function card(School $school): string
    {
        if (! Features::enabledFor($school, Feature::Ontwikkeling)) {
            return 'none';
        }

        return $this->kaartNogOpen($school) ? 'open' : RatingSettings::for($school)->cardMode();
    }

    /**
     * Moet de eigenaar zijn kaart nog kiezen?
     *
     * Wie de wizard al had afgerond voordat er twee kaarten waren, koos nooit
     * iets maar werkt wel met de prestatiekaart.
     */
    protected function kaartNogOpen(School $school): bool
    {
        return ($school->rating_settings['card_mode'] ?? null) === null
            && ! EnrollmentSettings::for($school)->isCompleted();
    }

    /**
     * De kaart aan, uit of een van de twee.
     *
     * De functie en de betaalde uitbreiding gaan samen: anders heeft een school
     * een kaart die ze niet betaalt, of betaalt ze voor een kaart die uit staat.
     */
    protected function zetKaart(School $school, string $kaart): void
    {
        $aan = $kaart !== 'none';
        $uitbreidingen = Addon::normalise([...($school->addons ?? []), Addon::Spelerskaarten->value => $aan]);

        $school->update([
            'features' => [...$this->features->map($school), Feature::Ontwikkeling->value => $aan],
            'addons' => $school->package === null ? $school->addons : ($uitbreidingen ?: null),
        ]);

        if (in_array($kaart, [RatingSettings::INZET, RatingSettings::PRESTATIE], true)) {
            $this->cardMode->handle($school, $kaart);
        }
    }

    /** Een lijst is dezelfde lijst, ook in een andere volgorde. */
    protected function genormaliseerd(mixed $waarde): mixed
    {
        if (is_array($waarde)) {
            sort($waarde);
        }

        return is_bool($waarde) || is_array($waarde) || $waarde === null ? $waarde : (string) $waarde;
    }
}
