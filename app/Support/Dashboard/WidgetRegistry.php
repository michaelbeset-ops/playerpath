<?php

namespace App\Support\Dashboard;

use App\Enums\DashboardWidget;
use App\Enums\Feature;
use App\Models\User;
use App\Support\Features\Features;
use App\Support\Rating\RatingSettings;

/**
 * Welke widgets er voor deze gebruiker bestaan, en waar ze standaard staan.
 *
 * Eén plek, zoals bij het menu en de functies per school. Een widget die je
 * niet mag zien bestaat hier niet - dan kan hij ook niet in een opgeslagen
 * indeling opduiken en kan het scherm er niet per ongeluk cijfers voor
 * berekenen.
 *
 * ## De standaardindeling staat in code, niet in de database
 *
 * Wie niets heeft ingesteld krijgt hem, en een widget die er later bijkomt
 * verschijnt dan vanzelf. Zou de standaard bij het aanmaken van een account
 * worden weggeschreven, dan zag een bestaande school nieuwe widgets nooit.
 */
class WidgetRegistry
{
    /** Het raster is twaalf kolommen breed; op mobiel wordt het er één. */
    public const KOLOMMEN = 12;

    /** De widgets die over cijfers en rapporten gaan; die bestaan niet bij de inzetkaart. */
    public const ALLEEN_PRESTATIE = [
        DashboardWidget::KpiRating,
        DashboardWidget::KpiReports,
        DashboardWidget::Development,
    ];

    /** @var array<int, bool> per school: werkt die met de inzetkaart? */
    protected array $inzet = [];

    public function __construct(protected Features $features) {}

    /**
     * De standaardindeling: hiërarchie van boven naar beneden.
     *
     * Vier kerncijfers naast elkaar, daaronder ontwikkeling breed naast
     * financieel smal, en onderaan klein wat er nog bij komt kijken.
     *
     * @return list<array{widget: DashboardWidget, x: int, y: int, w: int}>
     */
    public function defaultLayout(?User $user = null): array
    {
        // Een trainer is personeel, geen directie. Zijn standaarddashboard
        // beantwoordt zijn twee vragen - waar moet ik zijn, en wie moet ik nog
        // beoordelen - en niet die van de eigenaar. Hij kan er alsnog cijfers
        // bij zetten; dit is waar hij mee begint.
        if ($user !== null && $user->isTrainer() && ! $user->isEigenaar()) {
            return $this->trainerLayout();
        }

        return [
            ['widget' => DashboardWidget::KpiPlayers, 'x' => 0, 'y' => 0, 'w' => 3],
            ['widget' => DashboardWidget::KpiRating, 'x' => 3, 'y' => 0, 'w' => 3],
            ['widget' => DashboardWidget::KpiReports, 'x' => 6, 'y' => 0, 'w' => 3],
            ['widget' => DashboardWidget::KpiRevenue, 'x' => 9, 'y' => 0, 'w' => 3],
            ['widget' => DashboardWidget::Development, 'x' => 0, 'y' => 3, 'w' => 8],
            ['widget' => DashboardWidget::Finance, 'x' => 8, 'y' => 3, 'w' => 4],
            ['widget' => DashboardWidget::Trainings, 'x' => 0, 'y' => 10, 'w' => 6],
            ['widget' => DashboardWidget::Birthdays, 'x' => 6, 'y' => 10, 'w' => 6],
        ];
    }

    /**
     * De standaardindeling van een trainer.
     *
     * Zijn trainingen en de verjaardagen van zijn spelers. Geld en schoolbrede
     * cijfers staan er niet: die krijgt hij ook niet aangeboden.
     *
     * @return list<array{widget: DashboardWidget, x: int, y: int, w: int}>
     */
    public function trainerLayout(): array
    {
        // Waar moet ik zijn, en wie is er jarig. Zijn spelers staan als
        // eigen scherm in het menu; wie ze ook op zijn dashboard wil kan de
        // widget erbij zetten. Geen kerncijfers: dat is het bedrijf, niet zijn
        // werk.
        return [
            ['widget' => DashboardWidget::MyTrainings, 'x' => 0, 'y' => 0, 'w' => 6],
            ['widget' => DashboardWidget::Birthdays, 'x' => 6, 'y' => 0, 'w' => 6],
        ];
    }

