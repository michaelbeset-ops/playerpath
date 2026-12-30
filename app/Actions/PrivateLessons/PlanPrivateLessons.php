<?php

namespace App\Actions\PrivateLessons;

use App\Actions\Offerings\BookSlot;
use App\Models\Location;
use App\Models\Player;
use App\Models\Product;
use App\Models\Slot;
use App\Models\Training;
use App\Models\User;
use App\Notifications\PrivetrainingIngepland;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * De school zet zelf een privétraining in de agenda, voor een klant.
 *
 * Eén week of een reeks, zoals je bij de kapper meteen de volgende afspraak
 * maakt. Het zijn losse trainingen met elk een eigen rekening: valt er een uit,
 * dan raakt dat de rest niet. Boeken gaat via dezelfde weg als een ouder die
 * een moment kiest (BookSlot). De klant krijgt één bericht met alle data.
 */
class PlanPrivateLessons
{
    public function __construct(protected BookSlot $boeken) {}

    /** @return Collection<int, Training> */
    public function handle(
        Player $player,
        Product $product,
        CarbonImmutable $start,
        CarbonImmutable $eind,
        int $weken = 1,
        ?User $trainer = null,
        ?Location $locatie = null,
    ): Collection {
        $trainingen = DB::transaction(fn () => collect(range(0, max(1, $weken) - 1))->map(function (int $week) use ($player, $product, $start, $eind, $trainer, $locatie) {
            $locatie ??= $product->venue;

            $moment = Slot::create([
                'product_id' => $product->id,
                'user_id' => $trainer?->id,
                'starts_at' => $start->addWeeks($week),
                'ends_at' => $eind->addWeeks($week),
                'location_id' => $locatie?->id,
                'location' => $locatie->name ?? $product->location,
            ]);

            return $this->boeken->handle($moment, $player, doorSchool: true)->training()->firstOrFail();
        }));

        // Na de transactie: een mislukte opslag mag nooit alsnog een mail opleveren.
        $rekening = $trainingen->first()->slot?->purchase?->payments()->outstanding()->first();

        Notification::send($player->guardians, new PrivetrainingIngepland($trainingen->first(), $player, $rekening, $trainingen->all()));

        return $trainingen;
    }
}
