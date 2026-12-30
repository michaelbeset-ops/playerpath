<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Privétrainers: achteraf betalen, vaste klanten, aanvragen zonder account,
 * een tegenvoorstel, en facturen met een doorlopend nummer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Betalen na de training: tot `requested_at` is er nog niets gevraagd.
            $table->boolean('pay_after')->default(false)->after('due_on');
            $table->timestamp('requested_at')->nullable()->after('pay_after');
        });

        Schema::table('players', function (Blueprint $table) {
            $table->boolean('is_regular')->default(false)->after('is_active');
        });

        Schema::table('users', function (Blueprint $table) {
            // Vroeg iets aan zonder account: wel een klant, nog geen inlog.
            $table->boolean('is_guest')->default(false);
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->json('proposal')->nullable()->after('details');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('number', 40);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            // Een factuur overleeft wat eronder ligt: de verwijzingen zijn voor
            // het overzicht, de tekst op de factuur staat hieronder vast.
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('player_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('credit_of_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_email')->nullable();
            $table->string('player_name')->nullable();
            $table->string('description');
            $table->date('service_date')->nullable();
            $table->bigInteger('amount_cents');
            $table->unsignedTinyInteger('vat_rate')->default(0);
            $table->json('seller');
            $table->date('issued_on');
            $table->timestamps();

            $table->unique(['school_id', 'year', 'sequence']);
            $table->unique(['school_id', 'number']);
            $table->index(['school_id', 'issued_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
        Schema::table('enrollments', fn (Blueprint $table) => $table->dropColumn('proposal'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_guest'));
        Schema::table('players', fn (Blueprint $table) => $table->dropColumn('is_regular'));
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn(['pay_after', 'requested_at']));
    }
};
