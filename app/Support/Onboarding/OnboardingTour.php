<?php

namespace App\Support\Onboarding;

use App\Enums\Feature;
use App\Models\Player;
use App\Models\School;
use App\Models\Training;
use App\Support\Features\Features;
use App\Support\Rating\RatingSettings;

/**
 * De rondleiding: veertien tot zeventien schermen, één uitleg per scherm.
 *
 * Eerst de administratie, want dat is wat elke school heeft: rooster,
 * aanwezigheid, klanten, inschrijven, betalen en berichten. De spelerskaart is
 * de uitbreiding Spelerskaarten; die drie stappen komen alleen voor scholen die
 * hem hebben, en dan achteraan.
 *
 * Hij loopt door de echte app, niet door plaatjes ervan: elke stap heeft een
 * adres en een anker op dat scherm, en de voorbeelddata zorgt dat er iets te
 * zien is. Vandaar dat de stappen hier op de server worden opgebouwd en niet in
 * de browser - het adres van "een gevulde spelerskaart" is het adres van een
 * echte voorbeeldspeler, en welke functies deze school heeft bepaalt welke
 * stappen er überhaupt zijn.
 *
 * Vier regels voor de tekst:
 *
 * 1. **Zeg wat je ziet en wat je ermee doet.** Geen uitleg van het product,
 *    maar van dít scherm: "bovenaan staan vier cijfers", "hier vink je af".
 * 2. **Elke stap heeft een tip om zelf iets te proberen.** Het scherm blijft
 *    tijdens de rondleiding gewoon te gebruiken; de tip zegt wat de moeite is.
 * 3. **Geen vaktaal.** Geen "XP", "trend" of "signaal" zonder dat er staat wat
 *    het in gewone woorden is. De eigenaar van een keepersschool is geen
 *    softwaregebruiker van beroep.
 * 4. **Alleen schermen die bestaan.** Staat Betalingen uit, dan is er geen stap
 *    Financiën. Een stap naar een 404 is erger dan geen stap.
 */
class OnboardingTour
{
    public function __construct(protected Features $features) {}

