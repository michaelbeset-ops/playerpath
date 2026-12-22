<?php

namespace App\Models;

use App\Enums\BillingInterval;
use App\Enums\BillingType;
use App\Enums\OfferingStatus;
use App\Enums\ParticipationStatus;
use App\Enums\PaymentOptionType;
use App\Enums\PlayerPosition;
use App\Enums\ProductAudience;
use App\Enums\ProductType;
use App\Models\Concerns\BelongsToSchool;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * Wat een school verkoopt: een abonnement, een rittenkaart, een losse
 * training, een kamp.
 *
 * Eén lijst voor alles. Twee prijslijsten naast elkaar zou betekenen dat je
 * bij elke vraag moet nadenken waar iets ook alweer staat.
 *
 * Het bedrag staat hier als **richtprijs**. Zodra iemand het product afneemt
 * wordt het bedrag overgenomen in het abonnement of de aankoop; verhoogt de
 * school later haar prijs, dan verandert een lopende afspraak niet mee. Zie
 * ook de afspraken over geld in CLAUDE.md.
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToSchool, HasFactory;

    protected $fillable = [
        'name',
        'description',
        'type',
        'billing_type',
        'amount_cents',
        'credits',
        'validity_months',
        'vat_rate',
        'interval',
        'starts_on',
        'ends_on',
        'capacity',
        'min_participants',
        'min_age',
        'max_age',
        'audience',
        'sessions_count',
        'schedule',
        'location',
        'location_id',
        'status',
        'stops_at_end',
        'is_active',
    ];

    /**
     * De locatie, als er een gekozen is.
     *
     * Heet bewust `venue()` en niet `location()`: `location` is de tekstkolom
     * met de naam zoals die op dat moment was. Zou de relatie zo heten, dan
     * levert `$training->location` de ene keer een string en de andere keer een
     * model op, afhankelijk van wat er toevallig geladen is.
     *
     * Dat de naam ernaast blijft staan is dezelfde regel als bij een aankoop,
     * die naam en bedrag overneemt: een locatie hernoemen mag de agenda van
     * vorig seizoen niet herschrijven.
     */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    protected function casts(): array
    {
        return [
            'is_demo' => 'boolean',
            'type' => ProductType::class,
            'billing_type' => BillingType::class,
            'status' => OfferingStatus::class,
            'amount_cents' => 'integer',
            'capacity' => 'integer',
            'min_participants' => 'integer',
            'min_age' => 'integer',
            'max_age' => 'integer',
            'schedule' => 'array',
            'audience' => ProductAudience::class,
            'sessions_count' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'stops_at_end' => 'boolean',
            'credits' => 'integer',
            'validity_months' => 'integer',
            'vat_rate' => 'integer',
            'interval' => BillingInterval::class,
            'is_active' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** De eenmalige aankopen van dit product. */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Aanbod dat per maand loopt; de rest is een eenmalige aankoop.
     *
     * De administratie volgt de **betaalwijze**, niet het soort: een blok van
     * zes weken dat per maand betaald wordt is een abonnement met een
     * einddatum, en doorlopende training die je in één keer voor een jaar
     * afrekent is dat juist niet.
     */
    public function scopeRecurring(Builder $query): Builder
    {
        return $query->where('billing_type', BillingType::Maandelijks->value);
    }

    public function scopePurchasable(Builder $query): Builder
    {
        return $query->where('billing_type', '!=', BillingType::Maandelijks->value);
    }

    /** Loopt dit als abonnement? Zie scopeRecurring(). */
    public function isRecurring(): bool
    {
        return $this->billing_type === BillingType::Maandelijks;
    }

    /** Staat dit aanbod open én is er nog plek? */
    public function acceptsSignups(): bool
    {
        return $this->is_active && $this->status->acceptsSignups() && ! $this->isFull();
    }

    /**
     * Vol? Zonder capaciteit is er geen grens, en dan is dit nooit waar.
     *
     * Bewust geteld en niet opgeslagen: een opgeslagen "vol" blijft staan zodra
     * iemand afzegt, en dan weigert een school een plek die er wel is.
     */
    public function isFull(): bool
    {
        if ($this->capacity === null) {
            return false;
        }

        return $this->spotsTaken() >= $this->capacity;
    }

    /**
     * Bezet: de bevestigde deelnemers plus wie nog op goedkeuring of betaling
     * wacht. Die laatste groep weglaten liet een aanbod van tien plekken
     * vijftien aanmeldingen aannemen zolang er nog niemand betaald had.
     */
    public function spotsTaken(): int
    {
        $bevestigd = $this->participations_count
            ?? $this->participations()->where('status', ParticipationStatus::Confirmed->value)->count();
        $wachtend = $this->pending_enrollments_count
            ?? $this->enrollments()->holdingSpot()->count();

        return (int) $bevestigd + (int) $wachtend;
    }

    /** De tellingen voor spotsTaken() in één query, voor lijsten. */
    public function scopeWithSpotsTaken(Builder $query): Builder
    {
        return $query->withCount([
            'participations' => fn ($q) => $q->confirmed(),
            'enrollments as pending_enrollments_count' => fn ($q) => $q->holdingSpot(),
        ]);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /** Hoeveel plekken er nog vrij zijn, of null als er geen grens is. */
    public function spotsLeft(): ?int
    {
        return $this->capacity === null ? null : max(0, $this->capacity - $this->spotsTaken());
    }

    /** De afbeelding in de shop, als de school er een heeft gezet. */
    public function getImageUrlAttribute(): ?string
    {
        return $this->photo_path ? Storage::url($this->photo_path) : null;
    }

    /** Past deze positie bij dit aanbod? Een keeperskamp is niet voor een spits. */
    public function fitsPosition(?PlayerPosition $position): bool
    {
        return $position === null || ($this->audience ?? ProductAudience::All)->fits($position);
    }

    /**
     * Een aanbod zonder betaalvorm kan niemand kiezen: het inschrijfformulier
     * vraagt er altijd een. Dus krijgt elk nieuw aanbod meteen zijn eigen
     * betaalwijze als standaard. Het aanbodformulier zet daarna de echte
     * lijst (syncPaymentOptions werkt deze dan bij).
     */
    protected static function booted(): void
    {
        // De foto gaat mee. Anders bleef de foto op de schijf
        // nadat de rest al weg was.
        static::deleted(function (Product $model) {
            if ($model->photo_path !== null) {
                Storage::disk('public')->delete($model->photo_path);
            }
        });

        static::created(function (Product $product) {
            if ($product->paymentOptions()->exists()) {
                return;
            }

            // Rechtstreeks, niet via syncPaymentOptions: die slaat ook het
            // aanbod zelf op, en dat kan niet midden in het aanmaken.
            $product->paymentOptions()->make([
                ...self::standaardBetaalvorm($product),
                'is_default' => true,
                'sort' => 0,
            ])->forceFill(['school_id' => $product->school_id])->save();
        });
    }

    /** @return array{type: string, amount_cents: int, interval: string|null} */
    public static function standaardBetaalvorm(Product $product): array
    {
        $maandelijks = $product->billing_type === BillingType::Maandelijks;

        return [
            'type' => $maandelijks ? PaymentOptionType::Abonnement->value : PaymentOptionType::Eenmalig->value,
            'amount_cents' => (int) $product->amount_cents,
            'interval' => $maandelijks ? ($product->interval?->value ?? 'monthly') : null,
        ];
    }

    /**
     * De manieren om dit aanbod te betalen: eenmalig, termijnen of abonnement.
     *
     * Precies één is de standaard; die staat ook in `billing_type`,
     * `amount_cents` en `interval` op het aanbod zelf, zodat alles wat vóór
     * de betaalvormen bestond blijft werken. Zie syncPaymentOptions().
     */
    public function paymentOptions(): HasMany
    {
        return $this->hasMany(PaymentOption::class)->whereNull('archived_at')->orderBy('sort');
    }

    public function defaultPaymentOption(): HasOne
    {
        return $this->hasOne(PaymentOption::class)->whereNull('archived_at')->where('is_default', true);
    }

    /**
     * De betaalvormen vervangen door deze lijst, en de standaard overnemen op
     * het aanbod zelf.
     *
     * De eerste in de lijst is de standaard. Een abonnement als standaard maakt
     * het aanbod "maandelijks" voor de rest van de app; alles anders "eenmalig".
     *
     * @param  list<array{type: string, amount_cents: int, installments?: int|null, interval?: string|null, label?: string|null}>  $opties
     */
    public function syncPaymentOptions(array $opties): void
    {
        // Bijwerken, niet wissen en opnieuw maken. Een inschrijving of
        // abonnement wijst naar een betaalvorm; met wissen verloor elke
        // lopende inschrijving bij elke wijziging (ook een typfout in de
        // naam) haar keuze, en kreeg een abonnement na goedkeuring nooit
        // een incasso. Een betaalvorm met hetzelfde soort, aantal termijnen
        // en ritme is dezelfde: die houdt zijn id, alleen bedrag en label
        // veranderen.
        $bestaand = $this->paymentOptions()->get();
        $gebruikt = [];

        foreach (array_values($opties) as $i => $optie) {
            $type = PaymentOptionType::from($optie['type']);
            $termijnen = $type === PaymentOptionType::Termijnen ? (int) ($optie['installments'] ?? 2) : null;
            $ritme = match ($type) {
                PaymentOptionType::Termijnen => $optie['interval'] ?? 'month',
                PaymentOptionType::Abonnement => $optie['interval'] ?? 'monthly',
                default => null,
            };

            $rij = $bestaand->first(fn (PaymentOption $o) => ! in_array($o->id, $gebruikt, true)
                && $o->type === $type
                && $o->installments === $termijnen
                && $o->interval === $ritme) ?? $this->paymentOptions()->make();

            $rij->fill([
                'type' => $type,
                'label' => $optie['label'] ?? null,
                'amount_cents' => (int) $optie['amount_cents'],
                'installments' => $termijnen,
                'interval' => $ritme,
                'is_default' => $i === 0,
                'sort' => $i,
            ])->forceFill(['school_id' => $this->school_id, 'product_id' => $this->id])->save();

            $gebruikt[] = $rij->id;
        }

        // Wat weg is: wissen als niemand ervoor koos, anders archiveren.
        foreach ($bestaand->reject(fn (PaymentOption $o) => in_array($o->id, $gebruikt, true)) as $weg) {
            $gekozen = Enrollment::where('payment_option_id', $weg->id)->exists()
                || Subscription::where('payment_option_id', $weg->id)->exists();

            $gekozen
                ? $weg->forceFill(['archived_at' => now(), 'is_default' => false])->save()
                : $weg->delete();
        }

        $standaard = $opties[0] ?? null;

        if ($standaard !== null) {
            $abonnement = PaymentOptionType::from($standaard['type']) === PaymentOptionType::Abonnement;

            $this->forceFill([
                'billing_type' => $abonnement ? BillingType::Maandelijks : BillingType::Eenmalig,
                'amount_cents' => (int) $standaard['amount_cents'],
                'interval' => $abonnement ? ($standaard['interval'] ?? 'monthly') : null,
            ])->save();
        }
    }

    /** Past deze leeftijd bij dit aanbod? Zonder grenzen mag iedereen mee. */
    public function fitsAge(?int $age): bool
    {
        if ($age === null) {
            return true;
        }

        return ($this->min_age === null || $age >= $this->min_age)
            && ($this->max_age === null || $age <= $this->max_age);
    }

    public function trainers(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivotValue('school_id', $this->pivotSchoolId())
            ->withTimestamps();
    }

    public function participations(): HasMany
    {
        return $this->hasMany(Participation::class);
    }

    /** De beschikbare momenten, bij een privétraining. */
    public function slots(): HasMany
    {
        return $this->hasMany(Slot::class);
    }

    /**
     * De groep die bij dit aanbod hoort.
     *
     * Hier zit de knoop met de rest van de app: de trainingen van een blok
     * hangen onder deze groep, en daardoor blijven aanwezigheid, rapporten en
     * de agenda werken zoals ze altijd al deden.
     */
    public function group(): HasOne
    {
        return $this->hasOne(Group::class);
    }

    /**
     * Het bedrag exclusief btw, in centen.
     *
     * De prijs die een school invult is wat de ouder betaalt, dus inclusief.
     * Voor een omzetoverzicht wil je het bedrag eronder zien; dat rekenen we
     * hier uit en niet in een view, want dan staat het op één plek.
     */
    public function amountExclVatCents(): int
    {
        return (int) round($this->amount_cents / (1 + $this->vat_rate / 100));
    }

    public function vatCents(): int
    {
        return $this->amount_cents - $this->amountExclVatCents();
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
}
