<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Payments\GeneratePayments;
use App\Actions\Subscriptions\PlanCancellation;
use App\Enums\BillingInterval;
use App\Enums\BillingType;
use App\Enums\EnrollmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Player;
use App\Models\Product;
use App\Models\Subscription;
use App\Support\Money\Money;
use App\Support\Pagination\LoadMore;
use App\Support\Payments\PaymentGateway;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Abonnementen van spelers.
 *
 * Zolang er geen provider is, is dit administratie: je legt vast wie waarop
 * zit en voor hoeveel. Zodra Mollie eraan hangt, wordt hier ook de incasso of
 * iDEAL-betaling gestart - dat is precies de plek waar de PaymentGateway
 * straks meer methodes krijgt.
 */
class SubscriptionController extends Controller
{
    public const PER_PAGINA = 50;

    public function __construct(
        protected PaymentGateway $gateway,
        protected GeneratePayments $facturen,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Subscription::class);

        $query = Subscription::query()
            ->with(['player', 'product'])
            ->orderByDesc('starts_on')
            // Vaste volgorde bij gelijke startdatum, anders schuift een
            // abonnement tussen twee pagina's.
            ->orderByDesc('id');

        [$subscriptions, $pagina] = LoadMore::paginate($query, $request, 'subscriptions', self::PER_PAGINA, fn (Subscription $abonnement) => [
            'id' => $abonnement->id,
            'player' => $abonnement->player?->full_name,
            'player_id' => $abonnement->player_id,
            'plan' => $abonnement->product?->name,
            'amount' => Money::format($abonnement->amount_cents),
            'interval' => $abonnement->interval->label(),
            'status' => $abonnement->status->value,
            'status_label' => $abonnement->status->label(),
            'method' => $abonnement->payment_method?->label(),
            'starts_on' => $abonnement->starts_on->format('d-m-Y'),
            'ends_on' => $abonnement->ends_on?->format('d-m-Y'),
        ]);

        return Inertia::render('billing/Subscriptions', [
            'subscriptions' => $subscriptions,
            'subscriptionsPage' => $pagina,
            'gateway' => $this->gatewayProps(),
            'playersWithoutSubscription' => Player::active()
                ->whereDoesntHave('subscriptions', fn ($q) => $q->active())
                ->orderBy('first_name')
                ->get()
                ->map(fn (Player $speler) => ['id' => $speler->id, 'name' => $speler->full_name]),
            // Alleen aanbod dat écht als abonnement loopt.
            //
            // Op `is_active` filteren liet ook een kamp of een rittenkaart in
            // deze lijst komen, en die hebben geen interval: het scherm liep
            // stuk op `interval->label()` van null. Erger dan de fout is wat
            // eronder zat - je kon een kamp als abonnement kiezen, en dan
            // brengt een blok van één week elke maand een rekening voort.
            // `recurring()` is dezelfde grens die de administratie gebruikt.
            'products' => Product::query()
                ->active()
                ->recurring()
                ->orderBy('name')
                ->get()
                ->map(fn (Product $product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'amount' => Money::format($product->amount_cents),
                    'interval' => $product->interval?->label(),
                ]),
            'methods' => PaymentMethod::options(),
            'statuses' => SubscriptionStatus::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Subscription::class);

        $schoolId = app(Tenancy::class)->id();

        $validated = $request->validate([
            // exists kent de global scope niet, dus expliciet op school begrenzen.
            'player_id' => ['required', 'integer', Rule::exists('players', 'id')->where('school_id', $schoolId)],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('school_id', $schoolId)->where('billing_type', BillingType::Maandelijks->value)->where('is_active', true)],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'starts_on' => ['required', 'date'],
            // Een jaarbedrag in tien maandtermijnen is bij sportclubs normaal.
            'installments' => ['nullable', 'integer', 'between:1,12'],
        ], [
            'installments.between' => 'Kies één tot twaalf termijnen.',
        ], [
            'player_id' => 'De speler',
            'product_id' => 'De abonnementsvorm',
            'payment_method' => 'De betaalmethode',
            'starts_on' => 'De ingangsdatum',
            'installments' => 'Het aantal termijnen',
        ]);

        $product = Product::findOrFail($validated['product_id']);