    /**
     * @return list<array{key: string, url: string, anchor: string|null, title: string, body: string, tip: string|null}>
     */
    public function steps(School $school): array
    {
        // Bewust niet via Tenancy::set(): dit wordt ook uit het platformbeheer
        // aangeroepen, en daar mag de scope niet dichtklappen. Expliciet op
        // school_id, net als DeleteSchool::summarise().
        // De inzetkaart heeft geen rating nodig om iets te laten zien.
        $inzet = RatingSettings::for($school)->usesEffort();
        $spelers = Player::withoutSchoolScope()->where('school_id', $school->id)->when(! $inzet, fn ($q) => $q->whereNotNull('overall_rating'));
        $speler = (clone $spelers)->where('is_demo', true)->orderBy('first_name')->first()
            ?? $spelers->orderBy('first_name')->first();

        $trainingen = Training::withoutSchoolScope()->where('school_id', $school->id);
        // Een training die al begonnen is: daar kun je afvinken en een rapport
        // invullen. Voor een training die nog moet komen weigert de app dat,
        // en dan stuurt hij je weg van de stap.
        $training = (clone $trainingen)->where('is_demo', true)->where('starts_at', '<=', now())->orderByDesc('starts_at')->first()
            ?? (clone $trainingen)->where('starts_at', '<=', now())->orderByDesc('starts_at')->first()
            ?? (clone $trainingen)->where('is_demo', true)->orderBy('starts_at')->first()
            ?? $trainingen->orderByDesc('starts_at')->first();

        $kaart = $this->features->enabled(Feature::Ontwikkeling, $school);

        $stappen = [
            [
                'key' => 'welkom',
                'url' => '/dashboard',
                'anchor' => null,
                'title' => 'Welkom bij PlayerPath',
                'body' => 'Hier regel je je hele school op één plek: wie er traint, wie zich inschrijft, wie er betaalt en wie er was. In een paar korte stappen laten we zien waar alles staat.',
                'tip' => 'Je kunt tijdens de rondleiding gewoon klikken en scrollen. Dit kaartje blijft staan tot je op Volgende drukt, en met het pijltje klap je het even weg.',
            ],
            [
                'key' => 'dashboard',
                'url' => '/dashboard',
                'anchor' => 'dashboard',
                'title' => 'Je startpagina',
                // De kerncijfers verschillen per school: zonder Betalingen geen
                // omzet, zonder Spelerskaarten geen cijfers en rapporten.
                'body' => match (true) {
                    $kaart => 'Bovenaan staan vier cijfers: hoeveel spelers je hebt, hoe goed ze gemiddeld scoren, hoeveel rapporten er deze week zijn ingevuld en wat je deze maand hebt verdiend.',
                    $this->features->enabled(Feature::Betalingen, $school) => 'Bovenaan staan je kerncijfers: hoeveel spelers je hebt en wat je deze maand hebt verdiend.',
                    default => 'Bovenaan staat hoeveel spelers je hebt, en hoeveel er deze maand bij kwamen.',
                },
                'tip' => 'Scroll naar beneden. Daar zie je welke trainingen eraan komen.',
            ],
            [
                'key' => 'aandacht',
                'url' => '/dashboard',
                'anchor' => 'attention',
                'title' => 'Wat er nu van je gevraagd wordt',
                'body' => 'In dit blok staat wat aandacht nodig heeft: een betaling die mislukte, een aanmelding die op je wacht, een training zonder trainer. Achter elke regel zit een knop naar de plek waar je het oplost.',
                'tip' => 'Is er niets aan de hand, dan staat hier één regel: alles loopt. Nu staat er voorbeelddata in, dus je ziet misschien al iets.',
            ],
            // Zonder Kalender is /calendar een 404; dan wijst de stap naar het
            // rooster, dat er altijd is.
            $this->features->enabled(Feature::Kalender, $school) ? [
                'key' => 'agenda',
                'url' => '/calendar',
                'anchor' => 'calendar',
                'title' => 'Je agenda',
                'body' => 'Alle trainingen in een kalender. Een nieuwe training plan je met de plusknop: je kiest een groep, een tijd, een plek en een trainer. Trainers zien hier hun eigen rooster; ouders alleen de trainingen van hun kind.',
                'tip' => 'Klik eens op een training in de kalender om te zien wat erin staat.',
            ] : [
                'key' => 'agenda',
                'url' => '/trainings',
                'anchor' => null,
                'title' => 'Je trainingen',
                'body' => 'Alle trainingen onder elkaar. Een nieuwe training plan je met de knop bovenaan: je kiest een groep, een tijd, een plek en een trainer. Trainers zien hier hun eigen rooster; ouders alleen de trainingen van hun kind.',
                'tip' => 'Klik eens op een training om te zien wat erin staat.',
            ],
            [
                'key' => 'trainingen',
                'url' => $training ? '/trainings/'.$training->id : '/trainings',
                'anchor' => 'attendance',
                'title' => 'Wie was erbij',
                'body' => 'Dit is één training. Onderaan staat de groep: na afloop vinkt de trainer af wie er was. Ouders kunnen vooraf laten weten dat hun kind niet komt, dan staat dat er al bij.',
                'tip' => $kaart
                    ? 'Aanwezig zijn levert een speler punten op. Die punten zie je straks terug op zijn spelerskaart.'
                    : 'Afvinken gaat ook op je telefoon, langs de lijn. Zo weet je aan het eind van het seizoen precies wie er hoe vaak was.',
            ],
            [
                'key' => 'klanten',
                'url' => '/clients',
                'anchor' => 'clients',
                'title' => 'Je klanten',
                'body' => 'Elke speler, met daaronder zijn ouders. Hier voeg je spelers toe, zet je ze in een groep en nodig je ouders uit voor hun eigen inlog.',
                'tip' => $kaart
                    ? 'Klik op een speler: dan zie je alles over hem op één pagina, van rapporten tot betalingen.'
                    : 'Klik op een speler: dan zie je alles over hem op één pagina, van groepen en ouders tot wat hij afneemt.',
            ],
            [
                'key' => 'ouder',
                'url' => '/onboarding/ouderweergave',
                'anchor' => 'family',
                'title' => 'Wat een ouder ziet',
                'body' => $kaart
                    ? 'Zo ziet een ouder de app: de eerstvolgende trainingen, wat er nog betaald moet worden en het kaartje van zijn kind. Geen instellingen, niets in te vullen. Dit is wat je laat zien als je ouders wilt overtuigen.'
                    : 'Zo ziet een ouder de app: de eerstvolgende trainingen, wat er nog betaald moet worden en je berichten. Geen instellingen, niets in te vullen. Dit is wat je laat zien als je ouders wilt overtuigen.',
                'tip' => 'Dit is een voorbeeld, met de voorbeeldspelers als kinderen. Een echte ouder ziet alleen zijn eigen kind.',
            ],
            [
                'key' => 'ouder-trainingen',
                'url' => '/onboarding/ouderweergave/trainingen',
                'anchor' => 'family-trainings',
                'title' => 'Zo schrijft een ouder in voor een training',
                'body' => 'Een ouder ziet per kind drie stapels: komende trainingen, trainingen waar zijn kind nog bij kan, en wat geweest is. Onder "Inschrijven" meldt hij zijn kind met één tik aan voor een losse training en kiest hij hoe hij betaalt: online, of contant bij de school.',
                'tip' => 'Per training bepaal jij of er los ingeschreven mag worden, voor welke leeftijd, hoeveel plekken er zijn en wat het kost. De standaard daarvoor stel je straks in de wizard in.',
            ],
        ];

        if ($this->features->enabled(Feature::Inschrijvingen, $school)) {
            $stappen[] = [
                'key' => 'aanmeldpagina',
                'url' => '/onboarding/aanmeldpagina',
                'anchor' => 'enroll-page',
                'title' => 'Je eigen inschrijfpagina',
                'body' => 'Dit is de pagina die je op je website zet of aan ouders stuurt. Een ouder ziet je aanbod (blokken, abonnementen, kampen, een proefles), kiest er een, vult de gegevens van zijn kind in en kiest hoe hij betaalt: online, of contant bij de school. Daarna komt de aanmelding bij jou binnen.',
                'tip' => 'Wat er op deze pagina staat, bepaal je zelf onder Mijn bedrijf → Aanbod. Zet er alvast een proefles op: dat is de laagste drempel voor een nieuwe ouder.',
            ];

            $stappen[] = [
                'key' => 'inschrijven',
                'url' => '/enrollments',
                'anchor' => 'enrollments',
                'title' => 'Aanmeldingen',
                'body' => 'Hier komen de aanmeldingen van je inschrijfpagina binnen. Jij keurt ze goed; daarna krijgt de ouder een betaalverzoek (of rekent hij contant af bij de school, als hij dat koos) en staat het kind in de groep.',
                'tip' => 'Wil je niet elke aanmelding zelf goedkeuren? In de wizard kun je dat op automatisch zetten: dan bevestigt de betaling de inschrijving.',
            ];
        }

        if ($this->features->enabled(Feature::Betalingen, $school)) {
            $stappen[] = [
                'key' => 'financien',
                'url' => '/payments',
                'anchor' => 'payments',
                'title' => 'Je geld',
                'body' => 'In één oogopslag: wat er binnenkwam, wat nog openstaat en wat te laat is. Bij elke openstaande rekening staan de naam en het telefoonnummer, zodat je weet wie je moet bellen.',
                'tip' => 'Onder Overzichten download je alles in één bestand voor je boekhouder.',
            ];
        }

        if ($this->features->enabled(Feature::Mededelingen, $school)) {
            $stappen[] = [
                'key' => 'mededelingen',
                'url' => '/announcements',
                'anchor' => 'announcements',
                'title' => 'Berichten sturen',
                'body' => 'Een bericht naar alle ouders, of alleen naar één groep. Het komt in de app én per e-mail aan. Zeg je een training af, dan krijgen de ouders van die groep vanzelf bericht.',
                'tip' => 'Je trainers kunnen ook een bericht sturen, bijvoorbeeld als het veld onder water staat.',
            ];
        }

        // De uitbreiding Spelerskaarten, achteraan: het hart van PlayerPath is
        // de administratie, de kaart is wat een school erbij kan nemen. Zonder
        // de uitbreiding bestaan deze schermen niet (404), dus dan geen stap.
        // De keuze staat vóór invullen en de kaart: die laten daarna de kaart
        // zien die de school koos.
        if ($kaart) {
            $stappen[] = [
                'key' => 'spelerskaart',
                'url' => '/onboarding/spelerskaart',
                'anchor' => 'card-choice',
                'title' => 'Kies je spelerskaart',
                'body' => 'Jullie hebben de uitbreiding Spelerskaarten. Er zijn twee kaarten. De inzetkaart beloont aanwezigheid en inzet, zonder cijfers: iedereen start gelijk en punten gaan alleen omhoog. De prestatiekaart geeft een cijfer per onderdeel en een overall rating, zoals in een voetbalgame. Tik de kaart aan die bij jullie past.',
                'tip' => 'Twijfel je? Je kunt later nog wisselen, in de wizard of bij Mijn bedrijf → Spelerskaart. Er gaat dan niets verloren.',
            ];

            $stappen[] = $inzet ? [
                'key' => 'rapport',
                'url' => $training ? '/trainings/'.$training->id.'/inzet' : '/trainings',
                'anchor' => 'quick-report',
                'title' => 'Inzet geven na de training',
                'body' => 'Na een training tikt de trainer per kind aan of het er was, hoe hard het werkte en hoe het luisterde. Geen cijfers en geen onvoldoende: elke tik levert punten op. Opslaan gaat meteen door naar het volgende kind.',
                'tip' => 'Probeer het: tik een niveau aan en zie de punten op de knop. Zolang je niet op Opslaan drukt, verandert er niets.',
            ] : [
                'key' => 'rapport',
                'url' => $training ? '/trainings/'.$training->id.'/rapporten' : '/reports',
                'anchor' => 'quick-report',
                'title' => 'Een rapport invullen',
                'body' => 'Na een training geeft de trainer elke speler een cijfer op zes onderdelen, met een schuifje. De cijfers van de vorige keer staan al ingevuld; hij past alleen aan wat veranderde. Opslaan gaat meteen door naar de volgende speler.',
                'tip' => 'Probeer het: schuif een cijfer omhoog. Zolang je niet op Opslaan drukt, verandert er niets.',
            ];

            $stappen[] = $inzet ? [
                'key' => 'kaart',
                'url' => $speler ? '/players/'.$speler->id.'/card' : '/clients',
                'anchor' => 'player-card',
                'title' => 'De inzetkaart',
                'body' => 'Dit is wat een kind en zijn ouders zien: het level groot, de balk naar de volgende kaart, en hoeveel punten en trainingen het verzamelde. Wie vaak komt en hard werkt, gaat van brons naar zilver, goud en Special. Waar een kind beter in wordt, zien ouders per cursus in kleuren bij Voortgang.',
                'tip' => 'Tik onder de kaart op "Hoe werkt mijn kaart?". Die uitleg zien kinderen en ouders ook, in gewone taal.',
            ] : [
                'key' => 'kaart',
                'url' => $speler ? '/players/'.$speler->id.'/card' : '/clients',
                'anchor' => 'player-card',
                'title' => 'De spelerskaart',
                'body' => 'Dit is wat een kind en zijn ouders zien. Het grote cijfer is het gemiddelde van de laatste drie rapporten. Door te komen trainen en beter te worden verdient een speler punten, en daarmee stijgt hij van brons naar zilver, goud en elite.',
                'tip' => 'Scroll naar beneden voor "Hoe werkt mijn rating?". Die uitleg zien ouders ook, zodat je die vraag niet zelf hoeft te beantwoorden.',
            ];
        }

        $stappen[] = [
            'key' => 'bedrijf',
            'url' => '/staff',
            'anchor' => 'business',
            'title' => 'Mijn bedrijf',
            'body' => 'Alles over je school zelf: je trainers, je locaties, je logo en kleur, en hoe je inschrijft en int. Je vindt het bovenin onder Mijn bedrijf.',
            'tip' => 'Hier nodig je ook je trainers uit. Zij krijgen een mail en kiezen zelf een wachtwoord.',
        ];

        $stappen[] = [
            'key' => 'afsluiting',
            'url' => '/dashboard',
            'anchor' => null,
            'title' => 'Dat was de rondleiding',
            'body' => 'Alles wat je zag was voorbeelddata; die ruimen we straks voor je op. Nu richt je in een paar stappen je eigen school in: naam en logo, je aanbod, hoe ouders betalen, en wie er training geeft. Alles kun je later nog aanpassen.',
            'tip' => 'Wil je de rondleiding nog eens zien? Klik bovenin op het vraagteken.',
        ];

        return $stappen;
    }
}