    /**
     * De indeling van deze gebruiker: de opgeslagen indeling, of de standaard.
     *
     * Widgets die deze gebruiker niet mag zien vallen eruit, en de gaten die
     * dat achterlaat worden niet opgevuld - dat zou betekenen dat het scherm
     * van een trainer er anders uitziet dan hij het heeft neergezet.
     *
     * @return list<array{key: string, size: int, height: int, x: int, y: int, mobile: bool, compact: bool}>
     */
    public function layoutFor(User $user): array
    {
        $opgeslagen = $user->dashboard_layout['widgets'] ?? null;

        // Niets opgeslagen betekent de standaard; een opgeslagen lege lijst
        // betekent een leeg dashboard. Wie alles weghaalt hoort niet stiekem
        // de standaard terug te krijgen.
        $rijen = is_array($opgeslagen)
            ? $this->uitOpslag($opgeslagen)
            : $this->defaultLayout($user);

        $zichtbaar = array_filter($rijen, fn (array $rij) => $this->available($user, $rij['widget']));

        // De standaard is ontworpen voor een school met alles aan. Valt er een
        // tegel weg (geen Spelerskaarten, geen Betalingen, de inzetkaart), dan
        // schuift de rest aan in plaats van een gat te laten. Een opgeslagen
        // indeling blijft precies zoals hij is neergezet.
        if (! is_array($opgeslagen)) {
            $zichtbaar = $this->sluitAan(array_values($zichtbaar));
        }

        return array_values(array_map(fn (array $rij) => [
            'key' => $rij['widget']->value,
            'size' => $rij['w'],
            'height' => $rij['widget']->height(),
            'x' => $rij['x'],
            'y' => $rij['y'],
            // Of dit onderdeel op een telefoon staat. Het scherm bepaalt niet
            // zelf wat er weg mag; dat staat bij de widget, op één plek.
            'mobile' => $this->onMobile($user, $rij['widget']),
            // Twee naast elkaar op een telefoon, of over de volle breedte.
            'compact' => $rij['widget']->mobileCompact(),
        ], $zichtbaar));
    }

    /**
     * Zet de tegels opnieuw neer, rij voor rij, in dezelfde volgorde.
     *
     * Elke tegel houdt zijn standaardbreedte tot de rij vol is; daarna vult
     * elke rij met de toegestane breedtes de twaalf kolommen op, zo dicht
     * mogelijk bij de standaard. Met alles aan levert dit precies de
     * standaardindeling op.
     *
     * @param  list<array{widget: DashboardWidget, x: int, y: int, w: int}>  $rijen
     * @return list<array{widget: DashboardWidget, x: int, y: int, w: int}>
     */
    protected function sluitAan(array $rijen): array
    {
        $regels = [];
        $regel = [];
        $breedte = 0;

        foreach ($rijen as $rij) {
            if ($regel !== [] && $breedte + $rij['w'] > self::KOLOMMEN) {
                $regels[] = $regel;
                $regel = [];
                $breedte = 0;
            }

            $regel[] = $rij;
            $breedte += $rij['w'];
        }

        if ($regel !== []) {
            $regels[] = $regel;
        }

        $uit = [];
        $y = 0;

        foreach ($regels as $regel) {
            $breedtes = $this->vulRegel($regel);
            $x = 0;

            foreach ($regel as $i => $rij) {
                $uit[] = ['widget' => $rij['widget'], 'x' => $x, 'y' => $y, 'w' => $breedtes[$i]];
                $x += $breedtes[$i];
            }

            $y += max(array_map(fn (array $rij) => $rij['widget']->height(), $regel));
        }

        return $uit;
    }

    /**
     * De breedtes voor één rij die samen de twaalf kolommen vullen, zo dicht
     * mogelijk bij de standaard. Lukt dat niet, dan blijven de standaarden.
     *
     * @param  list<array{widget: DashboardWidget, x: int, y: int, w: int}>  $regel
     * @return list<int>
     */
    protected function vulRegel(array $regel): array
    {
        $standaard = array_map(fn (array $rij) => $rij['w'], $regel);
        $beste = null;
        $besteAfstand = PHP_INT_MAX;

        $probeer = function (int $i, array $gekozen) use (&$probeer, $regel, $standaard, &$beste, &$besteAfstand): void {
            if ($i === count($regel)) {
                if (array_sum($gekozen) !== self::KOLOMMEN) {
                    return;
                }

                $afstand = 0;

                foreach ($gekozen as $j => $w) {
                    $afstand += abs($w - $standaard[$j]);
                }

                if ($afstand < $besteAfstand) {
                    $beste = $gekozen;
                    $besteAfstand = $afstand;
                }

                return;
            }

            foreach ($regel[$i]['widget']->sizes() as $w) {
                $probeer($i + 1, [...$gekozen, $w]);
            }
        };

        $probeer(0, []);

        return $beste ?? $standaard;
    }

