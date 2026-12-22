<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\School;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Wat elke pagina over de ingelogde gebruiker meestuurt.
 *
 * Dat was het hele model, met elke relatie die onderweg geladen werd. Zo kreeg
 * elke ouder het volledige schoolrecord in de paginabron: de interne notities
 * van het platformbeheer, de contactpersoon, het pakket en alle instellingen.
 */
class SharedPropsTest extends TestCase
{
    use RefreshDatabase;

    public function test_een_ouder_krijgt_alleen_zijn_eigen_basisgegevens(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create([
            'notes' => 'Intern: betaalt altijd te laat.',
            'contact_phone' => '0612345678',
        ]);
        $ouder = User::factory()->for($school)->create();
        $ouder->assignRole(Role::Ouder->value);

        $this->actingAs($ouder)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('auth.user.id', $ouder->id)
                ->where('auth.user.name', $ouder->name)
                ->missing('auth.user.school')
                ->missing('auth.user.school_id')
                ->missing('auth.user.roles')
                ->missing('auth.user.notification_preferences')
            );

        $this->assertStringNotContainsString('betaalt altijd te laat', $this->actingAs($ouder)->get('/dashboard')->getContent());
    }

    /** De routes in elke pagina: geen plattegrond van het beheer voor wie niet inlogt. */
    public function test_het_inlogscherm_noemt_de_beheerroutes_niet(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('"login"', $html);
        $this->assertStringNotContainsString('platform.', $html);
        $this->assertStringNotContainsString('impersonate', $html);
    }
}
