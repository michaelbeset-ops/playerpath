<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Platform\ImpersonationController;
use App\Support\Features\Features;
use App\Support\Navigation\MainNavigation;
use App\Support\Navigation\QuickActions;
use App\Support\Onboarding\OnboardingState;
use App\Support\Onboarding\OnboardingTour;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\SchoolGateway;
use App\Support\Rating\Grade;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // De publiek gedeelde spelerskaart staat buiten de app: geen menu, geen
        // ingelogde gebruiker, geen school. Zou hij de gewone gedeelde props
        // krijgen, dan stond de naam van de school in de broncode van een
        // pagina die iedereen met de link kan openen.
        // Expliciet leegzetten in plaats van weglaten: Inertia's gedeelde props
        // zijn statisch, dus een eerdere request kan er nog iets in hebben laten
        // staan. Overschrijven is het enige wat gegarandeerd werkt.
        if ($request->routeIs('players.shared', 'enroll.*', 'public-pay.*', 'demo-pay.*', 'proposal.*', 'invitations.accept')) {
            return array_merge(parent::share($request), [
                'name' => config('app.name'),
                'paymentsDemo' => $this->paymentsDemo(),
                // Het inschrijfformulier hoort de school te tonen; de gedeelde
                // kaart juist niet. Branding::forRequest maakt dat onderscheid.
                'branding' => app()->bound('branding') ? app('branding') : null,
                'auth' => ['user' => null, 'roles' => []],
                'school' => null,
                'nav' => [],
                'quickAdd' => [],
                'unreadNotifications' => 0,
                'flash' => ['status' => null, 'error' => null, 'reportResult' => null],
            ]);
        }

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'branding' => app()->bound('branding') ? app('branding') : null,
            // Staat de demo-provider aan, dan zegt elk betaalscherm dat.
            'paymentsDemo' => $this->paymentsDemo(),
            'auth' => [
                // Alleen wat de app over jezelf laat zien. Niet het model: dat
                // nam elke geladen relatie mee, zoals het hele schoolrecord met
                // de interne notities van het platformbeheer en de contact- en
                // abonnementsgegevens, naar elke ouder en speler.
                'user' => $request->user()?->only(['id', 'name', 'email', 'email_verified_at', 'photo_url', 'created_at', 'updated_at']),
                'roles' => $request->user()?->getRoleNames()->all() ?? [],
            ],
            'school' => fn () => app(Tenancy::class)->school()?->only(['id', 'name']),
            'nav' => fn () => app(MainNavigation::class)->for($request->user()),
            // De plusknop in de balk. Zelfde bron als het menu: de policies.
            'quickAdd' => fn () => app(QuickActions::class)->for($request->user()),
            // Welke functies deze school heeft, zodat een scherm niet naar iets
            // hoeft te verwijzen dat achter een 404 zit.
            'features' => fn () => app(Features::class)->map(),
            // Beoordelen in kleuren of cijfers, met de grenzen. Eén plek: elk
            // scherm dat een rating toont vraagt hier of het een getal mag zijn.
            'grading' => fn () => Grade::share(app(Tenancy::class)->school()),
            // De balk die laat zien dat je als iemand anders kijkt. Zonder dit
            // is impersonatie onzichtbaar, en dat is precies wat het niet mag zijn.
            'impersonating' => fn () => $request->session()->has(ImpersonationController::SESSIE)
                ? ['name' => $request->user()?->name, 'school' => app(Tenancy::class)->school()?->name]
                : null,
            'unreadNotifications' => fn () => $request->user()?->unreadNotifications()->count() ?? 0,
            // Waar deze school staat met opstarten. De schil heeft dit nodig
            // voor de voorbeelddata-balk, de rondleiding en het welkomstregeltje
            // van een ouder; die staan op elke pagina en niet op één scherm.
            'onboarding' => fn () => $this->onboarding($request),
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                // Iets wat níét lukte. Een eigen soort, zodat een weigering niet
                // als groen vinkje verschijnt; zie FlashToast.
                'error' => fn () => $request->session()->get('error'),
                // Wat een zojuist opgeslagen rapport veranderde; zie ReportOutcome.
                'reportResult' => fn () => $request->session()->get('reportResult'),
                // Net binnengekomen via de kind-link: dan vraagt de app meteen
                // of de kaart op het beginscherm mag. Zie ChildCardController.
                'kindWelkom' => fn () => (bool) $request->session()->get('kindWelkom', false),
            ],
        ]);
    }

    protected function paymentsDemo(): bool
    {
        $gateway = app(PaymentGateway::class);

        return $gateway instanceof SchoolGateway && $gateway->isDemo();
    }

    /**
     * Hoe ver deze school en deze gebruiker zijn met opstarten.
     *
     * Bewust maar drie vlaggen: alles wat op één scherm hoort, hoort ook door
     * dat scherm te worden opgehaald. Dit zijn de dingen die overal kunnen
     * staan - de balk boven de voorbeelddata, de rondleiding en het
     * welkomstregeltje.
     *
     * @return array<string, mixed>|null
     */
    protected function onboarding(Request $request): ?array
    {
        $gebruiker = $request->user();

        if ($gebruiker === null || $gebruiker->school_id === null) {
            return null;
        }

        $school = app(Tenancy::class)->school() ?? $gebruiker->school;
        $stand = OnboardingState::for($school);
        $werktVoorDeSchool = $gebruiker->isEigenaar() || $gebruiker->isTrainer();
        $tour = $gebruiker->isEigenaar() && ! $stand->tourSeen();

        return [
            // De stappen gaan alleen mee zolang de rondleiding loopt: veertien
            // stukjes tekst op elke request is verspilling zodra hij gezien is.
            'tourSteps' => $tour ? app(OnboardingTour::class)->steps($school) : [],
            'tourStep' => $stand->tourStep(),
            // De balk "dit is voorbeelddata" is van de eigenaar: alleen hij kan
            // hem opruimen, en een trainer schrikt van een knop die dat doet.
            'demo' => $gebruiker->isEigenaar() && $stand->hasDemoData(),
            // De rondleiding is voor de eigenaar: hij loopt langs zijn hele
            // bedrijf. Een ouder krijgt er geen; die moet het meteen snappen.
            'tour' => $tour,
            // Opnieuw starten kan alleen wie hem ook krijgt. Een trainer had de
            // knop wel, maar de rondleiding niet: een knop die niets doet.
            'canRestartTour' => $gebruiker->isEigenaar(),
            // Het welkomstregeltje van een ouder of speler; één keer.
            'intro' => ! $werktVoorDeSchool && $gebruiker->intro_seen_at === null,
        ];
    }
}
