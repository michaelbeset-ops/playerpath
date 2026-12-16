<?php

namespace App\Enums;

/**
 * De basis waarop PlayerPath verkocht wordt.
 *
 * Er is één basis, en alles wat een school extra wil zet ze erbij als
 * uitbreiding (App\Enums\Addon). Dat vervangt de drie pakketten Start,
 * Ontwikkeling en Academie (december 2026): een school die alleen de
 * spelerskaart erbij wil, hoefde toen naar een pakket met dingen die ze niet
 * gebruikte. De migratie `2026_12_16_100000_replace_packages_with_addons`
 * zette de oude pakketten om.
 *
 * Een basis is niets meer dan een set functies met een prijs eraan. Het zet
 * de schakelaars uit App\Enums\Feature in één keer goed, samen met de
 * uitbreidingen die een functie aanzetten.
 *
 * **De basis dwingt niets af.** Na het kiezen kun je per school nog steeds
 * losse functies aan- of uitzetten; dan wijkt die school af en zegt het
 * scherm dat ook. Dat is met opzet: een afspraak die je maakt hoort niet
 * stilzwijgend teruggedraaid te worden.
 *
 * De prijzen staan hier alleen om ze in het beheerscherm te tonen en de
 * maandomzet op het platformoverzicht op te tellen. Er wordt niets mee
 * gefactureerd; PlayerPath stuurt zichzelf nog geen rekeningen. Ze moeten
 * gelijk lopen met de tarievenpagina op playerpath.nl (src/data/prijzen.ts).
 */
enum Package: string
{
    case Basis = 'basis';

    public function label(): string
    {
        return match ($this) {
            self::Basis => 'Basis',
        };
    }

    /**
     * In centen, zoals elk bedrag in dit project, en **exclusief btw**.
     *
     * Een voetbalschool is een onderneming en trekt de btw af, dus een prijs
     * ex btw is wat er in een gesprek en op het platformoverzicht hoort te
     * staan. Zet er nooit stilzwijgend een bedrag inclusief btw naast: dan
     * telt het overzicht 21% op dat nooit van jou was.
     */
    public function priceCents(): int
    {
        return match ($this) {
            self::Basis => 5900,
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Basis => 'Inschrijven, betalen, rooster, aanwezigheid, mededelingen en exports. Wat je extra wilt, zet je erbij.',
        };
    }

    /**
     * Welke functies bij de basis horen, zonder uitbreidingen.
     *
     * De ontwikkelingslaag (rapporten, spelerskaart, doelen) zit er niet in:
     * dat is de uitbreiding Spelerskaarten.
     *
     * @return list<Feature>
     */
    public function features(): array
    {
        return match ($this) {
            self::Basis => array_values(array_filter(
                Feature::cases(),
                fn (Feature $f) => Addon::forFeature($f) === null,
            )),
        };
    }

    /**
     * De schakelaars zoals deze basis plus deze uitbreidingen ze zet.
     *
     * @param  array<string, int>  $addons  sleutel van de uitbreiding => aantal
     * @return array<string, bool>
     */
    public function featureMap(array $addons = []): array
    {
        $aan = array_map(fn (Feature $f) => $f->value, $this->features());

        foreach (Addon::normalise($addons) as $sleutel => $aantal) {
            $feature = Addon::from($sleutel)->feature();

            if ($feature !== null) {
                $aan[] = $feature->value;
            }
        }

        return collect(Feature::cases())
            ->mapWithKeys(fn (Feature $f) => [$f->value => in_array($f->value, $aan, strict: true)])
            ->all();
    }

    /**
     * Wat een school per maand kost: de basis plus haar uitbreidingen.
     *
     * Een onbekende of lege basis telt voor niets mee, ook als er
     * uitbreidingen bij staan: een uitbreiding zonder basis bestaat niet.
     *
     * @param  array<string, int>|null  $addons
     */
    public static function monthlyCents(?string $package, ?array $addons): int
    {
        $basis = $package !== null ? self::tryFrom($package) : null;

        if ($basis === null) {
            return 0;
        }

        $totaal = $basis->priceCents();

        foreach (Addon::normalise($addons ?? []) as $sleutel => $aantal) {
            $totaal += Addon::from($sleutel)->priceCents() * $aantal;
        }

        return $totaal;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
