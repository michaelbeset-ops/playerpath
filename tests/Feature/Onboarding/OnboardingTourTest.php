<?php

namespace Tests\Feature\Onboarding;

use App\Actions\Onboarding\SeedDemoData;
use App\Enums\Feature;
use App\Enums\Package;
use App\Enums\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Onboarding\OnboardingTour;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * De rondleiding: stappen die elk zeggen wat je ziet, wat je ermee doet, en
 * wat je zelf kunt proberen. Eerst de administratie; de spelerskaart alleen
 * voor scholen met de uitbreiding Spelerskaarten, en dan achteraan.
 */
class OnboardingTourTest extends TestCase
{
    use RefreshDatabase;

    public function test_elke_stap_heeft_een_titel_een_uitleg_en_een_tip(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create();
        $stappen = app(OnboardingTour::class)->steps($school);

        $this->assertCount(17, $stappen);
        $this->assertSame('welkom', $stappen[0]['key']);
        $this->assertSame('afsluiting', $stappen[16]['key']);

        foreach ($stappen as $stap) {
            $this->assertStringStartsWith('/', $stap['url'], $stap['key']);
            $this->assertNotSame('', trim($stap['title']), $stap['key']);
            $this->assertNotSame('', trim($stap['body']), $stap['key']);
            $this->assertNotSame('', trim((string) $stap['tip']), $stap['key']);
            // Geen vaktaal zonder uitleg: "XP" staat nergens los in de tekst.
            $this->assertStringNotContainsString('XP', $stap['body'].$stap['tip'], $stap['key']);
        }
    }

    public function test_zonder_kalender_wijst_de_agenda_stap_naar_het_rooster(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create();
        $stappen = collect(app(OnboardingTour::class)->steps($school))->keyBy('key');
        $this->assertSame('/calendar', $stappen['agenda']['url']);

        $school->update(['features' => [Feature::Kalender->value => false]]);
        $stappen = collect(app(OnboardingTour::class)->steps($school->fresh()))->keyBy('key');

        $this->assertSame('/trainings', $stappen['agenda']['url']);
        $this->assertCount(17, $stappen);
    }

    public function test_de_stappen_gaan_mee_zolang_de_rondleiding_loopt(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create();
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);

