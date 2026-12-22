<?php

namespace Tests\Feature\Security;

use App\Models\PlatformLog;
use App\Models\School;
use App\Models\User;
use App\Notifications\BeveiligingGewijzigd;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->user = User::factory()->for(School::factory())->create();
    }

    private function bevestigd(): static
    {
        return $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function zetAan(): string
    {
        $this->bevestigd()->post('/settings/tweestaps')->assertRedirect('/settings/tweestaps');
        $sleutel = decrypt($this->user->refresh()->two_factor_secret);

        $this->bevestigd()
            ->post('/settings/tweestaps/bevestigen', ['code' => app(Google2FA::class)->getCurrentOtp($sleutel)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $this->assertTrue($this->user->refresh()->hasEnabledTwoFactorAuthentication());

        return $sleutel;
    }

    public function test_het_scherm_vraagt_eerst_om_je_wachtwoord(): void
    {
        $this->actingAs($this->user)->get('/settings/tweestaps')->assertRedirect('/user/confirm-password');
        $this->actingAs($this->user)->delete('/settings/tweestaps')->assertRedirect('/user/confirm-password');
    }

    public function test_hij_geldt_pas_na_een_goede_code(): void
    {
        $this->bevestigd()->post('/settings/tweestaps');
        $this->bevestigd()->post('/settings/tweestaps/bevestigen', ['code' => '000000'])->assertSessionHasErrors('code');

        $this->assertFalse($this->user->refresh()->hasEnabledTwoFactorAuthentication());

        // Afbreken is geen "uitgezet": daar hoort geen mail bij.
        $this->bevestigd()->delete('/settings/tweestaps');
        Notification::assertNothingSent();
    }

    public function test_inloggen_vraagt_daarna_om_de_code(): void
    {
        $this->zetAan();
        Notification::assertSentOnDemand(BeveiligingGewijzigd::class, fn ($m) => $m->soort === BeveiligingGewijzigd::TWEESTAPS_AAN);
        $this->post('/logout');

        $this->post('/login', ['email' => $this->user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->get('/two-factor-challenge')->assertOk();

        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->assertGuest();

        $code = $this->user->refresh()->recoveryCodes()[0];
        $this->post('/two-factor-challenge', ['recovery_code' => $code])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($this->user);

        // Een herstelcode werkt één keer.
        $this->assertNotContains($code, $this->user->refresh()->recoveryCodes());
    }

    public function test_de_geheimen_gaan_nooit_mee_in_een_pagina(): void
    {
        $this->zetAan();

        $this->bevestigd()->get('/settings/tweestaps')
            ->assertInertia(fn ($page) => $page
                ->where('enabled', true)
                ->where('setup', null)
                ->has('recoveryCodes', 8)
                ->missing('auth.user.two_factor_secret')
                ->missing('auth.user.two_factor_recovery_codes'));
    }

    public function test_uitzetten_geeft_een_mail_en_een_regel_in_het_logboek(): void
    {
        $this->zetAan();
        $this->bevestigd()->delete('/settings/tweestaps')->assertRedirect('/settings/password');

        $this->assertFalse($this->user->refresh()->hasEnabledTwoFactorAuthentication());
        Notification::assertSentOnDemand(BeveiligingGewijzigd::class, fn ($m) => $m->soort === BeveiligingGewijzigd::TWEESTAPS_UIT);
        $this->assertTrue(PlatformLog::where('action', 'account.2fa_off')->exists());
    }

    public function test_het_commando_helpt_wie_zijn_telefoon_kwijt_is(): void
    {
        $this->zetAan();

        $this->artisan('playerpath:2fa-uit', ['email' => $this->user->email])->assertSuccessful();
        $this->assertFalse($this->user->refresh()->hasEnabledTwoFactorAuthentication());
        $this->artisan('playerpath:2fa-uit', ['email' => $this->user->email])->assertFailed();
    }
}
