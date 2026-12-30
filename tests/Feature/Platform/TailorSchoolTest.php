<?php

namespace Tests\Feature\Platform;

use App\Enums\Feature;
use App\Enums\PlayerPosition;
use App\Enums\ProductType;
use App\Enums\ReportCategory;
use App\Enums\Role;
use App\Enums\SchoolType;
use App\Models\PlatformLog;
use App\Models\Player;
use App\Models\Product;
use App\Models\School;
use App\Models\User;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\PlayerCard\PlayerCardPresenter;
use App\Support\Rating\RatingSettings;
use App\Support\Schools\SchoolTailoring;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Een school op maat maken vanuit het platformbeheer. */
class TailorSchoolTest extends TestCase
{
    use RefreshDatabase;

    protected User $beheerder;

    protected School $school;

    protected School $andere;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->beheerder = User::factory()->create(['school_id' => null]);
        $this->beheerder->assignRole(Role::Platformbeheerder->value);

        $this->school = School::factory()->create(['name' => 'Voorbeeldschool', 'package' => 'basis']);
        $this->andere = School::factory()->create(['name' => 'Andere school']);
    }

    protected function bewaar(array $data): TestResponse
    {
        return $this->actingAs($this->beheerder)->patch("/beheer/scholen/{$this->school->id}/op-maat", $data);
    }

    protected function waarden(?School $school = null): array
    {
        return app(SchoolTailoring::class)->values(($school ?? $this->school)->fresh());
    }

    protected function eigenaar(School $school): User
    {
        $user = User::factory()->for($school)->create();
        $user->assignRole(Role::Eigenaar->value);

        return $user;
    }

    public static function types(): array
    {
        return array_combine(SchoolType::values(), array_map(fn (SchoolType $t) => [$t], SchoolType::cases()));
    }

    // ---------------------------------------------------------------
    // Types
    // ---------------------------------------------------------------

    #[DataProvider('types')]
    public function test_een_type_zet_precies_zijn_eigen_antwoorden(SchoolType $type): void
    {
        $this->bewaar(['type' => $type->value, 'answers' => $type->answers()])->assertSessionHasNoErrors();

        $na = $this->waarden();

        foreach ($type->answers() as $vraag => $antwoord) {
            is_array($antwoord)
                ? $this->assertEqualsCanonicalizing($antwoord, $na[$vraag], $vraag)
                : $this->assertSame($antwoord, $na[$vraag], $vraag);
        }
    }

    public function test_elk_type_beantwoordt_dezelfde_vragen_en_laat_de_kaart_met_rust(): void
    {
        $vragen = array_column(app(SchoolTailoring::class)->questions(), 'key');

        foreach (SchoolType::cases() as $type) {
            $this->assertEqualsCanonicalizing(array_diff($vragen, ['card', 'grading']), array_keys($type->answers()), $type->value);
        }
    }

    public function test_een_nieuwe_school_is_meteen_ingericht_naar_haar_type(): void
    {
        $this->actingAs($this->beheerder)
            ->post('/beheer/scholen', ['name' => 'Een op een', 'slug' => 'een-op-een', 'school_type' => 'prive', 'package' => 'basis'])
            ->assertSessionHasNoErrors();

        $nieuw = School::where('slug', 'een-op-een')->firstOrFail();
        $s = EnrollmentSettings::for($nieuw);

        $this->assertTrue($s->privateLessons('pay_after'));
        $this->assertFalse($s->privateLessons('self_booking'));
        $this->assertTrue($s->offers(ProductType::Privetraining));
        $this->assertFalse($s->offers(ProductType::Blok));
        $this->assertFalse($s->isCompleted(), 'De eigenaar loopt de wizard nog door.');

        // De eigenaar krijgt te zien dat het al is ingevuld.
        $this->actingAs($this->eigenaar($nieuw))
            ->get('/instellingen/inschrijven/stap/2')
            ->assertInertia(fn ($page) => $page->where('prepared', true));
    }

    public function test_zonder_type_blijven_de_standaarden_gelden(): void
    {
        $this->actingAs($this->beheerder)->post('/beheer/scholen', ['name' => 'Later', 'slug' => 'later'])->assertSessionHasNoErrors();

        $this->assertNull(School::where('slug', 'later')->firstOrFail()->enrollment_settings);
    }

    // ---------------------------------------------------------------
    // Opslaan
    // ---------------------------------------------------------------

    public function test_alleen_wat_je_wijzigt_wordt_geschreven(): void
    {
        EnrollmentSettings::save($this->school, ['approval' => 'automatic', 'trial' => ['amount_cents' => 1000]]);

        $this->bewaar(['answers' => ['waitlist' => false]])->assertRedirect("/beheer/scholen/{$this->school->id}");

        $this->assertEquals(
            ['approval' => 'automatic', 'trial' => ['amount_cents' => 1000], 'capacity' => ['waitlist' => false]],
            $this->school->fresh()->enrollment_settings,
        );
        $this->assertNull($this->andere->fresh()->enrollment_settings);
    }

    public function test_het_logboek_zegt_wat_er_veranderde_en_zwijgt_als_er_niets_veranderde(): void
    {
        $this->bewaar(['answers' => ['approval' => 'manual']]);
        $this->assertSame(0, PlatformLog::count());

        $this->bewaar(['answers' => ['approval' => 'automatic']]);

        $regel = PlatformLog::sole();
        $this->assertSame('school.tailored', $regel->action);
        $this->assertStringContainsString('Betaald is ingeschreven', $regel->summary);
    }

    public function test_leeg_is_geen_grens(): void
    {
        $this->bewaar(['answers' => ['private_weeks_new' => 2]]);
        $this->assertSame(2, $this->waarden()['private_weeks_new']);

        $this->bewaar(['answers' => ['private_weeks_new' => null]])->assertSessionHasNoErrors();
        $this->assertNull($this->waarden()['private_weeks_new']);
    }

    public function test_onzin_wordt_geweigerd(): void
    {
        $this->bewaar(['answers' => ['offering_types' => []]])->assertSessionHasErrors('answers.offering_types');
        $this->bewaar(['answers' => ['offering_types' => ['toverij']]])->assertSessionHasErrors('answers.offering_types.0');
        $this->bewaar(['answers' => ['private_weeks_new' => 99]])->assertSessionHasErrors('answers.private_weeks_new');
        $this->bewaar(['answers' => ['notice_months' => null]])->assertSessionHasErrors('answers.notice_months');
        $this->bewaar(['answers' => ['completed_at' => 'nu']])->assertSessionHasErrors('answers');
        $this->bewaar(['type' => 'anders'])->assertSessionHasErrors('type');

        $this->assertNull($this->school->fresh()->enrollment_settings);
    }

    public function test_de_proefles_volgt_bij_een_school_die_al_draait(): void
    {
        EnrollmentSettings::complete($this->school);
        $proeflessen = fn (School $school) => Product::withoutSchoolScope()
            ->where('school_id', $school->id)->where('type', 'proefles')->where('is_active', true)->count();

        // Een proefles van een andere school mag hier niet door geraakt worden.
        Product::factory()->for($this->andere)->create(['type' => ProductType::Proefles, 'is_active' => true]);

        $this->bewaar(['answers' => ['offering_types' => ['blok']]]);
        $this->assertSame(0, $proeflessen($this->school));
        $this->assertSame(1, $proeflessen($this->andere));

        $this->bewaar(['answers' => ['offering_types' => ['blok', 'proefles']]]);
        $this->assertSame(1, $proeflessen($this->school));
        $this->assertSame(1, $proeflessen($this->andere));
    }

    // ---------------------------------------------------------------
    // Spelerskaart
    // ---------------------------------------------------------------

    public function test_de_kaart_en_de_uitbreiding_gaan_samen(): void
    {
        $this->bewaar(['answers' => ['card' => 'inzet']]);
        $school = $this->school->fresh();

        $this->assertTrue(Features::enabledFor($school, Feature::Ontwikkeling));
        $this->assertSame(['spelerskaarten' => 1], $school->addons);
        $this->assertTrue(RatingSettings::for($school)->usesEffort());

        $this->bewaar(['answers' => ['card' => 'none']]);
        $school = $this->school->fresh();

        $this->assertFalse(Features::enabledFor($school, Feature::Ontwikkeling));
        $this->assertTrue(Features::enabledFor($school, Feature::Kalender));
        $this->assertNull($school->addons);
    }

    public function test_van_kaart_wisselen_raakt_geen_spelers_van_een_andere_school(): void
    {
        $eigen = Player::factory()->for($this->school)->create();
        $vreemd = Player::factory()->for($this->andere)->create();
        Player::withoutSchoolScope()->update(['xp' => 77]);

        $this->bewaar(['answers' => ['card' => 'inzet']]);

        // Opnieuw opgeteld: zonder boekingen is dat nul.
        $this->assertSame(0, Player::withoutSchoolScope()->find($eigen->id)->xp);
        $this->assertSame(77, Player::withoutSchoolScope()->find($vreemd->id)->xp);
    }

    public function test_eigen_namen_staan_in_het_rapport_en_op_de_kaart_en_alleen_bij_die_school(): void
    {
        $this->bewaar(['category_names' => ['uitkomen' => ' Duiken ', 'reflexen' => 'Reflexen', 'voetenwerk' => '']])
            ->assertSessionHasNoErrors();

        // Alleen wat afwijkt wordt bewaard.
        $this->assertSame(['uitkomen' => 'Duiken'], $this->school->fresh()->rating_settings['category_names']);

        $tenancy = app(Tenancy::class);
        $labels = fn (School $school) => $tenancy->forSchool($school, fn () => array_map(
            fn (ReportCategory $c) => $c->label(),
            PlayerPosition::Keeper->categories(),
        ));

        $this->assertSame('Duiken', $labels($this->school->fresh())[1]);
        $this->assertSame('Uitkomen', $labels($this->andere)[1]);

        // Ook op de openbare kaart, waar geen school actief is.
        $speler = Player::factory()->for($this->school)->create(['position' => PlayerPosition::Keeper]);
        $tenancy->forget();
        $kaart = $tenancy->withoutScope(fn () => app(PlayerCardPresenter::class)->for($speler->fresh(), public: true));
        $this->assertSame('Duiken', $kaart['categories'][1]['label']);
        $this->assertSame('', $kaart['categories'][1]['hint']);

        // En de eigenaar past ze op zijn eigen scherm aan.
        $this->actingAs($this->eigenaar($this->school->fresh()))
            ->get('/instellingen/spelerskaart')
            ->assertInertia(fn ($page) => $page->where('categoryNames.0.categories.1.name', 'Duiken'));
    }

    public function test_twee_onderdelen_met_dezelfde_naam_kan_niet(): void
    {
        $this->bewaar(['category_names' => ['uitkomen' => 'reflexen']])->assertSessionHasErrors('category_names.uitkomen');
        $this->bewaar(['category_names' => ['uitkomen' => str_repeat('a', 17)]])->assertSessionHasErrors('category_names.uitkomen');
    }

    // ---------------------------------------------------------------
    // Overnemen en toegang
    // ---------------------------------------------------------------

    public function test_overnemen_geeft_de_instellingen_van_de_andere_school_en_slaat_niets_op(): void
    {
        app(SchoolTailoring::class)->apply($this->andere, SchoolType::Prive->answers(), SchoolType::Prive);

        $this->actingAs($this->beheerder)
            ->get("/beheer/scholen/{$this->school->id}/op-maat?van={$this->andere->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->missing('copy')
                ->where('others.0.name', 'Andere school')
                ->reloadOnly('copy', fn ($deel) => $deel
                    ->where('copy.type', 'prive')
                    ->where('copy.answers.private_payment', 'after')
                    ->missing('copy.answers.card')));

        $this->assertNull($this->school->fresh()->enrollment_settings);
    }

    public function test_alleen_de_platformbeheerder_komt_erbij(): void
    {
        $url = "/beheer/scholen/{$this->school->id}/op-maat";

        $this->get($url)->assertRedirect('/login');

        $eigenaar = $this->eigenaar($this->school);
        $this->actingAs($eigenaar)->get($url)->assertNotFound();
        $this->actingAs($eigenaar)->patch($url, ['answers' => ['card' => 'inzet']])->assertNotFound();

        $this->assertNull($this->school->fresh()->enrollment_settings);
    }
}
