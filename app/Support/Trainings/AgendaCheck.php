<?php

namespace App\Support\Trainings;

use App\Models\Training;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Wat staat er al in de agenda?
 *
 * De eigenaar mag altijd dubbel plannen (twee trainers, twee veldjes), dus
 * hier wordt niets geweigerd; dit zegt alleen wat er staat.
 */
class AgendaCheck
{
    /** @return Collection<int, Training> */
    public function overlapping(CarbonInterface $start, CarbonInterface $eind, ?int $trainerId = null): Collection
    {
        return Training::query()
            ->whereNull('cancelled_at')
            ->where('starts_at', '<', $eind)
            ->where('ends_at', '>', $start)
            // Een andere trainer kan gewoon tegelijk staan; een training zonder
            // trainer kan van deze trainer zijn, dus die telt mee.
            ->when($trainerId !== null, fn (Builder $q) => $q->where(fn (Builder $t) => $t
                ->whereDoesntHave('trainers')
                ->orWhereHas('trainers', fn (Builder $u) => $u->whereKey($trainerId))))
            ->orderBy('starts_at')
            ->get();
    }

    /** @return list<array{id: int, label: string, player: string|null, time: string, trainers: string}> */
    public function day(CarbonInterface $dag): array
    {
        return Training::query()
            ->whereNull('cancelled_at')
            ->whereDate('starts_at', $dag->toDateString())
            ->with(['group', 'trainers', 'slot.product', 'slot.player'])
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Training $t) => [
                'id' => $t->id,
                'label' => $t->label(),
                'player' => $t->slot?->player?->full_name,
                'time' => $t->starts_at->format('H:i').' – '.$t->ends_at->format('H:i'),
                'trainers' => $t->trainers->pluck('name')->join(', '),
            ])
            ->all();
    }
}
