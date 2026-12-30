<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Een traject: een periode waarin een klant ergens naartoe werkt, met de
 * trainingen, de wedstrijdanalyses en de beelden die erbij horen.
 */
class Trajectory extends Model
{
    use BelongsToSchool;

    protected $fillable = ['player_id', 'name', 'goal', 'starts_on', 'ends_on', 'completed_at'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'completed_at' => 'datetime'];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function trainings(): HasMany
    {
        return $this->hasMany(Training::class);
    }

    public function matchAnalyses(): HasMany
    {
        return $this->hasMany(MatchAnalysis::class);
    }

    public function mediaItems(): HasMany
    {
        return $this->hasMany(MediaItem::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('completed_at');
    }

    /**
     * Hoeveel trainingen er geweest zijn, van hoeveel. Afgezegde tellen niet
     * mee: die zijn er niet geweest en komen er ook niet meer.
     *
     * @return array{done: int, total: int}
     */
    public function progress(): array
    {
        $trainingen = $this->trainings->whereNull('cancelled_at');

        return ['done' => $trainingen->filter(fn (Training $t) => $t->ends_at->isPast())->count(), 'total' => $trainingen->count()];
    }
}
