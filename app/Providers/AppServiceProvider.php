<?php

namespace App\Providers;

use App\Policies\PlatformPolicy;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\SchoolGateway;
use App\Support\Tenancy\Tenancy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Eén instantie per request: de actieve school.
        $this->app->singleton(Tenancy::class);

        // De betaalprovider: per school haar eigen rekening. Zonder koppeling
        // zeggen de schermen dat eerlijk en wordt er nooit een betaling gestart.
        $this->app->singleton(PaymentGateway::class, SchoolGateway::class);
    }

    /**
     * De eisen aan een wachtwoord, voor iedereen dezelfde.
     *
     * Lengte telt het zwaarst; verplichte leestekens leveren vooral "Welkom01!"
     * op. Op productie kijken we ook of het in een bekend datalek voorkomt (er
     * gaat alleen een stukje van de hash naar buiten, nooit het wachtwoord).
     */
    public static function passwordRule(): Password
    {
        $regel = Password::min(10)->letters()->numbers();

        return app()->isProduction() ? $regel->uncompromised() : $regel;
    }

    public function boot(): void
    {
        // Het openbare inschrijfformulier: tien per minuut per adres, zoals
        // het was, en daarnaast vijf per uur per e-mailadres. Het formulier
        // stuurt een mail naar het adres dat iemand invult; zonder die tweede
        // grens kon je vanaf wisselende adressen iemands mailbox volzetten
        // met mails 'van de school'.
        RateLimiter::for('enroll-store', fn (Request $request) => [
            Limit::perMinute(10)->by('enroll-store|'.$request->ip()),
            Limit::perHour(5)->by('enroll-store|mail|'.Str::lower((string) $request->input('guardian_email'))),
        ]);

        // In de testsuite de standaard van Laravel; PasswordPolicyTest toetst
        // de echte regel.
        Password::defaults(fn () => app()->runningUnitTests() ? null : self::passwordRule());

        // Een naam of omschrijving met blokhaken erin wordt in een mail geen
        // klikbare link. Die teksten komen deels uit openbare formulieren.
        Markdown::withSecuredEncoding();

        // Platformbeheer hangt niet aan een model, dus het gaat via gates in
        // plaats van een modelpolicy. Ze staan hier zodat de rolcontrole ook
        // buiten de middleware nog een keer plaatsvindt: twee sloten op
        // dezelfde deur, net als bij de andere policies.
        Gate::define('platform.access', [PlatformPolicy::class, 'access']);
        Gate::define('platform.manageSchools', [PlatformPolicy::class, 'manageSchools']);

        // De school komt altijd uit het ingelogde account. Dit is de terugval
        // voor het moment waarop route model binding draait: dat gebeurt in de
        // web-middlewaregroep nog vóór SetCurrentSchool, en zonder deze regel
        // zou elke URL met een {player} of {group} een 404 geven.
        // SetCurrentSchool blijft de plek waar geweigerd wordt.
        $this->app->make(Tenancy::class)->resolveUsing(
            fn () => auth()->user()?->school
        );
    }
}
