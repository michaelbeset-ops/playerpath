<?php

namespace App\Policies;

use App\Models\MatchAnalysis;
use App\Models\Player;
use App\Models\User;

/** De klant vraagt aan voor zijn eigen kind, de school schrijft de analyse. */
class MatchAnalysisPolicy
{
    public function __construct(protected PlayerPolicy $spelers) {}

    public function create(User $user, Player $player): bool
    {
        return $this->spelers->createReport($user, $player)
            || (($user->isOuder() || $user->isSpeler()) && $this->spelers->view($user, $player));
    }

    public function update(User $user, MatchAnalysis $analysis): bool
    {
        return $user->belongsToSameSchool($analysis) && $this->spelers->createReport($user, $analysis->player);
    }

    /** De klant kan een aanvraag intrekken zolang er nog niemand aan begon. */
    public function delete(User $user, MatchAnalysis $analysis): bool
    {
        return $this->update($user, $analysis)
            || ($user->belongsToSameSchool($analysis) && $analysis->requested_by === $user->id && $analysis->completed_at === null);
    }
}
