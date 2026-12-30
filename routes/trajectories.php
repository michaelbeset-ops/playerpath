<?php

use App\Http\Controllers\Trajectories\MatchAnalysisController;
use App\Http\Controllers\Trajectories\MediaController;
use App\Http\Controllers\Trajectories\TrajectoryController;
use App\Http\Middleware\RequireTrajectories;
use Illuminate\Support\Facades\Route;

/*
 * Trajecten: alles van één klant bij elkaar, met wedstrijdanalyses en beelden.
 * Alleen bij scholen die het aanzetten (Instellingen privétraining).
 */
Route::middleware(['auth', 'verified', RequireTrajectories::class])->group(function () {
    Route::get('trajecten', [TrajectoryController::class, 'index'])->name('trajectories.index');
    Route::get('players/{player}/traject', [TrajectoryController::class, 'show'])->name('trajectories.show');
    Route::post('players/{player}/trajecten', [TrajectoryController::class, 'store'])->name('trajectories.store');
    Route::patch('trajecten/{trajectory}', [TrajectoryController::class, 'update'])->name('trajectories.update');
    Route::delete('trajecten/{trajectory}', [TrajectoryController::class, 'destroy'])->name('trajectories.destroy');

    Route::post('players/{player}/wedstrijdanalyses', [MatchAnalysisController::class, 'store'])->middleware('throttle:10,1')->name('analyses.store');
    Route::patch('wedstrijdanalyses/{analysis}', [MatchAnalysisController::class, 'update'])->name('analyses.update');
    Route::delete('wedstrijdanalyses/{analysis}', [MatchAnalysisController::class, 'destroy'])->name('analyses.destroy');

    Route::post('players/{player}/beelden', [MediaController::class, 'store'])->middleware('throttle:60,1')->name('media.store');
    // Een video van 200 MB is ruim 200 stukken.
    Route::post('beelden/{media}/deel', [MediaController::class, 'chunk'])->middleware('throttle:900,1')->name('media.chunk');
    Route::post('beelden/{media}/klaar', [MediaController::class, 'finish'])->name('media.finish');
    Route::get('beelden/{media}', [MediaController::class, 'show'])->name('media.show');
    Route::get('beelden/{media}/download', [MediaController::class, 'show'])->name('media.download');
    Route::delete('beelden/{media}', [MediaController::class, 'destroy'])->name('media.destroy');
});
