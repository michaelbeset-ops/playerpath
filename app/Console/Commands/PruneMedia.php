<?php

namespace App\Console\Commands;

use App\Models\MediaItem;
use Illuminate\Console\Command;

/** Beelden waarvan de bewaartermijn om is, en video's die nooit helemaal binnenkwamen. */
class PruneMedia extends Command
{
    protected $signature = 'media:prune';

    protected $description = 'Verwijdert verlopen foto\'s en video\'s van klanten';

    public function handle(): int
    {
        $weg = 0;

        MediaItem::withoutSchoolScope()
            ->where(fn ($q) => $q->whereDate('expires_on', '<', now()->toDateString())
                ->orWhere(fn ($q) => $q->whereNull('ready_at')->where('created_at', '<', now()->subDay())))
            // Eén voor één: het bestand gaat mee via het model.
            ->chunkById(100, function ($items) use (&$weg) {
                foreach ($items as $item) {
                    $item->delete();
                    $weg++;
                }
            });

        $this->info("Verwijderd: {$weg}");

        return self::SUCCESS;
    }
}
