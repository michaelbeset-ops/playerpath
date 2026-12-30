<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trajecten per klant, met wedstrijdanalyses en gedeelde foto's en video's. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trajectories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->text('goal')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['school_id', 'completed_at']);
        });

        Schema::table('trainings', function (Blueprint $table) {
            $table->foreignId('trajectory_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::create('match_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trajectory_id')->nullable()->constrained()->nullOnDelete();
            // Leeg als de school hem uit zichzelf maakte.
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('analysed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('opponent', 80);
            $table->date('played_on');
            $table->text('question')->nullable();
            $table->string('video_url', 500)->nullable();
            $table->text('analysis')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['school_id', 'completed_at']);
        });

        Schema::create('media_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('player_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trajectory_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 10);
            $table->string('path');
            $table->string('mime', 40)->nullable();
            $table->unsignedBigInteger('size');
            $table->string('caption', 200)->nullable();
            // Leeg zolang een video nog in stukken binnenkomt.
            $table->timestamp('ready_at')->nullable();
            $table->date('expires_on');
            $table->timestamps();
            $table->index('expires_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_items');
        Schema::dropIfExists('match_analyses');
        Schema::table('trainings', fn (Blueprint $table) => $table->dropConstrainedForeignId('trajectory_id'));
        Schema::dropIfExists('trajectories');
    }
};
