<?php

namespace Tests\Feature\Rating;

use App\Actions\Reports\StoreReport;
use App\Enums\GoalStatus;
use App\Enums\PlayerPosition;
use App\Enums\ReportCategory;
use App\Enums\Role;
use App\Models\Goal;
use App\Models\Player;
use App\Models\Report;
use App\Models\School;
use App\Models\User;
use App\Support\Rating\CategoryNames;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** De school kiest zelf waar ze op beoordeelt: drie tot acht onderdelen per positie. */
class CategoryChoiceTest extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected User $eigenaar;

    protected Player $keeper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->school = School::factory()->create();
        $this->eigenaar = User::factory()->for($this->school)->create();
        $this->eigenaar->assignRole(Role::Eigenaar->value);
        app(Tenancy::class)->set($this->school);
        $this->keeper = Player::factory()->for($this->school)->keeper()->create();
    }

    /** @param array<string, float> $afwijkend */
    protected function rapport(Player $speler, float $cijfer, array $afwijkend = []): Report
    {
        $scores = array_fill_keys(ReportCategory::valuesForPosition(PlayerPosition::Keeper), $cijfer);

        return app(StoreReport::class)->handle($speler, $this->eigenaar, [...$scores, ...$afwijkend], null);
    }

    public function test_een_eigen_onderdeel_staat_in_het_rapport_en_een_uitgezet_onderdeel_niet(): void
    {
        CategoryNames::save($this->school, ['keeper_eigen_1' => 'Duiken'], ['hoge_ballen']);

        $waarden = ReportCategory::valuesForPosition(PlayerPosition::Keeper);
        $this->assertContains('keeper_eigen_1', $waarden);
        $this->assertNotContains('hoge_ballen', $waarden);
        $this->assertNotContains('keeper_eigen_2', $waarden);
        $this->assertNotContains('veld_eigen_1', ReportCategory::valuesForPosition(PlayerPosition::Field));

        $this->actingAs($this->eigenaar)->get("/players/{$this->keeper->id}/reports/create")->assertOk()->assertSee('Duiken');
        $this->post("/players/{$this->keeper->id}/reports", ['scores' => array_fill_keys($waarden, 7)])->assertSessionHasNoErrors();
        $this->assertSame(1, Report::count());
        $this->get("/players/{$this->keeper->id}/card")->assertOk()->assertSee('Duiken');

        // Wat niet meer meedoet, komt er ook niet via het formulier in.
        $this->post("/players/{$this->keeper->id}/reports", ['scores' => [...array_fill_keys($waarden, 7), 'hoge_ballen' => 7]])->assertSessionHasErrors('scores');
    }

    public function test_een_onderdeel_uitzetten_rekent_de_kaarten_van_deze_school_opnieuw(): void
    {
        $andere = School::factory()->create();
        $this->rapport($this->keeper, 8, ['reflexen' => 2]);
        $elders = app(Tenancy::class)->forSchool($andere, function () use ($andere) {
            $speler = Player::factory()->for($andere)->keeper()->create();
            $this->rapport($speler, 8, ['reflexen' => 2]);

            return $speler;
        });
        $this->assertSame(70, $this->keeper->fresh()->overall_rating);

        CategoryNames::save($this->school, [], ['reflexen']);
        $this->assertSame(80, $this->keeper->fresh()->overall_rating);
        $this->assertSame(70, Player::withoutSchoolScope()->find($elders->id)->overall_rating);

        // Weer aanzetten brengt de cijfers terug.
        CategoryNames::save($this->school->fresh(), [], []);
        $this->assertSame(70, $this->keeper->fresh()->overall_rating);
    }

    public function test_een_doel_op_een_uitgezet_onderdeel_stopt(): void
    {
        $this->rapport($this->keeper, 6);
        $goal = Goal::factory()->for($this->school)->create(['player_id' => $this->keeper->id, 'category' => 'reflexen', 'status' => GoalStatus::Active]);
        $blijft = Goal::factory()->for($this->school)->create(['player_id' => $this->keeper->id, 'category' => 'uitkomen', 'status' => GoalStatus::Active]);

        CategoryNames::save($this->school, [], ['reflexen']);

        $this->assertSame(GoalStatus::Cancelled, $goal->fresh()->status);
        $this->assertSame(GoalStatus::Active, $blijft->fresh()->status);
    }

    public function test_minstens_drie_en_geen_dubbele_namen(): void
    {
        $this->assertArrayHasKey('category_off.keeper', CategoryNames::problems([], ['reflexen', 'uitkomen', 'voetenwerk', 'een_tegen_een']));
        $this->assertSame([], CategoryNames::problems(['keeper_eigen_1' => 'Duiken'], ['reflexen', 'uitkomen', 'voetenwerk', 'een_tegen_een']));
        $this->assertArrayHasKey('category_names.keeper_eigen_1', CategoryNames::problems(['keeper_eigen_1' => 'reflexen'], []));
        // De naam van een uitgezet onderdeel is vrij.
        $this->assertSame([], CategoryNames::problems(['keeper_eigen_1' => 'Reflexen'], ['reflexen']));
    }
}
