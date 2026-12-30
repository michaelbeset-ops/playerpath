<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Een foto of video die de school met een klant deelt.
 *
 * Staat op de afgeschermde schijf en is alleen via de app te bekijken, nooit
 * via een los adres: het zijn beelden van een kind. Hij heeft altijd een
 * einddatum; zie `media:prune`.
 */
class MediaItem extends Model
{
    use BelongsToSchool;

    public const DISK = 'local';

    public const PHOTO = 'photo';

    public const VIDEO = 'video';

    protected $fillable = ['player_id', 'trajectory_id', 'user_id', 'kind', 'path', 'mime', 'size', 'caption', 'ready_at', 'expires_on'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'ready_at' => 'datetime', 'expires_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (MediaItem $item) => Storage::disk(self::DISK)->delete($item->path));
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function scopeReady(Builder $query): Builder
    {
        return $query->whereNotNull('ready_at')->whereDate('expires_on', '>=', now()->toDateString());
    }

    public function isReady(): bool
    {
        return $this->ready_at !== null && $this->expires_on->endOfDay()->isFuture();
    }
}
