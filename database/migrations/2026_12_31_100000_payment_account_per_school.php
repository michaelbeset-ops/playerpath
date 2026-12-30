<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Elke school haar eigen Mollie-rekening, zodat het geld bij de school binnenkomt. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            // Versleuteld opgeslagen; zie School::casts().
            $table->text('payment_key')->nullable();
            $table->string('payment_profile_id', 64)->nullable();
            $table->string('payment_profile_name')->nullable();
            $table->boolean('payment_live')->default(false);
            $table->timestamp('payment_connected_at')->nullable();
            $table->boolean('uses_platform_payments')->default(false);
        });

        // Wie al online liet betalen, blijft dat doen tot ze zelf koppelt.
        DB::table('schools')
            ->whereIn('id', DB::table('payments')->whereNotNull('external_reference')->select('school_id'))
            ->update(['uses_platform_payments' => true]);
    }

    public function down(): void
    {
        Schema::table('schools', fn (Blueprint $table) => $table->dropColumn([
            'payment_key', 'payment_profile_id', 'payment_profile_name', 'payment_live', 'payment_connected_at', 'uses_platform_payments',
        ]));
    }
};
