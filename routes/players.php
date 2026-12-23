<?php

use App\Http\Controllers\Clients\ClientDirectoryController;
use App\Http\Controllers\Goals\GoalController;
use App\Http\Controllers\Groups\GroupController;
use App\Http\Controllers\Media\PhotoController;
use App\Http\Controllers\Offerings\CourseProgressController;
use App\Http\Controllers\Players\ChildCardController;
use App\Http\Controllers\Players\GuardianController;
use App\Http\Controllers\Players\PlayerBadgeController;
use App\Http\Controllers\Players\PlayerCardCollectionController;
use App\Http\Controllers\Players\PlayerCardController;
use App\Http\Controllers\Players\PlayerController;
use App\Http\Controllers\Players\PlayerProgressController;
use App\Http\Controllers\Players\SharedCardController;
use App\Http\Controllers\Players\ShirtNumberController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Reports\TrainingReportController;
use App\Http\Controllers\Staff\AvailabilityController;
use App\Http\Controllers\Staff\StaffController;
use App\Http\Controllers\Staff\TrainerController;
use App\Http\Controllers\Trainings\EffortController;
use App\Http\Middleware\PreventSearchIndexing;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    // De hele ontwikkelingslaag achter één feature: rapport, kaart, voortgang
    // en doelen horen bij elkaar. Los aan te zetten zou een school opleveren
    // met rapporten maar zonder kaart, en dat is niemand.
    Route::middleware('feature:ontwikkeling')->group(function () {
        // Fase 2: het spoor rapport -> spelerskaart.
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('players/{player}/reports/create', [ReportController::class, 'create'])->name('reports.create');
        Route::post('players/{player}/reports', [ReportController::class, 'store'])->name('reports.store');
        Route::get('players/{player}/card', [PlayerCardController::class, 'show'])->name('players.card');
        // Mijn kaarten: de kaart van nu en de bewaarde seizoenskaarten.
        Route::get('players/{player}/kaarten', [PlayerCardCollectionController::class, 'index'])->name('players.cards');

        // De snelle invulflow: alle spelers van een training achter elkaar.
        // "klaar" staat vóór de gewone route, anders vangt {player} dat woord.
        Route::get('trainings/{training}/rapporten/klaar', [TrainingReportController::class, 'summary'])->name('trainings.reports.summary');
        Route::get('trainings/{training}/rapporten', [TrainingReportController::class, 'show'])->name('trainings.reports.show');
        Route::post('trainings/{training}/rapporten/{player}', [TrainingReportController::class, 'store'])->name('trainings.reports.store');

        // De inzetkaart: na de training per kind aanwezig, inzet en houding.
        // "klaar" staat vóór de gewone route, net als bij de rapporten.
        Route::get('trainings/{training}/inzet/klaar', [EffortController::class, 'summary'])->name('trainings.effort.summary');
        Route::get('trainings/{training}/inzet', [EffortController::class, 'show'])->name('trainings.effort.show');
        Route::post('trainings/{training}/inzet/{player}', [EffortController::class, 'store'])->name('trainings.effort.store');

        // Begin- en eindniveau per cursus of blok, in kleuren.
        Route::get('aanbod/{product}/voortgang', [CourseProgressController::class, 'index'])->name('offerings.progress');
        Route::post('aanbod/{product}/voortgang/{player}', [CourseProgressController::class, 'store'])->name('offerings.progress.store');

        // Fase 5: groei over de tijd en de tijdlijn.
        Route::get('players/{player}/progress', [PlayerProgressController::class, 'show'])->name('players.progress');

        // Fase 7: ontwikkelingsdoelen.
        Route::post('players/{player}/goals', [GoalController::class, 'store'])->name('goals.store');
        Route::delete('goals/{goal}', [GoalController::class, 'destroy'])->name('goals.destroy');
        // Een eigen doel afvinken; de doelen met een cijfer gaan vanzelf.
        Route::post('goals/{goal}/behaald', [GoalController::class, 'achieve'])->name('goals.achieve');

        // Eigen mijlpalen toekennen en intrekken; zie PlayerBadgeController.
        Route::post('players/{player}/mijlpalen/{badge}', [PlayerBadgeController::class, 'store'])->name('players.badges.store');
        Route::delete('players/{player}/mijlpalen/{badge}', [PlayerBadgeController::class, 'destroy'])->name('players.badges.destroy');
    });

    // De deel-link aan- en uitzetten. De publieke pagina zelf staat hieronder,
    // bewust buiten de auth-groep.
    // Aanmaken alleen met de kaart in het pakket; intrekken kan altijd, zodat
    // een link die nog rondgaat ook na het uitzetten weg kan.
    Route::post('players/{player}/share', [SharedCardController::class, 'store'])->middleware('feature:ontwikkeling')->name('players.share');
    Route::delete('players/{player}/share', [SharedCardController::class, 'destroy'])->name('players.unshare');
    // De kind-link: aanmaken (of vernieuwen) en intrekken. Zelfde poort als delen.
    Route::post('players/{player}/kind-link', [ChildCardController::class, 'store'])->middleware('feature:ontwikkeling')->name('players.child-link.store');
    Route::delete('players/{player}/kind-link', [ChildCardController::class, 'destroy'])->name('players.child-link.destroy');

    // Klanten: de spelers, met hun ouders uitklapbaar eronder. Eén lijst, want
    // een school denkt in een kind met iemand erbij die je belt.
    Route::get('clients', [ClientDirectoryController::class, 'index'])->name('clients.players');
    // Het oude ouder-tabblad; die lijst is opgegaan in het overzicht.
    Route::get('clients/guardians', fn () => redirect()->route('clients.players'))->name('clients.guardians');

    // Personeel hoort bij het bedrijf, niet bij de klanten.
    Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
    Route::post('staff/trainers', [TrainerController::class, 'store'])->name('trainers.store');
    Route::delete('staff/trainers/{user}', [TrainerController::class, 'destroy'])->name('trainers.destroy');
    Route::post('staff/trainers/{user}/inlog', [TrainerController::class, 'login'])->name('trainers.login');

    // Beschikbaarheid: van jezelf, en voor de eigenaar het overzicht van zijn
    // team. Wie wat mag staat in AvailabilityExceptionPolicy.
    Route::get('beschikbaarheid', [AvailabilityController::class, 'index'])->name('availability.index');
    Route::put('beschikbaarheid', [AvailabilityController::class, 'update'])->name('availability.update');
    Route::post('beschikbaarheid/uitzonderingen', [AvailabilityController::class, 'storeException'])->name('availability.exceptions.store');
    Route::delete('beschikbaarheid/uitzonderingen/{exception}', [AvailabilityController::class, 'destroyException'])->name('availability.exceptions.destroy');
    Route::get('personeel/beschikbaarheid', [AvailabilityController::class, 'team'])->name('availability.team');

    // Profielfoto's. Wie wat mag staat in de policies: updatePhoto op de
    // speler (eigenaar, ouders van dit kind, het kind zelf) en update op de
    // gebruiker (jezelf, of de eigenaar).
    Route::post('players/{player}/photo', [PhotoController::class, 'storePlayer'])->name('players.photo.store');
    // Het rugnummer op de kaart: dezelfde kring als de foto (personalise).
    Route::patch('players/{player}/rugnummer', [ShirtNumberController::class, 'update'])->name('players.shirt-number');
    Route::delete('players/{player}/photo', [PhotoController::class, 'destroyPlayer'])->name('players.photo.destroy');
    Route::post('users/{user}/photo', [PhotoController::class, 'storeUser'])->name('users.photo.store');
    Route::delete('users/{user}/photo', [PhotoController::class, 'destroyUser'])->name('users.photo.destroy');

    // Oude adressen blijven werken: /users en /players stonden in bladwijzers
    // en verwijzingen voordat dit Klanten heette.
    Route::get('users', fn () => redirect()->route('clients.players'))->name('users.index');
    Route::get('players', fn () => redirect()->route('clients.players'))->name('players.index');
    Route::resource('players', PlayerController::class)->except(['index']);
    Route::resource('groups', GroupController::class);
    // Spelers in een groep zetten of eruit halen, vanaf de groep zelf.
    Route::post('groups/{group}/spelers', [GroupController::class, 'attachPlayers'])->name('groups.players.attach');
    Route::delete('groups/{group}/spelers/{player}', [GroupController::class, 'detachPlayer'])->name('groups.players.detach');

    Route::post('players/{player}/guardians', [GuardianController::class, 'store'])->name('guardians.store');
    Route::post('players/{player}/guardians/invite', [GuardianController::class, 'invite'])->middleware('throttle:10,1,guardian-invite')->name('guardians.invite');
    Route::delete('players/{player}/guardians/{guardian}', [GuardianController::class, 'destroy'])->name('guardians.destroy');
});

// De enige route zonder inlog. Zie SharedCardController voor waarom dat kan.
// Het token van 48 tekens is niet te raden, maar een limiet houdt iemand die
// het toch probeert buiten de deur en scheelt onnodige belasting.
Route::get('kaart/{token}', [SharedCardController::class, 'show'])
    ->middleware([PreventSearchIndexing::class, 'throttle:60,1'])
    ->name('players.shared')
    ->where('token', '[A-Za-z0-9]{48}');

// De kind-link: logt het kind in op zijn eigen account, zonder wachtwoord.
// Zie ChildCardController. Zonder inlog, want dat is precies het punt.
Route::get('kind/{token}', [ChildCardController::class, 'show'])
    ->middleware([PreventSearchIndexing::class, 'throttle:20,1'])
    ->name('players.child')
    ->where('token', '[A-Za-z0-9]{48}');
