<?php

namespace App\Support\Dashboard;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\EffortRating;
use App\Models\Group;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\Player;
use App\Models\Product;
use App\Models\Report;
use App\Models\Training;
use App\Models\User;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\Onboarding\OnboardingState;
use App\Support\Rating\RatingSettings;
use App\Support\Tenancy\Tenancy;

/**
 * Wat een nieuwe school moet doen voordat het product van haar is.
 *
 * Geen klikkerige rondleiding maar een lijst die tot echte handelingen leidt:
 * elke stap is een knop naar de plek waar je hem afmaakt. Onderzoek naar
 * app-onboarding laat zien dat meer dan negentig procent van de gebruikers een
 * instroom nooit afmaakt; wat wél werkt is een lijst die naast je echte werk
 * staat, die je kunt overslaan, en waarvan je ziet hoe ver je bent.
 *
 * Vier regels die deze lijst eerlijk houden:
 *
 * 1. **Voorbeelddata telt niet mee.** Er staan vanaf de eerste seconde vier
 *    spelers en een agenda klaar (zie `SeedDemoData`), maar "voeg je eerste
 *    speler toe" gaat over jóuw eerste speler. Zou het voorbeeld meetellen, dan
 *    is je school af zonder dat je iets hebt gedaan, en heeft de lijst niets
 *    gezegd. Vandaar `real()` overal.
 * 2. **Het aanbod online is het belangrijkste moment** en staat daarom
 *    gemarkeerd: vanaf dan schrijven ouders zich zelf in en betalen ze in de
 *    app. Dat is waar PlayerPath een school werk uit handen neemt. De
 *    spelerskaart is een uitbreiding; het eerste rapport staat alleen in de
 *    lijst als de school die heeft, en dan achteraan.
 * 3. **Hij verdwijnt als hij af is**, met één felicitatie, en komt daarna nooit
 *    terug. Een checklist die blijft hangen nadat je klaar bent, leer je negeren.
 * 4. **Wegklikken mag, en is terug te halen.** Anders is de enige manier om van
 *    het blok af te komen: alle stappen doen, ook die je niet wilt.
 *
 * De volgorde is die van het fundament: eerst je schoolgegevens, dan waar je
 * traint (locatie), dan wie er samen traint (groep) - en pas daarna spelers
 * en trainingen. Andersom loop je vast: een training zonder groep kan niet, en
 * een speler zonder groep staat nergens op een lijst.
 */
class SetupChecklist
{
    public function __construct(
        protected Tenancy $tenancy,
        protected Features $features,
    ) {}

    /**
     * @return array<string, mixed>|null null als de school draait of hem wegklikte
     */
    public function for(User $user): ?array
    {
        if (! $user->isEigenaar()) {
            return null;
        }

        $school = $this->tenancy->school() ?? $user->school;
        $stand = OnboardingState::for($school);

        // Ooit helemaal afgerond: dan is de felicitatie geweest.
        if ($stand->checklistCompleted()) {
            return null;
        }

        // Eerst de rondleiding, dan de lijst. Op het eerste scherm stonden
        // anders de voorbeelddata-balk, de rondleiding, het aandacht-blok én
        // deze lijst tegelijk om aandacht te vragen; wie nieuw is weet dan
        // niet waar hij moet beginnen. De rondleiding eindigt bij de wizard,
        // en daarna is dit precies wat er nog te doen is.
        if (! $stand->tourSeen()) {
            return null;
        }

        $stappen = $this->stappen($school);
        $klaar = count(array_filter($stappen, fn (array $stap) => $stap['done']));

        return [
            'steps' => $stappen,
            'done' => $klaar,
            'total' => count($stappen),
            // Af, maar de felicitatie nog niet gezien: het scherm toont hem en
            // meldt dat terug, waarna het blok voorgoed weg is.
            'complete' => $klaar === count($stappen),
            'dismissed' => $stand->checklistDismissed(),
        ];
    }

