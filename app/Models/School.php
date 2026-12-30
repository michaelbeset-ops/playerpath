<?php

namespace App\Models;

use Database\Factories\SchoolFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * De tenant. Dit model heeft zelf géén school-scope: het ís de school.
 * Wie welke school mag zien regelt SchoolPolicy.
 */
class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory;

    /**
     * Interne notities en contactgegevens van de klant: nooit vanzelf mee in een
     * array of JSON. Wie ze nodig heeft (platformbeheer) vraagt ze los op.
     *
     * @var list<string>
     */
    protected $hidden = ['notes', 'contact_name', 'contact_email', 'contact_phone', 'payment_key'];

    protected $fillable = [
        'name',
        'slug',
        'is_active',
        'logo_path',
        'brand_color',
        'contact_name',
        'contact_email',
        'contact_phone',
        'notes',
        'features',
        'package',
        'addons',
        'birthday_greeting',
        'birthday_message',
        'rating_settings',
        'enrollment_settings',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'features' => 'array',
            'addons' => 'array',
            'birthday_greeting' => 'boolean',
            'rating_settings' => 'array',
            'enrollment_settings' => 'array',
            // Niet in $fillable: de onboarding-stand gaat alleen via
            // OnboardingState, want daar staat wat de sleutels betekenen.
            'onboarding' => 'array',
            // Ook niet in $fillable: alleen via ConnectPaymentAccount.
            'payment_key' => 'encrypted',
            'payment_live' => 'boolean',
            'payment_connected_at' => 'datetime',
            'uses_platform_payments' => 'boolean',
        ];
    }

    /**
     * Oude inschrijfadressen bijhouden, waar de slug ook gewijzigd wordt.
     *
     * Een gewijzigde slug laat het oude adres doorsturen; een slug die (weer)
     * in gebruik is, is geen oud adres meer. Zie SchoolSlugRedirect.
     */
    protected static function booted(): void
    {
        static::saved(function (School $school) {
            // In 'saved' is de oude stand nog niet bijgewerkt: bij aanmaken is
            // er geen oude slug, bij een wijziging staat hij in getOriginal().
            if (! $school->isDirty('slug')) {
                return;
            }

            SchoolSlugRedirect::forget($school->slug);

            $oud = $school->getOriginal('slug');

            if (is_string($oud) && $oud !== '' && $oud !== $school->slug) {
                SchoolSlugRedirect::remember($school, $oud);
            }
        });
    }

    public function slugRedirects(): HasMany
    {
        return $this->hasMany(SchoolSlugRedirect::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function players(): HasMany
    {
        return $this->hasMany(Player::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }
}