        // Termijnen splitsen één periode. Een maand in twaalf stukken levert
        // reeksen rekeningen op die over elkaar heen lopen.
        $maxTermijnen = match ($product->interval) {
            BillingInterval::Quarterly => 3,
            BillingInterval::Yearly => 12,
            default => 1,
        };

        if (($validated['installments'] ?? 1) > $maxTermijnen) {
            return back()->withErrors(['installments' => $maxTermijnen === 1
                ? 'Een maandbedrag betaal je niet in termijnen.'
                : "Kies hooguit {$maxTermijnen} termijnen voor dit abonnement."]);
        }

        // Bedrag en frequentie worden overgenomen, niet gekoppeld: verandert de
        // school later haar tarief, dan verandert een lopend abonnement niet mee.
        $abonnement = Subscription::create([
            'player_id' => $validated['player_id'],
            'product_id' => $product->id,
            'amount_cents' => $product->amount_cents,
            // Het tarief wordt overgenomen: een latere wijziging aan het
            // product mag een lopende afspraak niet met terugwerkende kracht
            // van btw-tarief laten veranderen.
            'vat_rate' => $product->vat_rate,
            'interval' => $product->interval,
            'installments' => ($validated['installments'] ?? 1) > 1 ? $validated['installments'] : null,
            'status' => SubscriptionStatus::Active,
            'payment_method' => $validated['payment_method'],
            'starts_on' => $validated['starts_on'],
        ]);

        // Meteen de rekening voor de lopende termijn; anders staat er tot de
        // nachtelijke facturenloop niets open en valt er dus niets te betalen.
        $aangemaakt = count($this->facturen->handle($abonnement));

        $melding = $this->gateway->isConnected()
            ? "Het abonnement is aangemaakt en er staat {$aangemaakt} betaling(en) klaar voor het gezin."
            : 'Het abonnement is vastgelegd. Er wordt nog niets geïncasseerd: '.$this->gateway->name().' is niet aangesloten.';

        return back()->with('status', $melding);
    }

    public function update(Request $request, Subscription $subscription): RedirectResponse
    {
        $this->authorize('update', $subscription);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(SubscriptionStatus::class)],
        ], [], ['status' => 'De status']);

        $nieuw = SubscriptionStatus::from($validated['status']);

        if (! $subscription->status->canTransitionTo($nieuw) && $subscription->status !== $nieuw) {
            return back()->withErrors(['status' => "Van '{$subscription->status->label()}' kan een abonnement niet naar '{$nieuw->label()}'."]);
        }

        if ($nieuw === SubscriptionStatus::CancellationPlanned) {
            app(PlanCancellation::class)->handle($subscription);
        } else {
            $stopt = in_array($nieuw, [SubscriptionStatus::Cancelled, SubscriptionStatus::Ended], strict: true);

            // Stoppen zet een einddatum. Weer actief na een geplande opzegging
            // haalt die weg, behalve bij een blok dat op zijn einddatum stopt.
            // Pauzeren of een mislukte betaling laten de einddatum staan.
            $einde = match (true) {
                $stopt => $subscription->ends_on ?? now()->toDateString(),
                $nieuw === SubscriptionStatus::Active && $subscription->status === SubscriptionStatus::CancellationPlanned => $subscription->product?->stops_at_end ? $subscription->product->ends_on : null,
                default => $subscription->ends_on,
            };

            $subscription->transitionTo($nieuw, ['ends_on' => $einde]);

            // De inschrijving gaat mee. Weer actief na een geplande opzegging
            // liet hem op "opzegging gepland" staan, en de nachtelijke ronde
            // beëindigde hem dan alsnog; stoppen liet hem juist lopen.
            $inschrijving = $subscription->enrollment;
            $volgt = match (true) {
                $nieuw === SubscriptionStatus::Active && $inschrijving?->status === EnrollmentStatus::CancellationPlanned => EnrollmentStatus::Active,
                $stopt => EnrollmentStatus::Ended,
                default => null,
            };

            if ($volgt !== null && $inschrijving?->status->canTransitionTo($volgt)) {
                $inschrijving->transitionTo($volgt);
            }
        }

        return back()->with('status', "Het abonnement staat nu op '{$nieuw->label()}'.");
    }

    /** @return array<string, mixed> */
    protected function gatewayProps(): array
    {
        return [
            'connected' => $this->gateway->isConnected(),
            'name' => $this->gateway->name(),
            'message' => $this->gateway->statusMessage(),
        ];
    }
}
