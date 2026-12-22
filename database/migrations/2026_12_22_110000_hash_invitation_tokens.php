<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Van uitnodigingen bewaren we alleen nog de hash van het token.
 *
 * Links die al verstuurd zijn blijven werken: het token uit de link wordt bij
 * het openen op dezelfde manier gehasht. Terugdraaien kan niet, want een hash
 * is niet om te keren; openstaande uitnodigingen moeten dan opnieuw verstuurd.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('invitations')->select(['id', 'token'])->orderBy('id')->each(
            fn (object $rij) => DB::table('invitations')
                ->where('id', $rij->id)
                ->update(['token' => hash('sha256', $rij->token)])
        );
    }

    public function down(): void {}
};
