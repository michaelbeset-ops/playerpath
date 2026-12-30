<?php

namespace App\Enums;

use App\Models\School;
use App\Support\Rating\CategoryNames;

/**
 * De categorieën waarop een trainer scoort.
 *
 * Keeper en veldspeler hebben elk hun eigen zes. Zes is bewust: het past op
 * één scherm zonder scrollen, en dat is de voorwaarde voor het 30-seconden-
 * rapport uit het bouwplan. Een school kan er uitzetten en er per positie twee
 * van zichzelf bij zetten; zie CategoryNames.
 */
enum ReportCategory: string
{
    // Keeper
    case Reflexen = 'reflexen';
    case Uitkomen = 'uitkomen';
    case Voetenwerk = 'voetenwerk';
    case EenTegenEen = 'een_tegen_een';
    case HogeBallen = 'hoge_ballen';
    case Communicatie = 'communicatie';
    case KeeperEigen1 = 'keeper_eigen_1';
    case KeeperEigen2 = 'keeper_eigen_2';

    // Veldspeler
    case Techniek = 'techniek';
    case Inzicht = 'inzicht';
    case Passing = 'passing';
    case Afwerking = 'afwerking';
    case Snelheid = 'snelheid';
    case Mentaliteit = 'mentaliteit';
    case VeldEigen1 = 'veld_eigen_1';
    case VeldEigen2 = 'veld_eigen_2';

    /** Een vrije plek: bestaat pas als de school hem een naam geeft. */
    public function isExtra(): bool
    {
        return in_array($this, [self::KeeperEigen1, self::KeeperEigen2, self::VeldEigen1, self::VeldEigen2], true);
    }

    /**
     * De naam zoals de school hem gebruikt (zie CategoryNames), anders de
     * standaard. Zonder $school geldt de actieve school; geef hem mee waar er
     * geen is, zoals op de openbare kaart.
     */
    public function label(?School $school = null): string
    {
        return CategoryNames::custom($this, $school) ?? $this->defaultLabel();
    }

    public function defaultLabel(): string
    {
        return match ($this) {
            self::Reflexen => 'Reflexen',
            self::Uitkomen => 'Uitkomen',
            self::Voetenwerk => 'Voetenwerk',
            self::EenTegenEen => '1-op-1',
            self::HogeBallen => 'Hoge ballen',
            self::Communicatie => 'Communicatie',
            self::Techniek => 'Techniek',
            self::Inzicht => 'Inzicht',
            self::Passing => 'Passing',
            self::Afwerking => 'Afwerking',
            self::Snelheid => 'Snelheid',
            self::Mentaliteit => 'Mentaliteit',
            self::KeeperEigen1, self::KeeperEigen2, self::VeldEigen1, self::VeldEigen2 => 'Eigen onderdeel',
        };
    }

    /**
     * Korte uitleg, zodat elke trainer hetzelfde bedoelt met een cijfer.
     *
     * Leeg bij een eigen naam: onze uitleg gaat over óns onderdeel.
     */
    public function hint(?School $school = null): string
    {
        if (CategoryNames::custom($this, $school) !== null) {
            return '';
        }

        return match ($this) {
            self::Reflexen => 'Reageren op schoten dichtbij',
            self::Uitkomen => 'Keuze en timing bij uitkomen',
            self::Voetenwerk => 'Voetenwerk en verplaatsing in het doel',
            self::EenTegenEen => 'Duel met een doorgebroken spits',
            self::HogeBallen => 'Voorzetten en hoge ballen pakken',
            self::Communicatie => 'Coachen en organiseren van de verdediging',
            self::Techniek => 'Balbeheersing en eerste aanname',
            self::Inzicht => 'Positiekeuze en spellezen',
            self::Passing => 'Kort en lang aanspelen',
            self::Afwerking => 'Kansen afmaken',
            self::Snelheid => 'Actiesnelheid met en zonder bal',
            self::Mentaliteit => 'Inzet, houding en coachbaarheid',
            default => '',
        };
    }

    /**
     * Waar de school deze positie op beoordeelt. Zonder $school geldt de
     * actieve school.
     *
     * @return list<self>
     */
    public static function forPosition(PlayerPosition $position, ?School $school = null): array
    {
        return array_values(array_filter(self::allForPosition($position), fn (self $c) => CategoryNames::active($c, $school)));
    }

    /**
     * Alles wat er voor deze positie bestaat, ook wat uitstaat.
     *
     * @return list<self>
     */
    public static function allForPosition(PlayerPosition $position): array
    {
        return match ($position) {
            PlayerPosition::Keeper => [
                self::Reflexen,
                self::Uitkomen,
                self::Voetenwerk,
                self::EenTegenEen,
                self::HogeBallen,
                self::Communicatie,
                self::KeeperEigen1,
                self::KeeperEigen2,
            ],
            PlayerPosition::Field => [
                self::Techniek,
                self::Inzicht,
                self::Passing,
                self::Afwerking,
                self::Snelheid,
                self::Mentaliteit,
                self::VeldEigen1,
                self::VeldEigen2,
            ],
        };
    }

    /** @return list<string> */
    public static function valuesForPosition(PlayerPosition $position, ?School $school = null): array
    {
        return array_map(fn (self $c) => $c->value, self::forPosition($position, $school));
    }
}
