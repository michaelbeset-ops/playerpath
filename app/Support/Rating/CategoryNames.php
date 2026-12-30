<?php

namespace App\Support\Rating;

use App\Enums\GoalStatus;
use App\Enums\PlayerPosition;
use App\Enums\ReportCategory;
use App\Models\Goal;
use App\Models\Player;
use App\Models\School;
use App\Support\PlayerCard\CalculatePlayerCard;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Waar een school op beoordeelt.
 *
 * Per positie zijn er zes gewone onderdelen, die een school een eigen naam kan
 * geven of kan uitzetten, en twee vrije plekken die pas bestaan als ze een naam
 * hebben. Zo zijn het er drie tot acht: genoeg voor een eigen manier van
 * werken, en het rapport past nog op één scherm.
 *
 * Opgeslagen in `schools.rating_settings` (`category_names`, `category_off`),
 * en alleen wat afwijkt. `ReportCategory::forPosition()` geeft wat er geldt; de
 * rest van de app hoeft hier niets van te weten.
 *
 * Een andere naam verandert geen cijfers, en een onderdeel uitzetten gooit er
 * geen weg: zet je het weer aan, dan staan ze er weer.
 */
class CategoryNames
{
    /** Langer past niet naast het cijfer op de kaart van 360 pixels breed. */
    public const MAX = 16;

    /** Met minder is een gemiddelde niet veel meer dan één cijfer. */
    public const MINIMUM = 3;

    /** De eigen naam, of null als de school de standaard gebruikt. */
    public static function custom(ReportCategory $category, ?School $school = null): ?string
    {
        $school ??= app(Tenancy::class)->school();

        return $school?->rating_settings['category_names'][$category->value] ?? null;
    }

    /** @return list<string> de gewone onderdelen die uitstaan */
    public static function off(School $school): array
    {
        return $school->rating_settings['category_off'] ?? [];
    }

    /** Beoordeelt deze school hierop? */
    public static function active(ReportCategory $category, ?School $school = null): bool
    {
        $school ??= app(Tenancy::class)->school();

        return $category->isExtra()
            ? self::custom($category, $school) !== null
            : ! in_array($category->value, $school?->rating_settings['category_off'] ?? [], true);
    }

    /**
     * Wat het formulier nodig heeft, per positie.
     *
     * @return list<array{key: string, label: string, categories: list<array{key: string, default: string, name: string, extra: bool, off: bool}>}>
     */
    public static function describe(School $school): array
    {
        return array_map(fn (PlayerPosition $positie) => [
            'key' => $positie->value,
            'label' => $positie->label(),
            'categories' => array_map(fn (ReportCategory $c) => [
                'key' => $c->value,
                'default' => $c->defaultLabel(),
                'name' => self::custom($c, $school) ?? '',
                'extra' => $c->isExtra(),
                'off' => ! $c->isExtra() && ! self::active($c, $school),
            ], ReportCategory::allForPosition($positie)),
        ], PlayerPosition::cases());
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $gewoon = array_filter(ReportCategory::cases(), fn (ReportCategory $c) => ! $c->isExtra());

        return [
            'category_names' => ['sometimes', 'array:'.implode(',', array_column(ReportCategory::cases(), 'value'))],
            'category_names.*' => ['nullable', 'string', 'max:'.self::MAX],
            'category_off' => ['sometimes', 'array'],
            'category_off.*' => ['string', 'in:'.implode(',', array_column($gewoon, 'value'))],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['category_names.*.max' => 'Hooguit '.self::MAX.' tekens, anders past het niet op de kaart.'];
    }

    /**
     * Twee onderdelen met dezelfde naam zijn op de kaart niet uit elkaar te
     * houden, en met minder dan drie valt er niets te middelen. Geeft de
     * foutmeldingen, per veld.
     *
     * @param  array<string, string|null>  $namen
     * @param  list<string>  $uit
     * @return array<string, string>
     */
    public static function problems(array $namen, array $uit): array
    {
        $fouten = [];

        foreach (PlayerPosition::cases() as $positie) {
            $gezien = [];

            foreach (ReportCategory::allForPosition($positie) as $c) {
                $eigen = trim((string) ($namen[$c->value] ?? ''));

                if ($c->isExtra() ? $eigen === '' : in_array($c->value, $uit, true)) {
                    continue;
                }

                $naam = mb_strtolower($eigen ?: $c->defaultLabel());

                if (in_array($naam, $gezien, true)) {
                    $fouten["category_names.{$c->value}"] = 'Deze naam staat er al bij deze positie.';
                }

                $gezien[] = $naam;
            }

            if (count($gezien) < self::MINIMUM) {
                $fouten["category_off.{$positie->value}"] = 'Laat er minstens '.self::MINIMUM.' aan staan.';
            }
        }

        return $fouten;
    }

    /**
     * Opslaan: leeg of gelijk aan de standaard betekent geen eigen naam.
     *
     * Verandert waaróp er beoordeeld wordt, dan verandert het gemiddelde. Alle
     * kaarten worden dus meteen opnieuw berekend; anders klopt een kaart pas na
     * het volgende rapport.
     *
     * @param  array<string, string|null>  $namen
     * @param  list<string>|null  $uit  null laat staan wat er stond
     * @return bool of er iets veranderde
     */
    public static function save(School $school, array $namen, ?array $uit = null): bool
    {
        $eigen = [];

        foreach (ReportCategory::cases() as $c) {
            $naam = trim((string) ($namen[$c->value] ?? ''));

            if ($naam !== '' && $naam !== $c->defaultLabel()) {
                $eigen[$c->value] = $naam;
            }
        }

        $was = $school->rating_settings ?? [];
        $uit = array_values(array_unique($uit ?? $was['category_off'] ?? []));
        sort($uit);

        if ($eigen == ($was['category_names'] ?? []) && $uit === ($was['category_off'] ?? [])) {
            return false;
        }

        DB::transaction(function () use ($school, $was, $eigen, $uit) {
            $voor = self::activeValues($school);
            $school->forceFill(['rating_settings' => [...$was, 'category_names' => $eigen, 'category_off' => $uit]])->save();
            $na = self::activeValues($school);

            if ($voor !== $na) {
                self::afterChange($school, array_values(array_diff($voor, $na)));
            }
        });

        return true;
    }

    /** @return list<string> */
    protected static function activeValues(School $school): array
    {
        return array_values(array_column(array_filter(ReportCategory::cases(), fn (ReportCategory $c) => self::active($c, $school)), 'value'));
    }

    /** @param list<string> $weg */
    protected static function afterChange(School $school, array $weg): void
    {
        // Een doel op iets waar niet meer op beoordeeld wordt, kan niemand nog
        // halen. Dan stopt het, in plaats van straks als gemist te tellen.
        Goal::withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('status', GoalStatus::Active->value)
            ->whereIn('category', $weg)
            ->update(['status' => GoalStatus::Cancelled->value]);

        // Deze actie draait ook vanuit het platformbeheer, waar de scope
        // openstaat: de school staat dus met de hand in de query.
        app(Tenancy::class)->forSchool($school, function () use ($school) {
            Player::withoutSchoolScope()
                ->where('school_id', $school->id)
                ->whereNotNull('rated_at')
                ->chunkById(100, function ($spelers) use ($school) {
                    foreach ($spelers as $speler) {
                        $speler->setRelation('school', $school);
                        app(CalculatePlayerCard::class)->refresh($speler);
                        app(RatingEngine::class)->recalculate($speler);
                    }
                });
        });
    }
}
