<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\PlatformLog;
use App\Models\School;
use App\Models\User;
use App\Notifications\BeveiligingGewijzigd;
use App\Notifications\NieuwEmailadres;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountChangesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->user = User::factory()->for(School::factory())->create(['email' => 'oud@voorbeeld.nl']);
        $this->user->assignRole(Role::Eigenaar->value);
    }

    private function vraagAan(string $email = 'nieuw@voorbeeld.nl'): string
    {
        $this->actingAs($this->user)->patch('/settings/profile', [
            'name' => $this->user->name, 'email' => $email, 'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        $link = null;
        Notification::assertSentOnDemand(NieuwEmailadres::class, function ($melding, $kanalen, $aan) use (&$link, $email) {
            $link = $melding->url;

            return $aan->routes['mail'] === $email;
        });

        return $link;
    }

    public function test_een_ander_adres_vraagt_om_je_wachtwoord_en_je_naam_niet(): void
    {
        $this->actingAs($this->user)->patch('/settings/profile', ['name' => 'Anders', 'email' => 'oud@voorbeeld.nl'])->assertSessionHasNoErrors();
        $this->assertSame('Anders', $this->user->refresh()->name);

        foreach ([[], ['current_password' => 'fout']] as $extra) {
            $this->patch('/settings/profile', ['name' => 'Anders', 'email' => 'nieuw@voorbeeld.nl', ...$extra])
                ->assertSessionHasErrors('current_password');
        }

        $this->assertNull($this->user->refresh()->pending_email);
    }

    public function test_het_nieuwe_adres_geldt_pas_na_de_link(): void
    {
        $link = $this->vraagAan();

        $this->assertSame('oud@voorbeeld.nl', $this->user->refresh()->email);
        Notification::assertSentOnDemand(BeveiligingGewijzigd::class, fn ($m, $k, $aan) => $aan->routes['mail'] === 'oud@voorbeeld.nl');

        $this->get($link)->assertRedirect('/settings/profile')->assertSessionHas('status');
        $this->user->refresh();
        $this->assertSame('nieuw@voorbeeld.nl', $this->user->email);
        $this->assertNull($this->user->pending_email);

        // Nog eens klikken doet niets.
        $this->get($link)->assertSessionHas('error');
    }

    public function test_de_link_werkt_alleen_voor_het_eigen_account_en_onveranderd(): void
    {
        $link = $this->vraagAan();
        $ander = User::factory()->for($this->user->school)->create();

        $this->actingAs($ander)->get($link)->assertSessionHas('error');
        $this->actingAs($this->user)->get($link.'x')->assertForbidden();
        $this->post('/logout');
        $this->get($link)->assertRedirect('/login');

        $this->assertSame('oud@voorbeeld.nl', $this->user->refresh()->email);
    }

    public function test_een_adres_dat_intussen_bezet_is_gaat_niet_door(): void
    {
        $link = $this->vraagAan();
        User::factory()->for($this->user->school)->create(['email' => 'nieuw@voorbeeld.nl']);

        $this->get($link)->assertSessionHas('error');
        $this->assertSame('oud@voorbeeld.nl', $this->user->refresh()->email);
    }

    public function test_afzien_en_een_nieuw_wachtwoord_laten_de_wissel_vervallen(): void
    {
        $link = $this->vraagAan();
        $this->delete('/settings/e-mail')->assertSessionHas('status');
        $this->get($link)->assertSessionHas('error');

        $link = $this->vraagAan();
        $this->put('/settings/password', ['current_password' => 'password', 'password' => 'Nieuw-wachtwoord-1', 'password_confirmation' => 'Nieuw-wachtwoord-1'])
            ->assertSessionHasNoErrors();
        $this->get($link)->assertSessionHas('error');
        $this->assertSame('oud@voorbeeld.nl', $this->user->refresh()->email);
    }

    public function test_een_nieuw_wachtwoord_logt_andere_apparaten_uit(): void
    {
        $this->actingAs($this->user)->get('/settings/profile')->assertOk();
        $oudeSessie = session()->all();

        $this->put('/settings/password', ['current_password' => 'password', 'password' => 'Nieuw-wachtwoord-1', 'password_confirmation' => 'Nieuw-wachtwoord-1'])
            ->assertSessionHasNoErrors();

        // Dit apparaat blijft binnen.
        $this->get('/settings/profile')->assertOk();
        Notification::assertSentOnDemand(BeveiligingGewijzigd::class, fn ($m) => $m->soort === BeveiligingGewijzigd::WACHTWOORD);
        $this->assertTrue(PlatformLog::where('action', 'account.password')->exists());

        // Het andere apparaat, met de sessie van vóór de wissel, niet.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withSession($oudeSessie)->get('/settings/profile')->assertRedirect('/login');
    }

    public function test_overal_anders_uitloggen_vraagt_om_je_wachtwoord(): void
    {
        $this->actingAs($this->user)->get('/settings/profile');
        $oudeSessie = session()->all();

        $this->post('/settings/apparaten', ['sessions_password' => 'fout'])->assertSessionHasErrors('sessions_password');
        $this->post('/settings/apparaten', ['sessions_password' => 'password'])->assertSessionHasNoErrors();
        $this->get('/settings/profile')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withSession($oudeSessie)->get('/settings/profile')->assertRedirect('/login');
    }

    public function test_meekijken_verandert_niets_aan_het_account(): void
    {
        $beheerder = User::factory()->create(['school_id' => null]);
        $beheerder->assignRole(Role::Platformbeheerder->value);
        $wachtwoord = $this->user->password;

        // Beheerder en gebruiker hebben een ander wachtwoord; de wissel houdt stand.
        $beheerder->forceFill(['password' => bcrypt('Iets-heel-anders-1')])->save();
        $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($beheerder)->post("/beheer/gebruikers/{$this->user->id}/bekijken")->assertRedirect();
        $this->get('/settings/profile')->assertOk();

        $this->put('/settings/password', ['current_password' => 'password', 'password' => 'Nieuw-wachtwoord-1', 'password_confirmation' => 'Nieuw-wachtwoord-1'])->assertSessionHas('error');
        $this->patch('/settings/profile', ['name' => 'X', 'email' => 'x@voorbeeld.nl', 'current_password' => 'password'])->assertSessionHas('error');
        $this->delete('/settings/profile', ['password' => 'password'])->assertSessionHas('error');
        $this->post('/settings/apparaten', ['sessions_password' => 'password'])->assertSessionHas('error');
        $this->get('/settings/tweestaps')->assertRedirect('/settings/profile');
        $this->post('/user/two-factor-authentication')->assertRedirect('/settings/profile');

        $this->user->refresh();
        $this->assertSame($wachtwoord, $this->user->password);
        $this->assertNull($this->user->pending_email);

        // Een download komt op naam van de beheerder in het logboek.
        $this->get('/exports/players?format=csv')->assertOk();
        $regel = PlatformLog::where('action', 'export.downloaded')->firstOrFail();
        $this->assertSame($beheerder->id, $regel->admin_id);
        $this->assertSame($this->user->email, $regel->details['namens']);

        $this->post('/stop-bekijken')->assertRedirect();
        $this->get('/beheer')->assertOk();
    }

    public function test_wachtwoord_vergeten_verraadt_niet_wie_een_account_heeft(): void
    {
        $bekend = $this->post('/forgot-password', ['email' => 'oud@voorbeeld.nl']);
        $onbekend = $this->post('/forgot-password', ['email' => 'niemand@voorbeeld.nl']);

        $bekend->assertSessionHasNoErrors()->assertSessionHas('status', trans('passwords.sent'));
        $onbekend->assertSessionHasNoErrors()->assertSessionHas('status', trans('passwords.sent'));

        foreach (['oud@voorbeeld.nl', 'niemand@voorbeeld.nl'] as $email) {
            $this->post('/reset-password', ['token' => 'fout', 'email' => $email, 'password' => 'Nieuw-wachtwoord-1', 'password_confirmation' => 'Nieuw-wachtwoord-1'])
                ->assertSessionHasErrors(['email' => trans('passwords.token')]);
        }
    }

    public function test_een_hersteld_wachtwoord_geeft_een_mail(): void
    {
        $this->post('/reset-password', [
            'token' => Password::createToken($this->user), 'email' => $this->user->email,
            'password' => 'Nieuw-wachtwoord-1', 'password_confirmation' => 'Nieuw-wachtwoord-1',
        ])->assertSessionHasNoErrors();

        Notification::assertSentOnDemand(BeveiligingGewijzigd::class);
    }
}
