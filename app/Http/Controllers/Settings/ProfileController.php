<?php

namespace App\Http\Controllers\Settings;

use App\Enums\MandateStatus;
use App\Enums\Role;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\Mandate;
use App\Models\Payment;
use App\Models\Player;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Security\AccountSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'pendingEmail' => $request->user()->pending_email,
        ]);
    }

    /**
     * Naam en e-mailadres bijwerken.
     *
     * De naam geldt meteen. Een nieuw e-mailadres pas nadat het bevestigd is:
     * met dat adres log je in en kies je een nieuw wachtwoord, dus een tikfout
     * zou je account aan een vreemde geven. Zie EmailChangeController.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // email_verified_at blijft staan: User kent geen MustVerifyEmail, en
        // platformbeheer leest die kolom als "account is geactiveerd". Leegmaken
        // zou een ingebruikgenomen account als nooit geactiveerd tonen.
        $gebruiker = $request->user();
        $gebruiker->fill($request->safe()->only('name'))->save();

        $nieuw = $request->validated('email');

        if ($nieuw === $gebruiker->email) {
            return to_route('profile.edit')->with('status', 'Je gegevens zijn opgeslagen.');
        }

        app(AccountSecurity::class)->requestEmailChange($gebruiker, $nieuw);

        return to_route('profile.edit')->with('status', "Bijna klaar: we hebben een link gestuurd naar {$nieuw}.");
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Zonder eigenaar is een school onbeheerbaar: niemand kan dan nog
        // trainers uitnodigen, betalingen zien of het account opzeggen.
        if ($user->isEigenaar() && $user->school_id !== null) {
            $andereEigenaren = User::query()
                ->where('school_id', $user->school_id)
                ->whereKeyNot($user->id)
                ->role(Role::Eigenaar->value)
                ->count();

            if ($andereEigenaren === 0) {
                throw ValidationException::withMessages([
                    'password' => 'Je bent de enige eigenaar van deze school. Maak eerst iemand anders eigenaar, of neem contact met ons op om de school op te zeggen.',
                ]);
            }
        }

        if ($reden = $this->lopendeAfspraken($user)) {
            throw ValidationException::withMessages(['password' => $reden]);
        }

        Auth::logout();

        // Meldingen hangen polymorf aan de gebruiker en hebben geen
        // databasesleutel die ze meeneemt.
        $user->notifications()->delete();
        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Waarom een ouder zijn account nu niet kan verwijderen, of null.
     *
     * Met het account gingen zijn machtigingen mee (en daarmee de incasso van
     * een lopend abonnement), terwijl het abonnement doorliep en de rekeningen
     * bleven komen, zonder iemand die ze kon zien of betalen. De school wist
     * van niets. Eerst opzeggen of afrekenen; gaat het kind ook met een andere
     * ouder door, dan is er niets aan de hand.
     */
    protected function lopendeAfspraken(User $user): ?string
    {
        $alleenIk = $user->children()->get()
            ->filter(fn (Player $kind) => $kind->guardians()->whereKeyNot($user->id)->doesntExist())
            ->pluck('id');

        $machtiging = Mandate::withoutSchoolScope()
            ->where('user_id', $user->id)
            ->whereIn('status', [MandateStatus::Valid->value, MandateStatus::Pending->value])
            ->exists();

        $abonnement = $alleenIk->isNotEmpty() && Subscription::withoutSchoolScope()
            ->whereIn('player_id', $alleenIk)
            ->whereIn('status', [SubscriptionStatus::Active->value, SubscriptionStatus::PaymentFailed->value, SubscriptionStatus::Paused->value, SubscriptionStatus::CancellationPlanned->value])
            ->exists();

        $rekening = $alleenIk->isNotEmpty() && Payment::withoutSchoolScope()
            ->whereIn('player_id', $alleenIk)
            ->outstanding()
            ->exists();

        if (! $machtiging && ! $abonnement && ! $rekening) {
            return null;
        }

        return 'Je hebt nog '.match (true) {
            $abonnement => 'een lopend abonnement',
            $rekening => 'een openstaande rekening',
            default => 'een machtiging voor automatische incasso',
        }.' bij de school. Zeg het eerst op of reken het af, of neem contact op met de school. Daarna kun je je account verwijderen.';
    }
}
