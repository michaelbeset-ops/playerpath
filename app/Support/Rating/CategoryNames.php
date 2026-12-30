<?php

namespace App\Support\Rating;

use App\Enums\PlayerPosition;
use App\Enums\ReportCategory;
use App\Models\School;
use App\Support\Tenancy\Tenancy;

/**
 * Hoe een school haar zes rapportonderdelen noemt.
 *
 * Alleen de náám is van de school; de zes plekken per positie liggen vast. Dat
 * houdt het rapport op één scherm, en kaart, doelen en voortgang blijven werken
 * zonder dat ze iets van een eigen naam hoeven te weten. Opgeslagen in
 * `schools.rating_settings['category_names']`, en alleen wat afwijkt.
 *
 * Een andere naam verandert geen cijfers: wat er al is ingevuld staat daarna
 * onder de nieuwe naam. De schermen waarschuwen daarvoor.
 */
class CategoryNames
{
    /** Langer past niet naast het cijfer op de kaart van 360 pixels breed. */
    public const MAX = 16;

    /** De eigen naam, of null als de school de standaard gebruikt. */
    public static function custom(ReportCategory $category, ?School $school = null): ?string
    {
        $school ??= app(Tenancy::class)->school();

        return $school?->rating_settings['category_names'][$category->value] ?? null;
    }

    /**
     * Wat het formulier nodig heeft: per positie de zes onderdelen.
     *
     * @return list<array{key: string, label: string, categories: list<array{key: string, default: string, name: string}>}>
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
            ], $positie->categories()),
        ], PlayerPosition::cases());
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'category_names' => ['sometimes', 'array:'.implode(',', array_column(ReportCategory::cases(), 'value'))],
            'category_names.*' => ['nullable', 'string', 'max:'.self::MAX],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return ['category_names.*.max' => 'Hooguit '.self::MAX.' tekens, anders past het niet op de kaart.'];
    }

    /**
     * Twee onderdelen met dezelfde naam zijn op de kaart niet uit elkaar te
     * houden. Geeft de foutmeldingen, per veld.
     *
     * @param  array<string, string|null>  $namen
     * @return array<string, string>
     */
    public static function duplicates(array $namen): array
    {
        $fouten = [];

        foreach (PlayerPosition::cases() as $positie) {
            $gezien = [];

            foreach ($positie->categories() as $c) {
                $naam = mb_strtolower(trim((string) ($namen[$c->value] ?? '')) ?: $c->defaultLabel());

                if (in_array($naam, $gezien, true)) {
                    $fouten["category_names.{$c->value}"] = 'Deze naam staat er al bij deze positie.';
                }

                $gezien[] = $naam;
            }
        }

        return $fouten;
    }

    /** Opslaan: leeg of gelijk aan de standaard betekent geen eigen naam. */
    public static function save(School $school, array $namen): void
    {
        $eigen = [];

        foreach (ReportCategory::cases() as $c) {
            $naam = trim((string) ($namen[$c->value] ?? ''));

            if ($naam !== '' && $naam !== $c->defaultLabel()) {
                $eigen[$c->value] = $naam;
            }
        }

        $school->forceFill([
            'rating_settings' => array_merge($school->rating_settings ?? [], ['category_names' => $eigen]),
        ])->save();
    }
}
