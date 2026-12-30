<?php

namespace App\Console\Commands;

use App\Actions\Payments\PrivateLessonBilling;
use App\Enums\Feature;
use App\Models\School;
use App\Support\Features\Features;
use App\Support\Tenancy\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/**
 * Privétrainingen die geweest zijn: nu pas om betaling vragen.
 *
 * Idempotent: een rekening waar om gevraagd is (`requested_at`) komt niet
 * nog eens langs. Zie Actions\Payments\PrivateLessonBilling.
 */
class RequestPrivateLessonPayments extends Command
{
    protected $signature = 'payments:request';

    protected $description = 'Stuurt het betaalverzoek voor privétrainingen die geweest zijn';

    public function handle(Tenancy $tenancy, PrivateLessonBilling $rekeningen): int
    {
        $verstuurd = 0;
        $mislukt = false;

        foreach (School::where('is_active', true)->cursor() as $school) {
            // Eén school die misgaat mag de rest niet tegenhouden.
            try {
                if (! Features::enabledFor($school, Feature::Betalingen)) {
                    continue;
                }

                $tenancy->forSchool($school, function () use ($rekeningen, &$verstuurd) {
                    foreach ($rekeningen->ready() as $rekening) {
                        $verstuurd += $rekeningen->request($rekening) ? 1 : 0;
                    }
                });
            } catch (Throwable $e) {
                report($e);
                $this->error("  {$school->name}: mislukt, zie het foutenlog.");
                $mislukt = true;
            }
        }

        $this->info("Klaar. {$verstuurd} betaalverzoek(en) verstuurd.");

        return $mislukt ? self::FAILURE : self::SUCCESS;
    }
}
