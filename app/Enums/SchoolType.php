<?php

namespace App\Enums;

/**
 * Het soort school, om er een in één tik passend in te richten.
 *
 * Een type is **een ingevuld formulier en geen aparte versie**: het zet
 * dezelfde instellingen die een school ook zelf kan kiezen (zie
 * App\Support\Schools\SchoolTailoring). Nergens in de app staat een
 * `if ($type === ...)`; na het kiezen telt alleen wat er is ingesteld.
 *
 * Een type zegt niets over de spelerskaart. Dat is een betaalde uitbreiding,
 * en welke van de twee kaarten het wordt kiest de school zelf.
 *
 * Opgeslagen in `schools.enrollment_settings['school_type']`; hernoem een
 * waarde dus niet zonder migratie.
 */
enum SchoolType: string
{
    case Groepen = 'groepen';
    case Doorlopend = 'doorlopend';
    case Prive = 'prive';
    case Kampen = 'kampen';

    public function label(): string
    {
        return match ($this) {
            self::Groepen => 'Groepen en blokken',
            self::Doorlopend => 'Vast lid per maand',
            self::Prive => 'Privétrainer',
            self::Kampen => 'Kampen en clinics',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Groepen => 'Traint in blokken van een paar weken. De ouder betaalt vooraf of in termijnen.',
            self::Doorlopend => 'Kinderen trainen elke week mee. De ouder betaalt elke maand.',
            self::Prive => 'Eén op één. De trainer plant zelf in en de klant betaalt na de training.',
            self::Kampen => 'Losse dagen en weken. Betaald is meteen ingeschreven.',
        };
    }

    /**
     * De antwoorden die bij dit type passen, op dezelfde sleutels als de
     * vragen in SchoolTailoring.
     *
     * Elk type beantwoordt dezelfde vragen, zodat wisselen van type nooit een
     * restje van het vorige achterlaat.
     *
     * @return array<string, mixed>
     */
    public function answers(): array
    {
        $gewoon = [
            'private_booking' => 'client',
            'private_payment' => 'before',
            'private_guest' => false,
            'private_phone' => false,
            'trajectories' => false,
            'private_weeks_new' => null,
            'private_weeks_regular' => null,
            'approval' => 'manual',
            'waitlist' => true,
            'single_training' => false,
            'notice_months' => 1,
        ];

        return match ($this) {
            self::Groepen => [
                ...$gewoon,
                'offering_types' => ['blok', 'kamp', 'proefles'],
                'payment_types' => ['upfront', 'installments'],
            ],
            self::Doorlopend => [
                ...$gewoon,
                'offering_types' => ['doorlopend', 'kamp', 'proefles'],
                'payment_types' => ['monthly'],
            ],
            self::Prive => [
                ...$gewoon,
                'offering_types' => ['privetraining', 'small_group', 'rittenkaart'],
                'payment_types' => ['upfront'],
                'private_booking' => 'school',
                'private_payment' => 'after',
                'private_guest' => true,
                'private_phone' => true,
                'trajectories' => true,
                'private_weeks_new' => 2,
                'private_weeks_regular' => 6,
                'waitlist' => false,
            ],
            self::Kampen => [
                ...$gewoon,
                'offering_types' => ['kamp', 'losse_training'],
                'payment_types' => ['upfront'],
                'approval' => 'automatic',
                'single_training' => true,
            ],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
