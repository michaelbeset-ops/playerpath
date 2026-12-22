<?php

use App\Http\Controllers\Settings\EmailChangeController;
use App\Http\Controllers\Settings\NotificationPreferenceController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\TwoFactorController;
use App\Http\Middleware\RedirectKindAccount;
use Illuminate\Support\Facades\Route;

// Een kind-account (via de kind-link) heeft geen echt e-mailadres en geen
// wachtwoord dat iemand kent: daar valt niets in te stellen.
Route::middleware(['auth', RedirectKindAccount::class])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.settings.update');

    Route::post('settings/apparaten', [PasswordController::class, 'logoutOthers'])->name('sessions.destroy');

    // Een nieuw e-mailadres geldt pas na een klik op de link in de mail.
    Route::get('settings/e-mail/bevestigen/{hash}', [EmailChangeController::class, 'confirm'])
        ->middleware(['signed', 'throttle:10,1'])->name('email.confirm');
    Route::delete('settings/e-mail', [EmailChangeController::class, 'cancel'])->name('profile.email.cancel');

    // Tweestapsverificatie: achter je wachtwoord, want hier staan geheimen.
    Route::middleware('password.confirm')->prefix('settings/tweestaps')->group(function () {
        Route::get('/', [TwoFactorController::class, 'show'])->name('two-factor.show');
        Route::post('/', [TwoFactorController::class, 'store'])->name('two-factor.store');
        Route::post('bevestigen', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('two-factor.activate');
        Route::post('herstelcodes', [TwoFactorController::class, 'recoveryCodes'])->name('two-factor.codes');
        Route::delete('/', [TwoFactorController::class, 'destroy'])->name('two-factor.destroy');
    });

    // Fase 10: welke mail wil je ontvangen. Meldingen in de app staan altijd aan.
    Route::get('settings/notifications', [NotificationPreferenceController::class, 'edit'])->name('notifications.edit');
    Route::patch('settings/notifications', [NotificationPreferenceController::class, 'update'])->name('notifications.preferences.update');
});
