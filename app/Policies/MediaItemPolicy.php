<?php

namespace App\Policies;

use App\Models\MediaItem;
use App\Models\Player;
use App\Models\User;

/**
 * Beelden van een kind: te zien voor de school, de trainer van dit kind, de
 * ouders en het kind zelf. Plaatsen en weghalen doet de school; een ouder kan
 * een beeld van zijn eigen kind altijd weghalen.
 */
class MediaItemPolicy
{
    public function __construct(protected PlayerPolicy $spelers) {}

    public function view(User $user, MediaItem $item): bool
    {
        return $user->belongsToSameSchool($item) && $this->spelers->view($user, $item->player);
    }

    public function create(User $user, Player $player): bool
    {
        return $this->spelers->createReport($user, $player);
    }

    public function upload(User $user, MediaItem $item): bool
    {
        return $user->belongsToSameSchool($item) && $item->user_id === $user->id && $item->ready_at === null;
    }

    public function delete(User $user, MediaItem $item): bool
    {
        return $user->belongsToSameSchool($item)
            && ($this->spelers->createReport($user, $item->player) || ($user->isOuder() && $this->spelers->view($user, $item->player)));
    }
}
