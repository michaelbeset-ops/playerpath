<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Een wedstrijdanalyse. De klant vraagt hem aan met een link naar de beelden,
 * of de school maakt hem uit zichzelf. Zonder `completed_at` wacht hij nog.
 */
class MatchAnalysis extends Model
{
    use BelongsToSchool;

    protected $fillable = ['player_id', 'trajectory_id', 'requested_by', 'analysed_by', 'opponent', 'played_on', 'question', 'video_url', 'analysis', 'completed_at'];

    protected function casts(): array
    {
        return ['played_on' => 'date', 'completed_at' => 'datetime'];
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function trajectory(): BelongsTo
    {
        return $this->belongsTo(Trajectory::class);
    }

    public function analyst(): BelongsTo
    {
        return $this->belongsTo(User::class, 'analysed_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('completed_at');
    }
}
