<?php

namespace App\Models;

use App\Actions\Players\EnsurePlayerAccount;
use App\Enums\Role as RoleEnum;
use App\Notifications\Auth\QueuedResetPassword;
use App\Support\Tenancy\Tenancy;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * Let op: User gebruikt bewust NIET de BelongsToSchool-trait.
 *
 * Inloggen moet een gebruiker op e-mailadres kunnen vinden vóórdat er een
 * school bekend is; een global scope zou dat blokkeren. In plaats daarvan:
 * - de middleware SetCurrentSchool leidt de actieve school af uit de ingelogde
 *   gebruiker, dus de tenant komt nooit uit de URL;
 * - query gebruikers altijd via $school->users() of ->ofCurrentSchool();
 * - UserPolicy weigert alles buiten de eigen school.
 *
 * Zie CLAUDE.md 3.1.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, TwoFactorAuthenticatable;

    protected $fillable = [
        'school_id',
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // De ingelogde gebruiker gaat als gedeelde prop naar elke pagina.
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * De foto gaat mee zodra een gebruiker ergens in beeld komt.
     *
     * Nodig omdat de ingelogde gebruiker als gedeelde prop naar elke pagina
     * gaat; zonder appends zou de balk bovenin nooit een foto zien.
     */
    protected $appends = ['photo_url'];

    /**
     * Heeft deze gebruiker het aandacht-blok weggeklikt, en stond er toen
     * hetzelfde in als nu?
     */
    public function heeftAandachtWeggeklikt(?string $vingerafdruk): bool
    {
        return $vingerafdruk !== null && $this->attention_dismissed === $vingerafdruk;
    }

    /** Zie Player::getPhotoUrlAttribute(): ook hier gaat de foto via ProfilePhoto. */
    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path === null ? null : Storage::url($this->photo_path);
    }

    protected static function booted(): void
    {
        // De foto gaat mee. Anders bleef iemands foto op de schijf
        // (en via zijn adres op te vragen) nadat de rest al weg was.
        static::deleted(function (User $model) {
            if ($model->photo_path !== null) {
                Storage::disk('public')->delete($model->photo_path);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'notification_preferences' => 'array',
            // Niet in $fillable: de indeling gaat alleen via de
            // dashboardcontroller, want daar staat de controle op wat je mag zien.
            'dashboard_layout' => 'array',
            'deactivated_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'password' => 'hashed',
            // Vroeg iets aan zonder account; nog nooit een wachtwoord gekozen.
            'is_guest' => 'boolean',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** De rapporten die deze gebruiker als trainer heeft geschreven. */
    public function reports(): HasMany
    {
        return $this->hasMany(Report::class, 'trainer_id');
    }

    /** De trainingen waar deze trainer bij staat. */
    public function trainings(): BelongsToMany
    {
        return $this->belongsToMany(Training::class)
            ->withPivotValue('school_id', $this->school_id ?? app(Tenancy::class)->id() ?? 0)
            ->withTimestamps();
    }

    /** Wat deze ouder heeft afgerekend of nog moet afrekenen. */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** De incassomachtigingen van deze ouder; alleen kenmerken, nooit een IBAN. */
    public function mandates(): HasMany
    {
        return $this->hasMany(Mandate::class);
    }

    /** De toestemmingen die deze ouder gaf, met de versie van toen. */
    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    /** Het spelersprofiel van deze gebruiker, als hij zelf speler is. */
    public function player(): HasOne
    {
        return $this->hasOne(Player::class);
    }

    /** De kinderen van deze gebruiker, als hij ouder is. */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'guardian_player')
            ->withPivotValue('school_id', $this->school_id ?? app(Tenancy::class)->id() ?? 0)
            ->withPivot('relationship')
            ->withTimestamps();
    }

    /** Beperk een gebruikersquery tot de actieve school. */
    public function scopeOfCurrentSchool(Builder $query): Builder
    {
        $schoolId = app(Tenancy::class)->id();

        return $schoolId === null
            ? $query->whereRaw('1 = 0')
            : $query->where('school_id', $schoolId);
    }

    /**
     * Beheert dit account het platform in plaats van één school?
     *
     * Zo'n account heeft bewust geen school_id: het hoort nergens bij en kan
     * daardoor ook nooit per ongeluk als gewone gebruiker data van één school
     * meekrijgen.
     */
    /**
     * Mag dit account nog inloggen?
     *
     * Deactiveren en niet verwijderen: aan een trainer hangen rapporten en aan
     * een ouder de koppeling met zijn kind. Die historie hoort te blijven staan.
     */
    public function isActief(): bool
    {
        return $this->deactivated_at === null;
    }

    public function isPlatformbeheerder(): bool
    {
        return $this->hasRole(RoleEnum::Platformbeheerder->value);
    }

    public function isEigenaar(): bool
    {
        return $this->hasRole(RoleEnum::Eigenaar->value);
    }

    public function isTrainer(): bool
    {
        return $this->hasRole(RoleEnum::Trainer->value);
    }

    public function isOuder(): bool
    {
        return $this->hasRole(RoleEnum::Ouder->value);
    }

    public function isSpeler(): bool
    {
        return $this->hasRole(RoleEnum::Speler->value);
    }

    /**
     * Een account dat ontstond via de kind-link (EnsurePlayerAccount): geen
     * echt e-mailadres, geen wachtwoord dat iemand kent. Herkend aan het
     * adres, want dat is precies wat zo'n account anders maakt.
     */
    public function isKindAccount(): bool
    {
        return str_ends_with((string) $this->email, '@'.EnsurePlayerAccount::DOMEIN);
    }

    /**
     * De spelers die deze gebruiker als "van hemzelf" mag beschouwen.
     *
     * Voor een ouder zijn dat zijn kinderen, voor een speler zijn eigen
     * profiel. Eigenaar en trainer hebben dit niet nodig: die zien de hele
     * school. Gebruikt om trainingen en aanwezigheid te filteren.
     *
     * @return list<int>
     */
    public function visiblePlayerIds(): array
    {
        if ($this->isOuder()) {
            return $this->children()->pluck('players.id')->all();
        }

        if ($this->isSpeler()) {
            return $this->player()->pluck('id')->all();
        }

        return [];
    }

    /** Hoort deze gebruiker bij dezelfde school als het gegeven model? */
    public function belongsToSameSchool(mixed $model): bool
    {
        return $this->school_id !== null
            && $model->school_id !== null
            && $this->school_id === $model->school_id;
    }

    /**
     * De soorten mail die een gebruiker kan uitzetten.
     *
     * In-app meldingen staan er bewust niet bij: die zijn niet uit te zetten.
     * Zou dat wel kunnen, dan mist iemand een afgelasting en heeft de school
     * geen enkele manier meer om hem te bereiken.
     *
     * @return array<string, string>
     */
    public static function notificationKinds(): array
    {
        return [
            'rapport' => 'Een nieuw rapport',
            'doel' => 'Een doel dat gehaald is',
            'mededeling' => 'Mededelingen van de school',
            'verjaardag' => 'Een felicitatie op mijn verjaardag',
            'samenvatting' => 'De maandelijkse samenvatting van de voortgang',
            'betaling' => 'Betalingen en herinneringen',
        ];
    }

    /**
     * Wil deze gebruiker dit soort bericht ook per mail?
     *
     * Onbekend of leeg betekent ja: een bestaande gebruiker mag niet stilletjes
     * zijn meldingen kwijtraken doordat er een voorkeur bijkomt.
     */
    /** Zie QueuedResetPassword: niet aan de responstijd laten zien of het adres bestaat. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new QueuedResetPassword($token));
    }

    public function wantsEmail(string $kind): bool
    {
        // Gedeactiveerd: geen mail meer, ook geen maandoverzicht met het adres
        // van de training erin.
        if (! $this->isActief()) {
            return false;
        }

        // De hoofdschakelaar: een kind-account (zie EnsurePlayerAccount) heeft
        // geen mailbox, dus daar gaat nooit iets heen, wat de soort ook is.
        if (($this->notification_preferences['mail'] ?? true) === false) {
            return false;
        }

        return (bool) ($this->notification_preferences[$kind] ?? true);
    }
}
