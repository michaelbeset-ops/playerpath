<?php

namespace App\Policies;

use App\Models\Player;
use App\Models\Trajectory;
use App\Models\User;

/** Wie de speler mag zien, ziet zijn traject; bijhouden doet wie hem ook beoordeelt. */
class TrajectoryPolicy
{
    public function __construct(protected PlayerPolicy $spelers) {}

    public function viewAny(User $user): bool
    {
        return $user->school_id !== null;
    }

    public function view(User $user, Trajectory $trajectory): bool
    {
        return $user->belongsToSameSchool($trajectory) && $this->spelers->view($user, $trajectory->player);
    }

    public function create(User $user, Player $player): bool
    {
        return $this->spelers->createReport($user, $player);
    }

    public function update(User $user, Trajectory $trajectory): bool
    {
        return $user->belongsToSameSchool($trajectory) && $this->spelers->createReport($user, $trajectory->player);
    }

    public function delete(User $user, Trajectory $trajectory): bool
    {
        return $user->belongsToSameSchool($trajectory) && $user->isEigenaar();
    }
}