    /**
     * De stappen, in de volgorde waarin ze op elkaar bouwen.
     *
     * @return list<array<string, mixed>>
     */
    protected function stappen($school): array
    {
        $stand = OnboardingState::for($school);

        return array_values(array_filter([
            [
                'key' => 'school',
                'title' => 'Vul je schoolgegevens in',
                'body' => 'Naam, logo en contactgegevens: dat staat straks op elke mail en op je inschrijfpagina.',
                'href' => '/instellingen/inschrijven/stap/1',
                'action' => 'Schoolgegevens',
                // Stap 1 van de wizard is gedaan (of overgeslagen) zodra de
                // wizard voorbij stap 1 is, of helemaal is afgerond.
                'done' => $stand->wizardStep() >= 2 || EnrollmentSettings::for($school)->isCompleted(),
            ],
            [
                'key' => 'location',
                'title' => 'Zet je locatie neer',
                'body' => 'Waar je traint. Elke training en elk aanbod wijst naar een locatie, zodat ouders weten waar ze moeten zijn.',
                'href' => '/locaties',
                'action' => 'Locatie toevoegen',
                'done' => Location::query()->real()->exists(),
            ],
            [
                'key' => 'group',
                'title' => 'Maak je eerste groep',
                'body' => 'Wie traint er samen, bijvoorbeeld "Keepers O12". Trainingen plan je per groep.',
                'href' => '/groups/create',
                'action' => 'Groep aanmaken',
                'done' => Group::query()->real()->exists(),
            ],
            [
                'key' => 'player',
                'title' => 'Voeg je eerste speler toe',
                'body' => 'Zet hem meteen in een groep; dan staat hij bij de volgende training op de lijst.',
                'href' => '/players/create',
                'action' => 'Speler toevoegen',
                'done' => Player::query()->real()->exists(),
            ],
            [
                'key' => 'training',
                'title' => 'Plan je eerste training',
                'body' => 'Dan staat hij in de agenda en kun je erna aanwezigheid afvinken.',
                'href' => '/trainings/create',
                'action' => 'Training inplannen',
                'done' => Training::query()->real()->exists(),
            ],
            // Het moment waarop de school geld en aanmeldingen gaat ontvangen,
            // en dus als enige gemarkeerd. Achter Betalingen: zonder die
            // functie bestaat /aanbod niet.
            $this->features->enabled(Feature::Betalingen, $school) ? [
                'key' => 'product',
                'highlight' => true,
                'title' => 'Zet je aanbod online',
                'body' => 'Een blok, een abonnement, een kamp of een proefles. Daarmee schrijven ouders zich online in en betalen ze meteen; jij hoeft niets meer na te lopen.',
                'href' => '/aanbod',
                'action' => 'Aanbod aanmaken',
                'done' => Product::query()->real()->exists(),
            ] : null,
            [
                'key' => 'guardian',
                'title' => 'Nodig een ouder uit',
                'body' => 'Vanaf dat moment ziet een ouder de trainingen van zijn kind, krijgt hij je berichten en betaalt hij in de app.',
                'href' => '/clients',
                'action' => 'Ouder uitnodigen',
                'done' => $this->uitgenodigd(Role::Ouder),
            ],
            // De uitbreiding Spelerskaarten: alleen voor scholen die hem hebben,
            // en achteraan. Zonder de uitbreiding is /reports een 404.
            ...match (true) {
                ! $this->features->enabled(Feature::Ontwikkeling, $school) => [],
                RatingSettings::for($school)->usesEffort() => [[
                    'key' => 'report',
                    'title' => 'Geef je eerste inzetpunten',
                    'body' => 'Na een training tik je per kind aan of het er was, hoe hard het werkte en hoe het luisterde. Dan groeit de spelerskaart, en zien ouders wat er gebeurt.',
                    'href' => '/trainings/mijn',
                    'action' => 'Inzet geven',
                    'done' => EffortRating::query()->real()->exists(),
                ]],
                default => [[
                    'key' => 'report',
                    'title' => 'Vul je eerste rapport in',
                    'body' => 'Na dit rapport heeft een speler een spelerskaart, en zien ouders hoe hun kind vooruitgaat.',
                    'href' => '/reports',
                    'action' => 'Rapport invullen',
                    'done' => Report::query()->real()->exists(),
                ]],
            },
        ]));
    }

    /**
     * Is er iemand met deze rol, of staat er een uitnodiging open?
     *
     * Een verstuurde uitnodiging telt als gedaan. Anders blijft de stap open
     * staan totdat iemand anders zijn e-mail leest, en dat is niet iets waar de
     * school nog iets aan kan doen.
     */
    protected function uitgenodigd(Role $rol): bool
    {
        return User::ofCurrentSchool()->role($rol->value)->exists()
            || Invitation::where('role', $rol->value)->exists();
    }
}
