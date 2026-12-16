<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drie pakketten worden één basis met uitbreidingen.
 *
 * Start was de administratie, Ontwikkeling voegde de spelerskaart toe en
 * Academie ook de huisstijl. Dat wordt Basis, met de uitbreidingen die
 * ermee overeenkomen. De functies van een school (`schools.features`) blijven
 * precies staan: dit verandert wat een school kost, niet wat ze kan.
 */
return new class extends Migration
{
    private const NAAR_NIEUW = [
        'start' => [],
        'ontwikkeling' => ['spelerskaarten' => 1],
        'academie' => ['spelerskaarten' => 1, 'huisstijl' => 1],
    ];

    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->json('addons')->nullable()->after('package');
        });

        foreach (self::NAAR_NIEUW as $oud => $uitbreidingen) {
            DB::table('schools')->where('package', $oud)->update([
                'package' => 'basis',
                'addons' => $uitbreidingen === [] ? null : json_encode($uitbreidingen),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('schools')->where('package', 'basis')->orderBy('id')->each(function ($school) {
            $uitbreidingen = json_decode($school->addons ?? '[]', true) ?: [];

            $oud = match (true) {
                isset($uitbreidingen['huisstijl']) => 'academie',
                isset($uitbreidingen['spelerskaarten']) => 'ontwikkeling',
                default => 'start',
            };

            DB::table('schools')->where('id', $school->id)->update(['package' => $oud]);
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('addons');
        });
    }
};