    /**
     * De widgets die deze gebruiker daadwerkelijk te zien krijgt.
     *
     * Het scherm rekent alleen uit wat hierin zit: een widget die uitstaat
     * kost geen enkele query.
     *
     * @return list<DashboardWidget>
     */
    public function visible(User $user): array
    {
        return array_values(array_map(
            fn (array $rij) => DashboardWidget::from($rij['key']),
            $this->layoutFor($user),
        ));
    }

    public function shows(User $user, DashboardWidget $widget): bool
    {
        return in_array($widget, $this->visible($user), true);
    }

    /**
     * Alles wat deze gebruiker zou mógen plaatsen, met wat erover te vertellen
     * valt. Straks de lijst achter "+ Widget toevoegen".
     *
     * @return list<array<string, mixed>>
     */
    public function describe(User $user): array
    {
        return array_values(array_map(fn (DashboardWidget $widget) => [
            'key' => $widget->value,
            'label' => $widget->label(),
            'description' => $widget->description(),
            'icon' => $widget->icon(),
            'sizes' => $widget->sizes(),
            'height' => $widget->height(),
            // Zodat de kiezer erbij kan zetten dat iets alleen op een groot
            // scherm staat, in plaats van dat je hem toevoegt en niets ziet.
            'mobile' => $this->onMobile($user, $widget),
            'compact' => $widget->mobileCompact(),
        ], array_filter(
            DashboardWidget::cases(),
            fn (DashboardWidget $widget) => $this->available($user, $widget),
        )));
    }

    /**
     * Opgeslagen rijen terugbrengen tot iets dat bestaat.
     *
     * Een sleutel die niet meer bestaat verdwijnt, en een breedte die niet mag
     * valt terug op de standaard. Zo kan een oude indeling het scherm nooit
     * stukmaken.
     *
     * @param  list<array<string, mixed>>  $rijen
     * @return list<array{widget: DashboardWidget, x: int, y: int, w: int}>
     */
    protected function uitOpslag(array $rijen): array
    {
        $schoon = [];

        foreach ($rijen as $rij) {
            $widget = DashboardWidget::tryFrom((string) ($rij['key'] ?? ''));

            if ($widget === null) {
                continue;
            }

            $breedte = (int) ($rij['w'] ?? 0);

            $schoon[] = [
                'widget' => $widget,
                'x' => max(0, min(self::KOLOMMEN - 1, (int) ($rij['x'] ?? 0))),
                'y' => max(0, (int) ($rij['y'] ?? 0)),
                'w' => in_array($breedte, $widget->sizes(), true) ? $breedte : $widget->defaultSize(),
            ];
        }

        return $schoon;
    }

    /**
     * Hoort deze widget op een telefoon - voor déze gebruiker?
     *
     * Verjaardagen staan bij de eigenaar niet op zijn telefoon (aardig om te
     * weten is geen reden om te scrollen), maar bij een trainer wel: die
     * feliciteert het kind zelf langs de lijn, en dat is precies waar hij zijn
     * telefoon pakt.
     */
    protected function onMobile(User $user, DashboardWidget $widget): bool
    {
        if ($widget === DashboardWidget::Birthdays && $user->isTrainer() && ! $user->isEigenaar()) {
            return true;
        }

        return $widget->onMobile();
    }

    protected function available(User $user, DashboardWidget $widget): bool
    {
        if ($widget->ownerOnly() && ! $user->isEigenaar()) {
            return false;
        }

        // "Mijn trainingen" en "mijn spelers" gaan over voor de groep staan.
        // Een ouder of speler heeft een eigen dashboard en komt hier niet.
        if ($widget->trainerOnly() && ! $user->isTrainer() && ! $user->isEigenaar()) {
            return false;
        }

        // Bij de inzetkaart zijn er geen cijfers en geen rapporten; een tegel
        // "gemiddelde rating" zou daar altijd leeg staan.
        if (in_array($widget, self::ALLEEN_PRESTATIE, true) && $this->usesEffort($user)) {
            return false;
        }

        $feature = $widget->feature();

        return $feature === null || $this->features->enabled($feature, $user->school);
    }

    /** Eén keer per school uitgerekend, niet per widget. */
    protected function usesEffort(User $user): bool
    {
        $id = (int) $user->school_id;

        return $this->inzet[$id] ??= RatingSettings::for($user->school)->usesEffort();
    }

    /** Puur voor de leesbaarheid van aanroepers. */
    public function feature(DashboardWidget $widget): ?Feature
    {
        return $widget->feature();
    }
}
