<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Een betaalvorm die een school weghaalt, maar waar al iemand voor koos,
 * blijft bestaan als "gearchiveerd". Zie Product::syncPaymentOptions.
 * En aanbod zonder enige betaalvorm krijgt er een.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_options', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('sort');
        });

        // Aanbod zonder betaalvorm (zoals het voorbeeldaanbod van de
        // rondleiding) kon niemand kiezen. Het krijgt zijn eigen betaalwijze.
        $zonder = DB::table('products')
            ->whereNotExists(fn ($q) => $q->from('payment_options')->whereColumn('payment_options.product_id', 'products.id'))
            ->get();

        foreach ($zonder as $product) {
            $maandelijks = $product->billing_type === 'maandelijks';

            DB::table('payment_options')->insert([
                'school_id' => $product->school_id,
                'product_id' => $product->id,
                'type' => $maandelijks ? 'abonnement' : 'eenmalig',
                'label' => null,
                'amount_cents' => $product->amount_cents,
                'installments' => null,
                'interval' => $maandelijks ? ($product->interval ?? 'monthly') : null,
                'is_default' => true,
                'sort' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('payment_options', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
    }
};
