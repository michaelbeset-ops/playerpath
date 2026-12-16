<?php

namespace App\Enums;

/**
 * Uitbreidingen die een school bovenop de basis (App\Enums\Package) zet.
 *
 * Opgeslagen in `schools.addons` als sleutel => aantal, en alleen wat aan
 * staat: `{"spelerskaarten": 1, "vestigingen": 2}`. Hernoem een sleutel dus
 * nooit zonder migratie.
 *
 * Een uitbreiding kan een functie aanzetten (Spelerskaarten zet de
 * ontwikkelingslaag aan), maar hoeft dat niet: eigen logo en kleuren en extra
 * vestigingen zijn afspraken over wat een school betaalt, geen schakelaar. De
 * huisstijl blijft voor elke school instelbaar; we dwingen niets af, net als
 * bij de basis.
 *
 * Prijzen in centen en exclusief btw, gelijk aan de tarievenpagina op
 * playerpath.nl.
 */
enum Addon: string
{
    case Spelerskaarten = 'spelerskaarten';
    case Huisstijl = 'huisstijl';
    case Vestigingen = 'vestigingen';

    public function label(): string
    {
        return match ($this) {
            self::Spelerskaarten => 'Spelerskaarten',
            self::Huisstijl => 'Eigen logo en kleuren',
            self::Vestigingen => 'Extra vestiging',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Spelerskaarten => 'Rapporten, de spelerskaart met levels en badges, doelen en de voortgang die ouders zien.',
            self::Huisstijl => 'De app, mails en inschrijfpagina in de huisstijl van de school.',
            self::Vestigingen => 'Per vestiging naast de eerste.',
        };
    }

    public function priceCents(): int
    {
        return match ($this) {
            self::Spelerskaarten => 1500,
            self::Huisstijl => 1500,
            self::Vestigingen => 2500,
        };
    }

    /**
     * Kan een school er meer dan één van nemen? Alleen vestigingen; de rest
     * is aan of uit.
     */
    public function perUnit(): bool
    {
        return $this === self::Vestigingen;
    }

    /** De functie die deze uitbreiding aanzet, als die er is. */
    public function feature(): ?Feature
    {
        return match ($this) {
            self::Spelerskaarten => Feature::Ontwikkeling,
            default => null,
        };
    }

    /** Welke uitbreiding zet deze functie aan? Null als hij bij de basis hoort. */
    public static function forFeature(Feature $feature): ?self
    {
        foreach (self::cases() as $addon) {
            if ($addon->feature() === $feature) {
                return $addon;
            }
        }

        return null;
    }

    /**
     * Maakt van wat er binnenkomt of opgeslagen staat een schone lijst:
     * alleen bekende sleutels, alleen wat aan staat, aan/uit wordt 1, een
     * aantal blijft een aantal. Een onbekende sleutel valt eruit in plaats
     * van een fout te geven, zodat een oude opslag nooit een scherm breekt.
     *
     * @param  array<string, mixed>  $addons
     * @return array<string, int>
     */
    public static function normalise(array $addons): array
    {
        $schoon = [];

        foreach (self::cases() as $addon) {
            $waarde = $addons[$addon->value] ?? null;
            $aantal = is_bool($waarde) ? (int) $waarde : (int) ($waarde ?? 0);

            if (! $addon->perUnit()) {
                $aantal = min($aantal, 1);
            }

            if ($aantal > 0) {
                $schoon[$addon->value] = $aantal;
            }
        }

        return $schoon;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
