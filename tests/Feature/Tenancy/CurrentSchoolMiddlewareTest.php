<?php

namespace Tests\Feature\Tenancy;

use App\Enums\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrentSchoolMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_de_actieve_school_komt_uit_het_ingelogde_account(): void
    {
        $school = School::factory()->create();
        $user = User::factory()->for($school)->create();
        $user->assignRole(Role::Eigenaar->value);

        $this->actingAs($user)->get('/dashboard')->assertOk();

        $this->assertSame($school->id, app(Tenancy::class)->id());
    }

    public function test_een_gebruiker_zonder_school_wordt_geweigerd(): void
    {
        $user = User::factory()->create(['school_id' => null]);

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->actingAs($user)->getJson('/dashboard')->assertForbidden();
    }

    public function test_een_inactieve_school_wordt_geweigerd(): void
    {
        $school = School::factory()->inactive()->create();
        $user = User::factory()->for($school)->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    /**
     * Een gedeactiveerd account kwam met een kale 403 op elke pagina, ook op
     * uitloggen. Een gedeactiveerde platformbeheerder kwam er zelfs gewoon in.
     */
    public function test_een_gedeactiveerde_beheerder_komt_er_ook_niet_meer_in(): void
    {
        $this->seed(RoleSeeder::class);
        $beheerder = User::factory()->create(['school_id' => null, 'deactivated_at' => now()]);
        $beheerder->assignRole(Role::Platformbeheerder->value);

        $this->actingAs($beheerder)->get('/beheer')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_een_gedeactiveerd_account_krijgt_geen_mail(): void
    {
        $user = User::factory()->create(['deactivated_at' => now()]);

        $this->assertFalse($user->wantsEmail('announcements'));
    }
}
