<?php

namespace Tests\Feature\Onboarding;

use App\Actions\Onboarding\SeedDemoData;
use App\Enums\Package;
use App\Enums\Role;
use App\Models\Player;
use App\Models\School;
use App\Models\User;
use App\Support\Onboarding\OnboardingState;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Een school met alleen de basis, zonder de uitbreiding Spelerskaarten.
 *
 * Het hart van PlayerPath is de administratie: rooster, aanwezigheid,
 * inschrijven en betalen. De spelerskaart (rapporten, kaart, voortgang) is
 * een uitbreiding. Een school zonder die uitbreiding hoort bij het opstarten
 * nergens naar een kaart of rapport gestuurd te worden: die schermen bestaan
 * voor haar niet.
 */
class BasisSchoolOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected User $eigenaar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->school = School::factory()->create([
            'package' => Package::Basis->value,
            'features' => Package::Basis->featureMap(),
        ]);
        $this->eigenaar = User::factory()->for($this->school)->create();
        $this->eigenaar->assignRole(Role::Eigenaar->value);
        app(SeedDemoData::class)->handle($this->school, $this->eigenaar);
    }

    public function test_de_startlijst_draait_om_het_aanbod_en_heeft_geen_rapportstap(): void
    {
        OnboardingState::mark($this->school, 'tour_seen_at');

        $this->actingAs($this->eigenaar->fresh())
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('checklist.steps', function ($stappen) {
                $stappen = collect($stappen);

                $this->assertSame(
                    ['school', 'location', 'group', 'player', 'training', 'product', 'guardian'],
                    $stappen->pluck('key')->all(),
                );

                // Eén gemarkeerde stap: het aanbod online.
                $this->assertSame(['product'], $stappen->where('highlight', true)->pluck('key')->values()->all());

                foreach ($stappen as $stap) {
                    $this->assertStringNotContainsStringIgnoringCase('kaart', $stap['title'].$stap['body'], $stap['key']);
                    $this->assertStringNotContainsStringIgnoringCase('rapport', $stap['title'].$stap['body'], $stap['key']);
                    $this->get($stap['href'])->assertOk();
                }

                return true;
            }));
    }

    public function test_met_spelerskaarten_staat_het_eerste_rapport_achteraan_en_niet_gemarkeerd(): void
    {
        $this->school->update(['features' => Package::Basis->featureMap(['spelerskaarten' => 1])]);
        OnboardingState::mark($this->school, 'tour_seen_at');

        $this->actingAs($this->eigenaar->fresh())
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('checklist.steps', function ($stappen) {
                    $stappen = collect($stappen);

                    $this->assertSame('report', $stappen->last()['key']);
                    $this->assertEmpty($stappen->last()['highlight'] ?? null);
                    $this->assertSame(['product'], $stappen->where('highlight', true)->pluck('key')->values()->all());

                    return true;
                })
            );
    }

    public function test_de_kaartkeuze_bestaat_niet_zonder_spelerskaarten(): void
    {
        $this->actingAs($this->eigenaar)->get('/onboarding/spelerskaart')->assertNotFound();
    }

    /**
     * Een ouder gaat na het activeren normaal eerst langs de foto voor de
     * kaart. Zonder kaart is dat een omweg: meteen naar het dashboard.
     */
    public function test_een_ouder_slaat_de_foto_voor_de_kaart_over(): void
    {
        app(Tenancy::class)->set($this->school);
        $kind = Player::query()->demo()->firstOrFail();

        $ouder = User::factory()->for($this->school)->create();
        $ouder->assignRole(Role::Ouder->value);
        $ouder->children()->attach($kind->id, ['school_id' => $this->school->id]);

        $this->actingAs($ouder)->get('/welkom/foto')->assertRedirect('/dashboard');
    }

    /**
     * Een speler met een eigen inlog krijgt normaal zijn kaart als startscherm.
     * Zonder de uitbreiding is er geen kaart; dan het praktische scherm.
     */
    public function test_een_speler_krijgt_zijn_trainingen_in_plaats_van_een_kaart(): void
    {
        app(Tenancy::class)->set($this->school);
        $speler = Player::query()->demo()->firstOrFail();

        $account = User::factory()->for($this->school)->create();
        $account->assignRole(Role::Speler->value);
        $speler->forceFill(['user_id' => $account->id])->save();

        $this->actingAs($account)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('view', 'gezin'));
    }

    /**
     * De standaardindeling is ontworpen met alles aan. Zonder de tegels van de
     * spelerskaart sluit de rest aan: geen lege vakken op het dashboard.
     */
    public function test_het_dashboard_heeft_geen_gaten_waar_de_kaarttegels_stonden(): void
    {
        $this->actingAs($this->eigenaar)
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('layout', function ($indeling) {
                $indeling = collect($indeling);

                $this->assertSame(
                    ['kpi_players', 'kpi_revenue', 'finance', 'trainings', 'birthdays'],
                    $indeling->pluck('key')->all(),
                );

                foreach ($indeling->groupBy('y') as $y => $rij) {
                    $this->assertSame(12, $rij->sum('size'), "rij op hoogte {$y} vult de breedte niet");
                    $this->assertSame(0, $rij->first()['x']);
                }

                return true;
            }));
    }
}
