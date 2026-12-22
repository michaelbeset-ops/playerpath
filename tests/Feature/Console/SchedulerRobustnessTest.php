<?php

namespace Tests\Feature\Console;

use App\Actions\Seasons\CloseSeason;
use App\Enums\Feature;
use App\Models\School;
use App\Support\Rating\SchoolSeason;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * De nachtelijke taken lopen over alle scholen. Een fout bij de eerste school
 * hield tot nu toe alle volgende tegen: geen incasso, geen herinnering, geen
 * afgesloten seizoen, voor iedereen na haar in de lijst.
 */
class SchedulerRobustnessTest extends TestCase
{
    use RefreshDatabase;

    public function test_een_school_die_misgaat_houdt_de_rest_niet_tegen(): void
    {
        $kapot = School::factory()->create(['name' => 'Kapot']);
        $goed = School::factory()->create(['name' => 'Goed']);

        foreach ([$kapot, $goed] as $school) {
            SchoolSeason::save($school, ['name' => 'Najaar', 'starts_on' => now()->subWeeks(12)->toDateString(), 'ends_on' => now()->subDay()->toDateString(), 'weeks' => 12, 'xp_from' => now()->subWeeks(12)->toDateString()]);
        }

        $gedaan = [];
        $this->app->instance(CloseSeason::class, new class($gedaan) extends CloseSeason
        {
            public function __construct(public array &$gedaan) {}

            public function handle(School $school, bool $notify = true): int
            {
                if ($school->name === 'Kapot') {
                    throw new RuntimeException('Kapotte gegevens');
                }

                $this->gedaan[] = $school->name;

                return 0;
            }
        });

        $this->artisan('seasons:close')->assertFailed();

        $this->assertSame(['Goed'], $gedaan);
    }

    public function test_zonder_ontwikkelingslaag_wordt_geen_seizoen_afgesloten(): void
    {
        $school = School::factory()->create(['features' => [Feature::Ontwikkeling->value => false]]);
        SchoolSeason::save($school, ['name' => 'Najaar', 'starts_on' => now()->subWeeks(12)->toDateString(), 'ends_on' => now()->subDay()->toDateString(), 'weeks' => 12, 'xp_from' => now()->subWeeks(12)->toDateString()]);

        $this->mock(CloseSeason::class)->shouldNotReceive('handle');

        $this->artisan('seasons:close')->assertSuccessful();
    }

    public function test_geen_taak_loopt_twee_keer_tegelijk(): void
    {
        $taken = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'payments:') || str_contains($e->command ?? '', 'enrollments:'));

        $this->assertNotEmpty($taken);
        $taken->each(fn ($e) => $this->assertTrue($e->withoutOverlapping && $e->onOneServer, $e->command));
    }
}
