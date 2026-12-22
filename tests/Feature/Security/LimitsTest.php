<?php

namespace Tests\Feature\Security;

use App\Models\School;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class LimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Notification::fake();
    }

    public function test_je_wachtwoord_raden_houdt_op_over_alle_schermen_samen(): void
    {
        $user = User::factory()->for(School::factory())->create();
        $this->actingAs($user);

        for ($i = 0; $i < 3; $i++) {
            $this->post('/settings/apparaten', ['sessions_password' => 'fout']);
        }
        for ($i = 0; $i < 2; $i++) {
            $this->post('/user/confirm-password', ['password' => 'fout']);
        }

        // Ook het goede wachtwoord wordt nu niet meer bekeken.
        $this->put('/settings/password', ['current_password' => 'password', 'password' => 'Nieuw-wachtwoord-1', 'password_confirmation' => 'Nieuw-wachtwoord-1'])
            ->assertSessionHasErrors('current_password');

        // Je naam wijzigen vraagt geen wachtwoord en blijft dus gewoon werken.
        $this->patch('/settings/profile', ['name' => 'Anders', 'email' => $user->email])->assertSessionHasNoErrors();
    }

    public function test_herstelmails_zijn_begrensd_per_adres(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password', ['email' => 'anna@voorbeeld.nl'])->assertSessionHasNoErrors();
        }

        $this->post('/forgot-password', ['email' => 'Anna@voorbeeld.nl'])->assertSessionHasErrors('email');
        $this->post('/forgot-password', ['email' => 'bert@voorbeeld.nl'])->assertSessionHasNoErrors();
    }

    public function test_inloggen_is_ook_begrensd_over_alle_accounts_samen(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/login', ['email' => "iemand{$i}@voorbeeld.nl", 'password' => 'fout'])->assertStatus(422);
        }

        $this->postJson('/login', ['email' => 'nogiemand@voorbeeld.nl', 'password' => 'fout'])->assertStatus(429);
    }

    public function test_elke_route_telt_zijn_eigen_limiet(): void
    {
        Route::middleware(['web', 'throttle:3,1'])->get('/_ruim', fn () => 'ok')->name('_ruim');
        Route::middleware(['web', 'throttle:1,1'])->get('/_krap', fn () => 'ok')->name('_krap');
        $this->actingAs(User::factory()->for(School::factory())->create());

        $this->get('/_ruim')->assertOk();
        $this->get('/_ruim')->assertOk();
        $this->get('/_krap')->assertOk();
        $this->get('/_krap')->assertStatus(429);
        $this->get('/_ruim')->assertOk();
    }

    public function test_de_eisen_aan_een_wachtwoord(): void
    {
        $goed = fn (string $w) => Validator::make(['password' => $w], ['password' => AppServiceProvider::passwordRule()])->passes();

        $this->assertTrue($goed('keepers2026'));
        $this->assertFalse($goed('keeper26'));
        $this->assertFalse($goed('keepersschool'));
        $this->assertFalse($goed('1234567890'));
    }
}
