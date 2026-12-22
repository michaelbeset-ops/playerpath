<?php

namespace Tests\Feature\Platform;

use App\Enums\Feature;
use App\Enums\Package;
use App\Enums\Role;
use App\Models\Payment;
use App\Models\PlatformLog;
use App\Models\Player;
use App\Models\Report;
use App\Models\School;
use App\Models\User;
use App\Support\Features\Features;
use App\Support\Money\Money;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Het leven van een school in de beheeromgeving: een pakket kiezen, terugzien
 * wat je gedaan hebt, en aan het eind opzeggen.
 */
class PlatformLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $beheerder;

    protected function setUp(): void
    {
        parent::setUp();

        // De beheerder heeft zijn wachtwoord net bevestigd (zie ConfirmsPassword).
        $this->withSession(['auth.password_confirmed_at' => time()]);

        Notification::fake();

        $this->seed(RoleSeeder::class);

        $this->beheerder = User::factory()->create(['school_id' => null, 'email' => 'michael@playerpath.nl']);
        $this->beheerder->assignRole(Role::Platformbeheerder->value);
    }

    // ---------------------------------------------------------------
    // Pakketten
    // ---------------------------------------------------------------

    public function test_de_basis_zet_de_functies_in_een_keer_goed(): void
    {
        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', [
                'name' => 'Keepersschool Rob',
                'slug' => 'rob',
                'package' => Package::Basis->value,
            ])
            ->assertSessionHasNoErrors();

        $school = School::firstWhere('slug', 'rob');

        $this->assertSame(Package::Basis->value, $school->package);
        $this->assertNull($school->addons);

        // De basis is de administratie, zonder de ontwikkelingslaag.
        $this->assertTrue(Features::enabledFor($school, Feature::Betalingen));
        $this->assertTrue(Features::enabledFor($school, Feature::Exports));
        $this->assertFalse(Features::enabledFor($school, Feature::Ontwikkeling));
    }

    public function test_de_uitbreiding_spelerskaarten_zet_de_ontwikkelingslaag_aan(): void
    {
        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', [
                'name' => 'Keepersschool Rob',
                'slug' => 'rob',
                'package' => Package::Basis->value,
                'addons' => ['spelerskaarten' => true, 'huisstijl' => false, 'vestigingen' => 2],
            ])
            ->assertSessionHasNoErrors();

        $school = School::firstWhere('slug', 'rob');

        // Alleen wat aan staat wordt bewaard.
        $this->assertSame(['spelerskaarten' => 1, 'vestigingen' => 2], $school->addons);
        $this->assertTrue(Features::enabledFor($school, Feature::Ontwikkeling));
    }

    public function test_zonder_basis_worden_uitbreidingen_niet_bewaard(): void
    {
        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', [
                'name' => 'Los',
                'slug' => 'los',
                'addons' => ['spelerskaarten' => true],
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull(School::firstWhere('slug', 'los')->addons);
    }

    public function test_zonder_basis_staat_alles_gewoon_aan(): void
    {
        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', ['name' => 'Los', 'slug' => 'los'])
            ->assertSessionHasNoErrors();

        $school = School::firstWhere('slug', 'los');

        $this->assertNull($school->package);

        foreach (Feature::cases() as $feature) {
            $this->assertTrue(Features::enabledFor($school, $feature), $feature->value);
        }
    }

    public function test_opslaan_zonder_wissel_draait_een_bewuste_afwijking_niet_terug(): void
    {
        $uitbreidingen = ['spelerskaarten' => 1];
        $school = School::factory()->create(['slug' => 'rob', 'package' => Package::Basis->value, 'addons' => $uitbreidingen]);
        $school->update(['features' => [Feature::Betalingen->value => false] + Package::Basis->featureMap($uitbreidingen)]);

        $this->actingAs($this->beheerder)
            ->patch("/beheer/scholen/{$school->id}", [
                'name' => 'Andere naam',
                'slug' => 'rob',
                'package' => Package::Basis->value,
                'addons' => ['spelerskaarten' => true],
            ])
            ->assertSessionHasNoErrors();

        // De naam is gewijzigd, de afwijking staat er nog.
        $this->assertSame('Andere naam', $school->fresh()->name);
        $this->assertFalse(Features::enabledFor($school->fresh(), Feature::Betalingen));
    }

    public function test_een_uitbreiding_uitzetten_zet_de_functies_wel_opnieuw(): void
    {
        $uitbreidingen = ['spelerskaarten' => 1];
        $school = School::factory()->create(['slug' => 'rob', 'package' => Package::Basis->value, 'addons' => $uitbreidingen]);
        $school->update(['features' => Package::Basis->featureMap($uitbreidingen)]);

        $this->actingAs($this->beheerder)
            ->patch("/beheer/scholen/{$school->id}", [
                'name' => $school->name,
                'slug' => 'rob',
                'package' => Package::Basis->value,
                'addons' => ['spelerskaarten' => false],
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($school->fresh()->addons);
        $this->assertFalse(Features::enabledFor($school->fresh(), Feature::Ontwikkeling));
    }

    public function test_een_onbekende_basis_of_uitbreiding_wordt_geweigerd(): void
    {
        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', ['name' => 'Rob', 'slug' => 'rob', 'package' => 'goud'])
            ->assertSessionHasErrors('package');

        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', ['name' => 'Rob', 'slug' => 'rob', 'package' => 'basis', 'addons' => ['vip' => true]])
            ->assertSessionHasErrors('addons');

        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', ['name' => 'Rob', 'slug' => 'rob', 'package' => 'basis', 'addons' => ['vestigingen' => -1]])
            ->assertSessionHasErrors('addons.vestigingen');
    }

    // ---------------------------------------------------------------
    // Omzet op het platformoverzicht
    // ---------------------------------------------------------------

    public function test_de_omzet_telt_basis_en_uitbreidingen_van_actieve_scholen_op(): void
    {
        School::factory()->create(['slug' => 'a', 'package' => Package::Basis->value]);
        School::factory()->create([
            'slug' => 'b',
            'package' => Package::Basis->value,
            'addons' => ['spelerskaarten' => 1, 'huisstijl' => 1, 'vestigingen' => 2],
        ]);

        // Telt niet mee: uit, en zonder basis.
        School::factory()->create(['slug' => 'c', 'package' => Package::Basis->value, 'is_active' => false]);
        School::factory()->create(['slug' => 'd', 'package' => null]);

        // 70 + (70 + 15 + 15 + 2 x 25) = 220 euro.
        $verwacht = 22000;

        $this->actingAs($this->beheerder)
            ->get('/beheer')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.mrrCents', $verwacht)
                ->where('stats.mrrPerYear', Money::format($verwacht * 12))
                ->where('stats.withoutPackage', 1));
    }

    public function test_zonder_basis_staat_de_omzet_op_nul(): void
    {
        School::factory()->create(['slug' => 'a', 'package' => null]);

        $this->actingAs($this->beheerder)
            ->get('/beheer')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('stats.mrrCents', 0));
    }

    public function test_de_prijs_van_een_uitbreiding_volgt_het_aantal(): void
    {
        $this->assertSame(7000, Package::monthlyCents('basis', null));
        $this->assertSame(7000 + 1500, Package::monthlyCents('basis', ['spelerskaarten' => 1]));
        $this->assertSame(7000 + 3 * 2500, Package::monthlyCents('basis', ['vestigingen' => 3]));
        // Aan/uit telt nooit vaker dan één keer, en zonder basis kost niets iets.
        $this->assertSame(7000 + 1500, Package::monthlyCents('basis', ['huisstijl' => 4]));
        $this->assertSame(0, Package::monthlyCents(null, ['spelerskaarten' => 1]));
        $this->assertSame(0, Package::monthlyCents('academie', null));
    }

    // ---------------------------------------------------------------
    // Logboek
    // ---------------------------------------------------------------

    public function test_beheeracties_komen_in_het_logboek(): void
    {
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob']);

        $this->actingAs($this->beheerder)
            ->patch("/beheer/scholen/{$school->id}/status")
            ->assertRedirect();

        $log = PlatformLog::latest('id')->first();

        $this->assertSame('school.deactivated', $log->action);
        $this->assertSame($school->id, $log->school_id);
        $this->assertSame('Keepersschool Rob', $log->school_name);
        $this->assertSame('michael@playerpath.nl', $log->admin_email);
    }

    public function test_het_logboek_zegt_in_woorden_welke_functie_er_veranderde(): void
    {
        $school = School::factory()->create(['slug' => 'rob']);

        $this->actingAs($this->beheerder)
            ->patch("/beheer/scholen/{$school->id}/functies", [
                'features' => collect(Feature::cases())
                    ->mapWithKeys(fn (Feature $f) => [$f->value => $f !== Feature::Kalender])
                    ->all(),
            ])
            ->assertSessionHasNoErrors();

        $log = PlatformLog::where('action', 'school.features')->latest('id')->first();

        $this->assertNotNull($log);
        $this->assertStringContainsString('Kalender', $log->summary);
        $this->assertStringContainsString('uitgezet', $log->summary);
    }

    public function test_een_opslag_zonder_wijziging_vervuilt_het_logboek_niet(): void
    {
        $school = School::factory()->create(['slug' => 'rob']);

        $alles = collect(Feature::cases())->mapWithKeys(fn (Feature $f) => [$f->value => true])->all();

        $this->actingAs($this->beheerder)
            ->patch("/beheer/scholen/{$school->id}/functies", ['features' => $alles])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, PlatformLog::where('action', 'school.features')->count());
    }

    public function test_het_logboek_is_alleen_voor_de_platformbeheerder(): void
    {
        $school = School::factory()->create(['slug' => 'rob']);
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);

        $this->actingAs($eigenaar)->get('/beheer/logboek')->assertNotFound();
        $this->actingAs($this->beheerder)->get('/beheer/logboek')->assertOk();
    }

    // ---------------------------------------------------------------
    // Opzeggen: echt weg
    // ---------------------------------------------------------------

    public function test_verwijderen_haalt_de_school_en_alles_eraan_weg(): void
    {
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob']);
        $andere = School::factory()->create(['name' => 'Voetbalschool Yoel', 'slug' => 'yoel']);

        $trainer = User::factory()->for($school)->create();
        $trainer->assignRole(Role::Trainer->value);

        app(Tenancy::class)->forSchool($school, function () use ($school, $trainer) {
            $speler = Player::factory()->for($school)->create();
            Report::factory()->for($speler)->create(['trainer_id' => $trainer->id]);
            Payment::factory()->for($speler)->create();
        });

        $blijver = app(Tenancy::class)->forSchool(
            $andere,
            fn () => Player::factory()->for($andere)->create(),
        );

        DB::table('password_reset_tokens')->insert([
            'email' => $trainer->email,
            'token' => 'x',
            'created_at' => now(),
        ]);

        $this->actingAs($this->beheerder)
            ->delete("/beheer/scholen/{$school->id}", ['confirm' => 'Keepersschool Rob'])
            ->assertRedirect('/beheer/scholen');

        $this->assertDatabaseMissing('schools', ['id' => $school->id]);
        $this->assertDatabaseMissing('users', ['id' => $trainer->id]);
        $this->assertSame(0, Player::withoutSchoolScope()->where('school_id', $school->id)->count());
        $this->assertSame(0, Report::withoutSchoolScope()->where('school_id', $school->id)->count());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $trainer->email]);

        // De buren merken er niets van.
        $this->assertDatabaseHas('schools', ['id' => $andere->id]);
        $this->assertSame(1, Player::withoutSchoolScope()->where('school_id', $andere->id)->count());
        $this->assertNotNull($blijver->fresh());
    }

    public function test_de_verwijdering_blijft_in_het_logboek_staan(): void
    {
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob']);

        $this->actingAs($this->beheerder)
            ->delete("/beheer/scholen/{$school->id}", ['confirm' => 'Keepersschool Rob']);

        $log = PlatformLog::where('action', 'school.deleted')->latest('id')->first();

        $this->assertNotNull($log);
        // De school is weg, de naam staat er nog.
        $this->assertNull($log->school_id);
        $this->assertSame('Keepersschool Rob', $log->school_name);
    }

    public function test_de_bestanden_van_de_school_gaan_mee(): void
    {
        Storage::fake('public');
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob', 'logo_path' => 'logos/rob.png']);
        $andere = School::factory()->create();
        $schijf = Storage::disk('public');

        foreach (['logos/rob.png', "players/{$school->id}/kind.jpg", "users/{$school->id}/ouder.jpg", "products/{$school->id}/kamp.jpg", "players/{$andere->id}/buur.jpg"] as $pad) {
            $schijf->put($pad, 'x');
        }

        $this->actingAs($this->beheerder)
            ->delete("/beheer/scholen/{$school->id}", ['confirm' => 'Keepersschool Rob']);

        $schijf->assertMissing(['logos/rob.png', "players/{$school->id}/kind.jpg", "users/{$school->id}/ouder.jpg", "products/{$school->id}/kamp.jpg"]);
        $schijf->assertExists("players/{$andere->id}/buur.jpg");
    }

    public function test_een_verkeerd_overgetypte_naam_verwijdert_niets(): void
    {
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob']);

        $this->actingAs($this->beheerder)
            ->delete("/beheer/scholen/{$school->id}", ['confirm' => 'keepersschool rob'])
            ->assertSessionHasErrors('confirm');

        $this->assertDatabaseHas('schools', ['id' => $school->id]);
    }

    public function test_de_tellingen_in_de_bevestiging_gaan_alleen_over_deze_school(): void
    {
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob']);
        $andere = School::factory()->create(['slug' => 'yoel']);

        app(Tenancy::class)->forSchool($school, fn () => Player::factory()->count(2)->for($school)->create());
        app(Tenancy::class)->forSchool($andere, fn () => Player::factory()->count(5)->for($andere)->create());

        $this->actingAs($this->beheerder)
            ->get("/beheer/scholen/{$school->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('deletes.players', 2));
    }

    public function test_een_eigenaar_kan_geen_school_verwijderen(): void
    {
        $school = School::factory()->create(['name' => 'Keepersschool Rob', 'slug' => 'rob']);
        $eigenaar = User::factory()->for($school)->create();
        $eigenaar->assignRole(Role::Eigenaar->value);

        $this->actingAs($eigenaar)
            ->delete("/beheer/scholen/{$school->id}", ['confirm' => 'Keepersschool Rob'])
            ->assertNotFound();

        $this->assertDatabaseHas('schools', ['id' => $school->id]);
    }
}
