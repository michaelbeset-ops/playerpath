<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * De aanvullende gegevens van een inschrijving versleuteld opslaan.
 *
 * Daar staan de medische bijzonderheden van een kind in (allergieën,
 * blessures): bijzondere persoonsgegevens onder de AVG. Leesbaar in de
 * database betekent leesbaar in elke back-up en elke dump. Nu staan ze er
 * versleuteld met de APP_KEY; zie de cast op Enrollment.
 *
 * Een versleutelde waarde is geen JSON meer, dus de kolom wordt tekst.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->text('details')->nullable()->change();
        });

        DB::table('enrollments')->whereNotNull('details')->orderBy('id')->each(function ($rij) {
            DB::table('enrollments')->where('id', $rij->id)->update([
                'details' => Crypt::encryptString($rij->details),
            ]);
        });
    }

    public function down(): void
    {
        DB::table('enrollments')->whereNotNull('details')->orderBy('id')->each(function ($rij) {
            DB::table('enrollments')->where('id', $rij->id)->update([
                'details' => Crypt::decryptString($rij->details),
            ]);
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->json('details')->nullable()->change();
        });
    }
};
