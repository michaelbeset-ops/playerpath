<?php

namespace App\Console\Commands;

use App\Actions\Seasons\CloseSeason;
use App\Enums\Feature;
use App\Models\School;
use App\Support\Features\Features;
use App\Support\Rating\SchoolSeason;
use Illuminate\Console\Command;
use Throwable;

/**
 * Seizoenen afsluiten waarvan de einddatum voorbij is.
 *
 * Draait elke nacht. Bijna altijd gebeurt er niets; op de dag na de
 * einddatum worden de kaarten bewaard, beginnen de punten opnieuw en horen
 * ouders en spelers dat hun eindkaart klaarstaat.
 */
class CloseSeasons extends Command
{
    protected $signature = 'seasons:close';

    protected $description = 'Sluit seizoenen af waarvan de einddatum voorbij is: kaart bewaren, punten opnieuw';

    public function handle(CloseSeason $sluit): int
    {
        $aantal = 0;

        $mislukt = false;

        foreach (School::where('is_active', true)->cursor() as $school) {
            // Eén school die misgaat (een fout in haar gegevens, een
            // provider die niet antwoordt) mag de rest niet tegenhouden.
            try {
                // Een seizoen afsluiten bewaart kaarten en zet punten opnieuw:
                // dat hoort bij de ontwikkelingslaag. Zonder die laag stuurde
                // de school toch 'het seizoen is afgesloten' naar alle ouders.
                if (! Features::enabledFor($school, Feature::Ontwikkeling) || ! SchoolSeason::for($school)->hasEnded()) {
                    continue;
                }

                $kaarten = $sluit->handle($school);
                $this->line("  {$school->name}: seizoen afgesloten, {$kaarten} kaarten bewaard");
                $aantal++;
            } catch (Throwable $e) {
                report($e);
                $this->error("  {$school->name}: mislukt, zie het foutenlog.");
                $mislukt = true;
            }
        }

        $this->info($aantal === 0 ? 'Geen seizoen om af te sluiten.' : "{$aantal} seizoen(en) afgesloten.");

        return $mislukt ? self::FAILURE : self::SUCCESS;
    }
}
