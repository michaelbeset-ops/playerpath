<?php

namespace App\Support\Trajectories;

use App\Enums\Feature;
use App\Enums\ProductType;
use App\Models\Consent;
use App\Models\MatchAnalysis;
use App\Models\MediaItem;
use App\Models\Player;
use App\Models\Product;
use App\Models\Report;
use App\Models\Training;
use App\Models\Trajectory;
use App\Models\User;
use App\Support\Features\Features;
use App\Support\Rating\RatingSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Alles van één klant op één scherm: het traject, de trainingen, de rapporten,
 * de wedstrijdanalyses en de beelden. School en klant zien hetzelfde; alleen
 * de knoppen verschillen.
 */
class ClientFile
{
    public function __construct(protected Features $features) {}

    /** Wie bericht krijgt over deze speler: de ouders en het kind zelf. */
    public static function audience(Player $player): Collection
    {
        return $player->guardians->concat([$player->user])->filter()->unique('id')->values();
    }

    /** @return array<string, mixed> */
    public function for(User $user, Player $player, ?int $gekozen): array
    {
        $trajecten = Trajectory::query()->where('player_id', $player->id)
            ->with('trainings.trainers:id,name')
            ->orderByRaw('completed_at is not null')->orderByDesc('starts_on')->orderByDesc('id')->get();

        $traject = $gekozen === null ? $trajecten->first() : $trajecten->firstWhere('id', $gekozen);
        abort_if($gekozen !== null && $traject === null, 404);

        // Wat nergens bij hoort staat bij het traject van nu, anders ziet
        // niemand het meer zodra er een traject is.
        $hoortHier = fn (Builder $q) => $q->where('player_id', $player->id)->when($traject, fn ($q) => $q
            ->where(fn ($w) => $w->where('trajectory_id', $traject->id)
                ->when($traject->is($trajecten->first()), fn ($w) => $w->orWhereNull('trajectory_id'))));

        $school = $user->can('createReport', $player);
        $rapporten = $this->features->enabled(Feature::Ontwikkeling, $player->school) && ! RatingSettings::for($player->school)->usesEffort();

        return [
            'player' => ['id' => $player->id, 'name' => $player->full_name, 'first_name' => $player->first_name, 'photo' => $player->photo_url],
            'trajectory' => $traject === null ? null : [
                'id' => $traject->id,
                'name' => $traject->name,
                'goal' => $traject->goal,
                'starts_on' => $traject->starts_on->toDateString(),
                'ends_on' => $traject->ends_on?->toDateString(),
                'period' => $traject->starts_on->translatedFormat('j F Y').($traject->ends_on ? ' t/m '.$traject->ends_on->translatedFormat('j F Y') : ''),
                'completed' => $traject->completed_at !== null,
                ...$traject->progress(),
            ],
            'trajectories' => $trajecten->map(fn (Trajectory $t) => ['id' => $t->id, 'name' => $t->name, 'completed' => $t->completed_at !== null])->values(),
            'trainings' => $this->trainingen($player, $traject),
            'reports' => $rapporten ? $this->rapporten($player, $traject) : null,
            'analyses' => $hoortHier(MatchAnalysis::query())->with('analyst:id,name')->latest('played_on')->latest('id')->get()
                ->map(fn (MatchAnalysis $a) => [
                    'id' => $a->id,
                    'opponent' => $a->opponent,
                    'played_on' => $a->played_on->format('d-m-Y'),
                    'question' => $a->question,
                    'video_url' => $a->video_url,
                    'analysis' => $a->analysis,
                    'analyst' => $a->analyst?->name,
                    'done' => $a->completed_at !== null,
                    'can_delete' => $user->can('delete', $a),
                ]),
            'media' => $hoortHier(MediaItem::query())->ready()->latest('id')->get()
                ->map(fn (MediaItem $m) => [
                    'id' => $m->id,
                    'kind' => $m->kind,
                    'caption' => $m->caption,
                    'date' => $m->created_at->format('d-m-Y'),
                    'until' => $m->expires_on->format('d-m-Y'),
                ]),
            'can' => [
                'manage' => $school,
                'delete' => $user->isEigenaar(),
                'plan' => $user->isEigenaar() && $player->is_active && $this->features->enabled(Feature::Betalingen, $player->school)
                    && Product::where('type', ProductType::Privetraining->value)->where('is_active', true)->exists(),
                'request' => ! $school && $user->can('create', [MatchAnalysis::class, $player]),
                'deleteMedia' => $school || $user->isOuder(),
            ],
            // Alleen voor de school: mag dit kind in beeld?
            'photoConsent' => ! $school || $this->beeldrecht($player),
        ];
    }

    /** @return list<array<string, mixed>> */
    protected function trainingen(Player $player, ?Trajectory $traject): array
    {
        $trainingen = $traject !== null
            ? $traject->trainings->sortBy('starts_at')
            : Training::query()->whereHas('slot', fn ($q) => $q->where('player_id', $player->id))
                ->with('trainers:id,name')->latest('starts_at')->limit(20)->get()->sortBy('starts_at');

        return $trainingen->map(fn (Training $t) => [
            'id' => $t->id,
            'date' => $t->starts_at->translatedFormat('D j M'),
            'time' => $t->starts_at->format('H:i').' - '.$t->ends_at->format('H:i'),
            'location' => $t->location,
            'trainers' => $t->trainers->pluck('name')->join(', '),
            'note' => $t->note,
            'state' => $t->cancelled_at !== null ? 'cancelled' : ($t->ends_at->isPast() ? 'done' : 'planned'),
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    protected function rapporten(Player $player, ?Trajectory $traject): array
    {
        return $player->reports()->with('trainer:id,name')
            ->when($traject, fn ($q) => $q->whereDate('reported_on', '>=', $traject->starts_on)
                ->when($traject->ends_on, fn ($q) => $q->whereDate('reported_on', '<=', $traject->ends_on)))
            ->latest('reported_on')->latest('id')->limit(20)->get()
            ->map(fn (Report $r) => [
                'id' => $r->id,
                'date' => $r->reported_on->format('d-m-Y'),
                'trainer' => $r->trainer?->name,
                'note' => $r->note,
            ])->all();
    }

    protected function beeldrecht(Player $player): bool
    {
        return Consent::query()->where('player_id', $player->id)
            ->whereHas('document', fn ($q) => $q->where('type', 'beeldrecht'))->exists();
    }
}
