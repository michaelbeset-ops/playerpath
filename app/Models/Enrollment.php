<?php

namespace App\Models;

use App\Enums\Daypart;
use App\Enums\EnrollmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PlayerPosition;
use App\Enums\ProductType;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasStatusMachine;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use BelongsToSchool, HasFactory, HasStatusMachine;

    protected $fillable = [
        'first_name',
        'last_name',
        'date_of_birth',
        'position',
        'guardian_name',
        'guardian_email',
        'guardian_phone',
        'relationship',
        'product_id',
        'payment_option_id',
        'order_id',
        'guardian_user_id',
        'payment_method',
        'waitlist',
        'note',
        'details',
    ];

    /**
     * Een nieuwe inschrijving begint als concept. De kolom zelf heeft nog de
     * oude standaard 'pending', en die bestaat in de statusmachine niet meer:
     * zonder deze regel stond een net aangemaakte inschrijving tot haar eerste
     * statuswissel op een waarde die niemand kan lezen of tellen.
     */
    protected $attributes = [
        'status' => 'concept',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'position' => PlayerPosition::class,
            'payment_method' => PaymentMethod::class,
            'status' => EnrollmentStatus::class,
            'waitlist' => 'boolean',
            'handled_at' => 'datetime',
            // Met de medische bijzonderheden van het kind erin: versleuteld.
            'details' => 'encrypted:array',
            // Het tegenvoorstel van de school; zie ProposePrivateTraining.
            'proposal' => 'array',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refund_cents' => 'integer',
            'renewal_invited_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    /** De gekozen betaalvorm; het bedrag zelf staat op de order en de afspraak. */
    public function paymentOption(): BelongsTo
    {
        return $this->belongsTo(PaymentOption::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** De ouder met een account, zodra die er is. */
    public function guardian(): BelongsTo
    {
        return $this->belongsTo(User::class, 'guardian_user_id');
    }

    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_id');
    }

    /** De momenten die uit deze inschrijving zijn ingepland (alleen bij een privétraining). */
    public function slots(): HasMany
    {
        return $this->hasMany(Slot::class);
    }

    /**
     * Een aanvraag voor een privétraining: geen plek in een vast rooster, maar
     * een vraag om een afspraak. Zie Actions\Enrollments\PlanPrivateTraining.
     */
    public function isPrivateRequest(): bool
    {
        return $this->product?->type === ProductType::Privetraining;
    }

    /**
     * De training die voor deze aanvraag in de agenda staat. Afgeleid, niet
     * opgeslagen: is hij verwijderd of afgezegd, dan is er weer niets gepland.
     */
    public function plannedTraining(): ?Training
    {
        return $this->slots
            ->map(fn (Slot $slot) => $slot->training)
            ->filter(fn (?Training $training) => $training !== null && ! $training->isCancelled())
            ->sortBy('starts_at')
            ->last();
    }

    /**
     * De dagen die de ouder in de agenda aantikte bij het aanvragen.
     *
     * @return list<CarbonImmutable>
     */
    public function preferredDates(): array
    {
        return array_map(fn (string $dag) => CarbonImmutable::parse($dag), $this->details['preferred_dates'] ?? []);
    }

    /** "middag of avond", of null als elk dagdeel goed is. */
    public function preferredDayparts(): ?string
    {
        return collect(Daypart::cases())
            ->filter(fn (Daypart $deel) => in_array($deel->value, $this->details['preferred_dayparts'] ?? [], strict: true))
            ->map(fn (Daypart $deel) => $deel->value)
            ->join(', ', ' of ') ?: null;
    }

    /** Kan de school hier (opnieuw) een training voor inplannen? */
    public function canBePlanned(): bool
    {
        return $this->isPrivateRequest()
            && in_array($this->status, [
                EnrollmentStatus::AwaitingApproval,
                EnrollmentStatus::AwaitingPayment,
                EnrollmentStatus::PaymentFailed,
                EnrollmentStatus::Confirmed,
                EnrollmentStatus::Active,
            ], strict: true)
            && $this->plannedTraining() === null;
    }

    /**
     * Wanneer het begint, voor het restitutiebeleid. Een aanbod heeft een
     * startdatum; bij een privétraining is dat de afspraak zelf.
     */
    public function startsOn(): ?CarbonInterface
    {
        return $this->isPrivateRequest() ? $this->plannedTraining()?->starts_at : $this->product?->starts_on;
    }

    /** Wat nog bij de school ligt om goed te keuren. */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', EnrollmentStatus::AwaitingApproval->value);
    }

    /** Alles wat nog niet rond of afgesloten is. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(
            fn (EnrollmentStatus $s) => $s->value,
            array_filter(EnrollmentStatus::cases(), fn (EnrollmentStatus $s) => $s->isOpen()),
        ));
    }

    /** Wat een plek in het aanbod vasthoudt zonder al bevestigd te zijn. Zie EnrollmentStatus::holdsSpot(). */
    public function scopeHoldingSpot(Builder $query): Builder
    {
        return $query->whereIn('status', EnrollmentStatus::holdingSpot());
    }

    public function getChildNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth?->age;
    }
}
