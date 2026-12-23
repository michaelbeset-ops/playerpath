<?php

namespace App\Http\Controllers\Players;

use App\Actions\Players\EnsurePlayerAccount;
use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Support\Features\Features;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * De kind-link: het kind komt op zijn eigen account, zonder wachtwoord.
 *
 * Een keeper van acht heeft geen e-mailadres en geen wachtwoord, maar het is
 * wél zijn kaart. De ouder maakt daarom een privélink (of een QR-code) en
 * zet die op de tablet van het kind. De link logt het kind in op zijn eigen
 * speleraccount (`EnsurePlayerAccount`) en onthoudt dat op dat apparaat, dus
 * daarna opent de app gewoon op zijn dashboard: de kaart, de voortgang,
 * Mijn kaarten en de meldingen, precies zoals een speler met eigen inlog.
 *
 * - **De link is de sleutel.** Een token van 48 tekens, per speler, alleen
 *   te maken door de eigenaar of de ouders (`PlayerPolicy::share`, dezelfde
 *   poort als delen). Opnieuw maken geeft een nieuw token en de oude link is
 *   dood; intrekken ook; en een speler op niet-actief zetten sluit hem
 *   vanzelf (zie Player::booted). Hij verloopt niet: "link verlopen" na drie
 *   maanden snapt een kind niet.
 * - **Het account is een gewoon speleraccount**, met alles wat daarbij hoort
 *   en niets meer: `PlayerPolicy` bepaalt wat een speler mag (zijn eigen
 *   kaart, foto en rugnummer), en de school-scope komt uit het account.
 * - **Geen mail naar het kind**: het adres bestaat niet en `wantsEmail` zegt
 *   nee. De ouder krijgt de mail; het kind ziet het in de app.
 */
class ChildCardController extends Controller
{
    /** Vierhonderd dagen, het langste dat browsers een cookie bewaren. */
    private const ONTHOUDEN_MINUTEN = 60 * 24 * 400;

    public function __construct(
        protected Tenancy $tenancy,
        protected EnsurePlayerAccount $accounts,
    ) {}

    /** De link openen: inloggen als het kind en door naar zijn dashboard. */
    public function show(Request $request, string $token): RedirectResponse
    {
        // Geen ingelogde gebruiker, dus geen actieve school: de global scope
        // zou alles wegfilteren. Het token is zelf al de sleutel.
        $player = $this->tenancy->withoutScope(
            fn () => Player::where('child_token', $token)->where('is_active', true)->with(['school', 'user'])->first()
        );

        abort_if($player === null || ! $player->school?->is_active || ! Features::enabledFor($player->school, Feature::Ontwikkeling), HttpResponse::HTTP_NOT_FOUND);

        $this->tenancy->set($player->school);

        // Een speler met een eigen inlog (eigen e-mailadres en wachtwoord,
        // misschien met tweestapsverificatie) logt daarmee in. De kind-link
        // zou die beveiliging overslaan, voor 400 dagen.
        if ($player->user !== null && ! $player->user->isKindAccount()) {
            return redirect()->route('login')
                ->with('status', "{$player->first_name} heeft een eigen inlog. Log daarmee in; deze link werkt niet meer.");
        }

        // Iemand anders dan het kind of zijn ouder is al ingelogd: niet
        // stilletjes wisselen. Anders kan elke link iemand uit zijn eigen
        // account halen en in dat van een ander kind zetten.
        $huidig = Auth::user();

        if ($huidig !== null && $huidig->id !== $player->user_id && ! $player->guardians()->whereKey($huidig->id)->exists()) {
            return redirect()->route('dashboard')
                ->with('status', "Deze link is voor {$player->first_name}. Log eerst uit als je hem op dit apparaat wilt gebruiken.");
        }

        $user = $this->accounts->handle($player);

        // Wie al ingelogd was (de ouder die de link test) wordt netjes
        // gewisseld naar het kind; anders zou de ouder op zijn eigen
        // dashboard uitkomen en denken dat de link niets doet.
        if (Auth::id() !== $user->id) {
            Auth::logout();
            // Een kind heeft geen wachtwoord om opnieuw mee in te loggen, dus
            // hier geldt niet de gewone termijn van "Ingelogd blijven".
            Auth::guard('web')->setRememberDuration(self::ONTHOUDEN_MINUTEN);
            Auth::login($user, remember: true);
            // En "terug" toont niet meer wat de ouder hiervoor open had staan.
            Inertia::clearHistory();
            $request->session()->regenerate();
        }

        // Meteen de vraag om de app op het beginscherm te zetten: dit is het
        // moment, met de tablet van het kind in de hand. Later komt hij niet
        // meer als het al een app is.
        return redirect()->route('dashboard')->with('kindWelkom', true);
    }

    /** Aanmaken, of vernieuwen: altijd een nieuw token, de oude link is dood. */
    public function store(Request $request, Player $player): RedirectResponse
    {
        $this->authorize('share', $player);

        if ($player->user !== null && ! $player->user->isKindAccount()) {
            return back()->with('error', "{$player->first_name} heeft een eigen inlog. Een kind-link is dan niet nodig.");
        }

        $bestond = $player->hasChildLink();
        $this->logUit($player);

        $player->forceFill([
            'child_token' => Str::random(48),
            'child_link_at' => now(),
        ])->save();

        return back()->with('status', $bestond
            ? "Er is een nieuwe link voor {$player->first_name}. De oude werkt niet meer."
            : "{$player->first_name} heeft nu een eigen link naar zijn account.");
    }

    public function destroy(Request $request, Player $player): RedirectResponse
    {
        $this->authorize('share', $player);

        $player->forceFill(['child_token' => null, 'child_link_at' => null])->save();
        $this->logUit($player);

        return back()->with('status', "De link van {$player->first_name} werkt niet meer.");
    }

    /**
     * Apparaten die met de oude link zijn ingelogd eruit.
     *
     * Alleen het token weghalen liet een tablet die al ingelogd was dat
     * blijven, 400 dagen lang (de onthoud-cookie). Een nieuw wachtwoord en
     * een nieuw onthoud-token maken elke bestaande sessie ongeldig
     * (AuthenticateSession). Niemand kent het wachtwoord van een
     * kind-account, dus er gaat niets verloren.
     */
    protected function logUit(Player $player): void
    {
        $kind = $player->user;

        if ($kind === null || ! $kind->isKindAccount()) {
            return;
        }

        $kind->forceFill([
            'password' => Str::random(40),
            'remember_token' => Str::random(60),
        ])->save();
    }
}
