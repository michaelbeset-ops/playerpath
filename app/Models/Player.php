<?php

namespace App\Models;

use App\Enums\PlayerPosition;
use App\Models\Concerns\BelongsToSchool;
use App\Support\Trainers\TrainerScope;
use Database\Factories\PlayerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Player extends Model
{
    /** @use HasFactory<PlayerFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * De twee sleutels die zonder wachtwoord toegang geven: nooit vanzelf mee in
     * een array of JSON. Wie ze mag zien bouwt de link zelf.
     *
     * @var list<string>
     */
    protected $hidden = ['share_token', 'child_token'];

    protected $fillable = [
        'user_id',
        'first_name',
        'last_name',
        'date_of_birth',
        'position',
        'shirt_number',
        'is_active',
        'is_regular',
    ];

    /**
     * De doorgerekende kaartcijfers worden nooit met de hand gezet, alleen
     * door CalculatePlayerCard. Daarom staan ze niet in $fillable.
     */
    protected function casts(): array
    {
        return [
            'is_demo' => 'boolean',
            'date_of_birth' => 'date',
            'position' => PlayerPosition::class,
            'is_active' => 'boolean',
            'is_regular' => 'boolean',
            'category_ratings' => 'array',
            'overall_rating' => 'integer',
            'rated_at' => 'datetime',
            'shared_at' => 'datetime',
            'child_link_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'greeted_on' => 'date',
            'xp' => 'integer',
            'category_changed_on' => 'date',
        ];
    }

    /**
     * De klok van de bewaartermijn loopt vanaf de dag dat iemand stopt.
     *
     * Bewust hier en niet in een controller: een speler wordt op meer dan een
     * plek op niet-actief gezet, en de datum mag nooit van de plek afhangen.
     * `deactivated_at` staat daarom ook niet in $fillable.
     */
    protected static function booted(): void
    {
        // De foto gaat mee. Anders bleef de foto van een kind op de schijf
        // (en via zijn adres op te vragen) nadat de rest al weg was.
        static::deleted(function (Player $model) {
            // De rijen verdwijnen via de database, de bestanden niet.
            Storage::disk(MediaItem::DISK)->deleteDirectory("media/{$model->school_id}/{$model->id}");

            if ($model->photo_path !== null) {
                Storage::disk('public')->delete($model->photo_path);
            }
        });

        static::saving(function (Player $player) {
            if ($player->isDirty('is_active')) {
                $player->deactivated_at = $player->is_active ? null : now();

                // Wie stopt, houdt geen open links: de deel-link en de
                // kind-link gaan dicht zodra de speler op niet-actief gaat.
                if (! $player->is_active) {
                    $player->share_token = null;
                    $player->shared_at = null;
                    $player->child_token = null;
                    $player->child_link_at = null;
                }
            }
        });
    }

    public function trajectories(): HasMany
    {
        return $this->hasMany(Trajectory::class);
    }

    /** De foto's en video's die met deze klant gedeeld zijn. */
    public function mediaItems(): HasMany
    {
        return $this->hasMany(MediaItem::class);
    }

    /** De momenten van zijn privétrainingen. */
    public function slots(): HasMany
    {
        return $this->hasMany(Slot::class);
    }

    /** Het eigen inlogaccount van de speler (mag ontbreken). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** Het lopende abonnement, als dat er is. */
    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()->active()->latest('starts_on')->first();
    }

    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class);
    }

    /** Eigen mijlpalen die een trainer heeft toegekend; zie BadgeSettings. */
    public function awardedBadges(): HasMany
    {
        return $this->hasMany(PlayerBadge::class);
    }

    /** Inzetpunten per training (inzetkaart). */
    public function effortRatings(): HasMany
    {
        return $this->hasMany(EffortRating::class);
    }

    /** Begin- en eindniveau per cursus (inzetkaart). */
    public function courseAssessments(): HasMany
    {
        return $this->hasMany(CourseAssessment::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /** Waar deze speler aan meedoet: blokken, kampen, doorlopende training. */
    public function participations(): HasMany
    {
        return $this->hasMany(Participation::class);
    }

    /** De ouders/verzorgers van deze speler. */
    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'guardian_player')
            ->withPivotValue('school_id', $this->pivotSchoolId())
            ->withPivot('relationship')
            ->withTimestamps();
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->withPivotValue('school_id', $this->pivotSchoolId())
            ->withTimestamps();
    }

    /** De XP-boekhouding; `xp` op de speler is de som. */
    public function xpEvents(): HasMany
    {
        return $this->hasMany(XpEvent::class);
    }

    /** De kaarten van vorige jaargangen. */
    public function cardSeasons(): HasMany
    {
        return $this->hasMany(PlayerCardSeason::class)->orderByDesc('season');
    }

    /** Wat deze speler heeft afgenomen: rittenkaarten, kampen, losse trainingen. */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth?->age;
    }

    /**
     * De profielfoto, of null.
     *
     * `photo_path` staat niet in $fillable: een foto gaat altijd via
     * Support\Media\ProfilePhoto, want daar wordt het oude bestand opgeruimd
     * en de nieuwe vierkant gemaakt.
     */
    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path === null ? null : Storage::url($this->photo_path);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isShared(): bool
    {
        return $this->share_token !== null;
    }

    /** Heeft dit kind een eigen link naar zijn kaart (zonder inlog)? */
    public function hasChildLink(): bool
    {
        return $this->child_token !== null;
    }

    /**
     * De naam zoals hij op een publiek gedeelde kaart mag staan.
     *
     * Voornaam plus initiaal: genoeg om je kind te herkennen, te weinig om een
     * vreemde iets te geven waar hij wat mee kan.
     */
    public function getPublicNameAttribute(): string
    {
        return trim($this->first_name.' '.mb_substr($this->last_name, 0, 1).'.');
    }

    /** Heeft deze speler al cijfers op zijn kaart? */
    public function hasRating(): bool
    {
        return $this->overall_rating !== null;
    }

    /** Is dit een voorbeeldrij, neergezet bij het opstarten van de school? */
    public function scopeDemo(Builder $query): Builder
    {
        return $query->where('is_demo', true);
    }

    /**
     * Alleen wat de school zelf heeft ingevoerd.
     *
     * De startchecklist telt hiermee: anders is je school "af" zonder dat je
     * ooit een echte speler hebt toegevoegd.
     */
    public function scopeReal(Builder $query): Builder
    {
        return $query->where('is_demo', false);
    }

    /**
     * Wat deze gebruiker hiervan mag zien.
     *
     * Voor een trainer zijn dat zijn eigen spelers (zie TrainerScope); voor de
     * eigenaar alles. Eén regel in elke lijst, zodat "mijn" overal hetzelfde is.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        // Eigenaar en trainer: de school, of de eigen groepen. Ieder ander
        // (ouder, speler) alleen de eigen kinderen of zichzelf. Zonder die
        // grens gaf elke lijst die hierop leunt een ouder de hele school.
        if (! $user->isEigenaar() && ! $user->isTrainer() && ! $user->isPlatformbeheerder()) {
            return $query->whereKey($user->visiblePlayerIds());
        }

        return app(TrainerScope::class)->players($query, $user);
    }
}