        $this->actingAs($eigenaar)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('onboarding.tour', true)
                ->count('onboarding.tourSteps', 17)
                ->where('onboarding.tourSteps.12.key', 'spelerskaart')
                ->has('onboarding.tourSteps.0.tip')
            );
    }

    /**
     * Twee stappen laten zien hoe een ouder zich inschrijft: de echte
     * inschrijfpagina in een kader, en de trainingen zoals een ouder ze ziet,
     * met een open voorbeeldtraining onder "Inschrijven".
     */
    public function test_de_eigenaar_ziet_hoe_een_ouder_zich_inschrijft(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create(['slug' => 'keepersschool-test']);
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);
        app(SeedDemoData::class)->handle($school, $eigenaar);

        $this->actingAs($eigenaar)
            ->get('/onboarding/aanmeldpagina')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('onboarding/EnrollPreview')
                ->where('url', fn ($url) => str_ends_with($url, '/inschrijven/keepersschool-test'))
            );

        $this->actingAs($eigenaar)
            ->get('/onboarding/ouderweergave/trainingen')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('trainings/Index')
                ->where('preview', true)
                ->where('isParticipant', true)
                ->count('children', 2)
                ->where('enrollable', fn ($lijst) => count($lijst) >= 1)
            );

        $trainer = User::factory()->for($school)->create();
        $trainer->assignRole(Role::Trainer->value);
        $this->actingAs($trainer)->get('/onboarding/aanmeldpagina')->assertForbidden();
    }

    /**
     * In de rondleiding kiest de school zelf haar spelerskaart, en de stappen
     * daarna laten die kaart zien.
     */
    public function test_de_rondleiding_laat_de_school_kiezen_en_volgt_de_keuze(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create();
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);
        app(SeedDemoData::class)->handle($school, $eigenaar);

        $this->actingAs($eigenaar)
            ->get('/onboarding/spelerskaart')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('onboarding/CardChoice')
                ->where('cardMode', null)
                ->where('onboarding.tourSteps.13.title', 'Een rapport invullen')
            );

        $this->actingAs($eigenaar)->post('/instellingen/spelerskaart/variant', ['mode' => 'inzet'])->assertRedirect();

        $this->actingAs($eigenaar)
            ->get('/onboarding/spelerskaart')
            ->assertInertia(fn ($page) => $page
                ->where('cardMode', 'inzet')
                ->where('onboarding.tourSteps.13.title', 'Inzet geven na de training')
                ->where('onboarding.tourSteps.13.url', fn ($url) => str_ends_with($url, '/inzet'))
                ->where('onboarding.tourSteps.14.title', 'De inzetkaart')
            );

        $trainer = User::factory()->for($school)->create();
        $trainer->assignRole(Role::Trainer->value);
        $this->actingAs($trainer)->get('/onboarding/spelerskaart')->assertForbidden();
    }

    /**
     * Een school met alleen de basis: geen stap naar een kaart, een rapport of
     * de kaartkeuze. Die schermen bestaan voor haar niet, en een stap naar een
     * 404 hield de rondleiding vast op "Kies je spelerskaart".
     */
    public function test_zonder_spelerskaarten_gaat_de_rondleiding_alleen_over_de_administratie(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create([
            'package' => 'basis',
            'features' => Package::Basis->featureMap(),
        ]);
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);
        app(SeedDemoData::class)->handle($school, $eigenaar);

        $stappen = collect(app(OnboardingTour::class)->steps($school));
        $sleutels = $stappen->pluck('key')->all();

        $this->assertCount(14, $stappen);
        $this->assertNotContains('spelerskaart', $sleutels);
        $this->assertNotContains('rapport', $sleutels);
        $this->assertNotContains('kaart', $sleutels);

        foreach ($stappen as $stap) {
            $this->assertStringNotContainsString('/card', $stap['url'], $stap['key']);
            $this->assertStringNotContainsString('/reports', $stap['url'], $stap['key']);
            $this->assertStringNotContainsString('/rapporten', $stap['url'], $stap['key']);
            $this->assertStringNotContainsStringIgnoringCase('spelerskaart', $stap['body'].$stap['tip'], $stap['key']);
            $this->assertStringNotContainsStringIgnoringCase('rapport', $stap['body'].$stap['tip'], $stap['key']);
        }

        // Elke stap opent echt, als deze eigenaar.
        foreach ($stappen->pluck('url')->unique() as $url) {
            $this->actingAs($eigenaar)->get($url)->assertOk();
        }

        $this->actingAs($eigenaar)->get('/onboarding/spelerskaart')->assertNotFound();
    }

    /** Met de uitbreiding komt de kaart erbij, achteraan, vóór Mijn bedrijf. */
    public function test_met_spelerskaarten_komen_de_kaartstappen_achteraan(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create([
            'package' => 'basis',
            'features' => Package::Basis->featureMap(['spelerskaarten' => 1]),
        ]);

        $sleutels = collect(app(OnboardingTour::class)->steps($school))->pluck('key')->all();

        $this->assertSame(
            ['spelerskaart', 'rapport', 'kaart', 'bedrijf', 'afsluiting'],
            array_slice($sleutels, -5),
        );
    }

    /**
     * Elke stap opent zijn eigen scherm, zonder doorverwijzing. Een stap naar
     * een training die nog moet beginnen stuurde je weg van het rapport, en
     * dan kwam de rondleiding nooit voorbij de kaartkeuze.
     */
    public function test_elke_stap_opent_echt_met_beide_kaarten(): void
    {
        $this->seed(RoleSeeder::class);

        $school = School::factory()->create([
            'package' => 'basis',
            'features' => Package::Basis->featureMap(['spelerskaarten' => 1]),
        ]);
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);
        app(SeedDemoData::class)->handle($school, $eigenaar);

        foreach (['prestatie', 'inzet'] as $kaart) {
            $this->actingAs($eigenaar)->post('/instellingen/spelerskaart/variant', ['mode' => $kaart])->assertRedirect();

            foreach (app(OnboardingTour::class)->steps($school->fresh()) as $stap) {
                $this->actingAs($eigenaar)->get($stap['url'])->assertOk();
            }
        }
    }
}
