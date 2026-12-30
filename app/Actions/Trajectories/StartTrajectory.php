<?php

namespace App\Actions\Trajectories;

use App\Models\Player;
use App\Models\Training;
use App\Models\Trajectory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Een traject beginnen, los of bij het inplannen van een reeks.
 *
 * De privétrainingen die in de periode al in de agenda staan gaan vanzelf mee.
 * Een trainer begint vaak pas over een traject als de eerste afspraken er al
 * zijn, en die met de hand koppelen is werk dat niemand doet.
 */
class StartTrajectory
{
    /** @param array{name: string, goal?: string|null, starts_on: mixed, ends_on?: mixed} $gegevens */
    public function handle(Player $player, array $gegevens): Trajectory
    {
        return DB::transaction(function () use ($player, $gegevens) {
            $traject = Trajectory::create(['player_id' => $player->id, ...$gegevens]);

            Training::query()
                ->whereNull('trajectory_id')
                ->whereHas('slot', fn ($q) => $q->where('player_id', $player->id))
                ->where('starts_at', '>=', $traject->starts_on->startOfDay())
                ->when($traject->ends_on, fn ($q) => $q->where('starts_at', '<=', $traject->ends_on->endOfDay()))
                ->update(['trajectory_id' => $traject->id]);

            return $traject;
        });
    }

    /**
     * Net ingeplande trainingen erbij zetten. Loopt de reeks langer door dan
     * het traject, dan schuift het einde mee.
     *
     * @param  iterable<int, Training>  $trainingen
     */
    public function add(Trajectory $traject, iterable $trainingen): void
    {
        $trainingen = collect($trainingen);
        Training::query()->whereKey($trainingen->pluck('id'))->update(['trajectory_id' => $traject->id]);

        /** @var Carbon|null $laatste */
        $laatste = $trainingen->max('starts_at');

        if ($laatste !== null && $traject->ends_on !== null && $laatste->toDateString() > $traject->ends_on->toDateString()) {
            $traject->update(['ends_on' => $laatste->toDateString()]);
        }
    }
}
