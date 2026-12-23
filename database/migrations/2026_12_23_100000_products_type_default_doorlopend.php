<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `products.type` had nog de standaardwaarde `abonnement`.
 *
 * Dat type bestaat sinds het aanbod (2026_09_21) niet meer: het heet
 * `doorlopend`. Een aanbod dat zonder type werd aangemaakt kreeg zo een
 * waarde die de enum niet kent, en elk scherm dat het type las gaf een 500
 * (het ouderdashboard voorop). De app geeft altijd een type mee; de
 * demoseeder deed dat niet.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')->where('type', 'abonnement')->update([
            'type' => 'doorlopend',
            'billing_type' => 'maandelijks',
        ]);

        Schema::table('products', function (Blueprint $table) {
            $table->string('type')->default('doorlopend')->change();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('type')->default('abonnement')->change();
        });
    }
};
