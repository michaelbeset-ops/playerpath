<?php

namespace App\Http\Controllers\Players;

use App\Enums\Feature;
use App\Enums\PlayerPosition;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Players\PlayerRequest;
use App\Models\Goal;
use App\Models\Group;
use App\Models\Invitation;
use App\Models\Player;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\Goals\GoalProgress;
use App\Support\Money\Money;
use App\Support\PlayerCard\BadgeSettings;
use App\Support\PlayerCard\CalculatePlayerCard;
use App\Support\Rating\RatingSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Het ledenbestand van de school.
 *
 * Alle queries lopen via de global scope, dus er staat hier nergens een
 * handmatige filter op school_id. Zie CLAUDE.md 3.1.
 */
class PlayerController extends Controller
{
    public function __construct(
        protected CalculatePlayerCard $calculator,
        protected GoalProgress $goals,
        protected Features $features,
    ) {}

    // Het spelersoverzicht woont in Clients\ClientDirectoryController: spelers
    // en ouders staan daar samen onder Klanten.

    public function create(Request $request): Response
    {
        $this->authorize('create', Player::class);

        return Inertia::render('players/Form', $this->formData(null));
    }

    public function store(PlayerRequest $request): RedirectResponse
    {
        $player = Player::create($request->safe()->except('groups'));

        $player->groups()->sync($request->validated('groups') ?? []);

        return redirect()
            ->route('players.show', $player)
            ->with('status', 'De speler is toegevoegd.');
    }

    public function show(Request $request, Player $player): Response
    {
        // De detailpagina is een beheerscherm: hij toont onder meer de
        // contactgegevens van de ouders. Een ouder of speler hoort hier niet
        // te komen; die hebben de spelerskaart en de voortgangspagina.
        $this->authorize('viewAny', Player::class);
        $this->authorize('view', $player);

        // Zonder de functie Betalingen bestaan producten niet voor deze school;
        // dan hoeft er ook geen leeg vak op dit scherm te staan.
        $betalingen = $this->features->enabled(Feature::Betalingen);

        $player->load(['groups', 'guardians', 'user']);

        // Ouders, uitnodigingen en de ouders die je kunt koppelen horen bij de
        // klantrelatie. Een trainer mag de speler zien, maar krijgt die niet
        // mee - ook niet onzichtbaar in de JSON.
        $beheer = $request->user()->can('update', $player);

        // De inzetkaart heeft geen doelen met cijfers.
        $inzet = RatingSettings::for($player->school)->usesEffort();

        return Inertia::render('players/Show', [
            'player' => [
                'id' => $player->id,
                'first_name' => $player->first_name,
                'last_name' => $player->last_name,
                'name' => $player->full_name,
                'photo' => $player->photo_url,
                'date_of_birth' => $player->date_of_birth->format('d-m-Y'),
                'age' => $player->age,
                'position' => $player->position->label(),
                'is_active' => $player->is_active,
                'is_regular' => $player->is_regular,
                'overall_rating' => $player->overall_rating,
                'rated_at' => $player->rated_at?->format('d-m-Y'),
            ],
            'categories' => $this->calculator->breakdown($player),
            'groups' => $player->groups->map(fn (Group $group) => [
                'id' => $group->id,
                'name' => $group->name,
                'age_category' => $group->age_category,
            ]),
            'guardians' => ! $beheer ? [] : $player->guardians->map(fn ($guardian) => [
                'id' => $guardian->id,
                'name' => $guardian->name,
                'email' => $guardian->email,
                'relationship' => $guardian->pivot->relationship,
            ]),
            // Uitnodigingen waar dit kind aan hangt en die nog niet gebruikt
            // zijn. Zonder dit lijstje weet je na het uitnodigen niet of het
            // gelukt is, en stuur je er nog een.
            'invitations' => ! $beheer ? [] : Invitation::pending()
                ->where('role', Role::Ouder->value)
                ->get()
                ->filter(fn (Invitation $rij) => in_array($player->id, $rij->player_ids ?? [], true))
                ->map(fn (Invitation $rij) => [
                    'id' => $rij->id,
                    'name' => $rij->name,
                    'email' => $rij->email,
                    'status' => $rij->status(),
                    'expires_on' => $rij->expires_at->format('d-m-Y'),
                    'sent_count' => $rij->sent_count,
                ])
                ->values(),
            // De speler zelf: een eigen account, of alleen de kind-link, of nog niets.
            'account' => ! $beheer || $player->user === null ? null : [
                'email' => $player->user->isKindAccount() ? null : $player->user->email,
                'kind' => $player->user->isKindAccount(),
            ],
            'playerInvitations' => ! $beheer ? [] : Invitation::pending()
                ->where('role', Role::Speler->value)
                ->get()
                ->filter(fn (Invitation $rij) => in_array($player->id, $rij->player_ids ?? [], true))
                ->map(fn (Invitation $rij) => [
                    'id' => $rij->id,
                    'name' => $rij->name,
                    'email' => $rij->email,
                    'status' => $rij->status(),
                    'expires_on' => $rij->expires_at->format('d-m-Y'),
                    'sent_count' => $rij->sent_count,
                ])
                ->values(),
            // Privétraining inplannen en "vaste klant": alleen als de school dat verkoopt.
            'trajectories' => EnrollmentSettings::for($request->user()->school)->privateLessons('trajectories'),
            'privateLessons' => $betalingen && $beheer && Product::where('type', ProductType::Privetraining->value)->where('is_active', true)->exists(),
            'invitationDays' => (int) ($player->school->invitation_valid_days ?: 14),
            'reports' => $player->reports()
                ->newestFirst()
                ->with('trainer')
                ->limit(5)
                ->get()
                ->map(fn ($report) => [
                    'id' => $report->id,
                    'reported_on' => $report->reported_on->format('d-m-Y'),
                    'trainer' => $report->trainer?->name,
                    'note' => $report->note,
                ]),
            'reportCount' => $player->reports()->count(),
            // Wat deze speler afneemt. Alleen als de school betalingen gebruikt;
            // anders is het een leeg vak dat nergens over gaat.
            // Geld is van de eigenaar; een trainer krijgt de aankopen niet mee.
            'purchases' => $betalingen && $beheer ? $player->purchases()
                ->latest('starts_on')
                ->get()
                ->map(fn (Purchase $aankoop) => [
                    'id' => $aankoop->id,
                    'name' => $aankoop->name,
                    'type' => $aankoop->type->value,
                    'type_label' => $aankoop->type->label(),
                    'amount' => Money::format($aankoop->amount_cents),
                    'credits_total' => $aankoop->credits_total,
                    'credits_left' => $aankoop->creditsLeft(),
                    'starts_on' => $aankoop->starts_on->format('d-m-Y'),
                    'expires_on' => $aankoop->expires_on?->format('d-m-Y'),
                    'expired' => $aankoop->isExpired(),
                    'status' => $aankoop->status,
                    'note' => $aankoop->note,
                ]) : [],
            // Wat je hem kunt geven. Abonnementen niet: die lopen via het
            // abonnementenscherm, met termijnen en incasso.
            'sellableProducts' => $betalingen && $beheer
                ? Product::active()->purchasable()->orderBy('name')->get()
                    ->map(fn (Product $product) => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'type_label' => $product->type->label(),
                        'amount' => Money::format($product->amount_cents),
                        'credits' => $product->credits,
                    ])
                : [],
            'goals' => $inzet ? [] : $this->goals->forPlayer($player),
            // De eigen mijlpalen van de school, met of ze aan deze speler zijn
            // toegekend. De standaardmijlpalen staan op de kaart; die kent
            // niemand met de hand toe.
            'customBadges' => $this->eigenMijlpalen($player),
            // De zes categorieën van zijn positie, plus een eigen doel dat je
            // zelf intypt. Dat laatste heeft geen cijfer om aan af te meten en
            // vink je met de hand af; zie Goal::CUSTOM.
            'goalCategories' => collect($player->position->categories())
                ->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])
                ->push(['value' => Goal::CUSTOM, 'label' => 'Overig (zelf invullen)'])
                ->values(),
            // Ouders van deze school die nog niet aan deze speler hangen.
            'linkableGuardians' => ! $beheer ? [] : User::ofCurrentSchool()
                ->role(Role::Ouder->value)
                ->whereNotIn('id', $player->guardians->pluck('id'))
                ->orderBy('name')
                ->get(['id', 'name', 'email']),
            'can' => [
                'manage' => $beheer,
                'delete' => $request->user()->can('delete', $player),
                'report' => $request->user()->can('createReport', $player),
                'goals' => $request->user()->can('createFor', [Goal::class, $player]),
                'dataExport' => $request->user()->isEigenaar(),
                'badges' => $request->user()->can('createReport', $player),
            ],
        ]);
    }

    /**
     * @return list<array{key: string, label: string, description: string, earned: bool, awarded_on: ?string, awarded_by: ?string, note: ?string}>
     */
    protected function eigenMijlpalen(Player $player): array
    {
        $eigen = BadgeSettings::for($player->school)->customBadges();

        if ($eigen === []) {
            return [];
        }

        $toegekend = $player->awardedBadges()->with('awardedBy')->get()->keyBy('badge_key');

        return array_map(function (array $badge) use ($toegekend) {
            $toekenning = $toegekend->get($badge['key']);

            return [
                ...$badge,
                'earned' => $toekenning !== null,
                'awarded_on' => $toekenning?->awarded_on->format('d-m-Y'),
                'awarded_by' => $toekenning?->awardedBy?->name,
                'note' => $toekenning?->note,
            ];
        }, $eigen);
    }

    public function edit(Player $player): Response
    {
        $this->authorize('update', $player);

        return Inertia::render('players/Form', $this->formData($player));
    }

    public function update(PlayerRequest $request, Player $player): RedirectResponse
    {
        $player->update($request->safe()->except('groups'));

        $player->groups()->sync($request->validated('groups') ?? []);

        return redirect()
            ->route('players.show', $player)
            ->with('status', 'De gegevens van de speler zijn opgeslagen.');
    }

    public function destroy(Player $player): RedirectResponse
    {
        $this->authorize('delete', $player);

        // Betalingen, abonnementen en aankopen gaan in de database mee met de
        // speler (cascade). Dan veranderen omzet- en btw-overzichten achteraf,
        // en vindt een webhook die nog loopt zijn rekening niet meer. Zo'n
        // speler zet je op inactief; dan blijft de administratie kloppen.
        if ($player->payments()->exists() || $player->subscriptions()->exists() || $player->purchases()->exists()) {
            return back()->with('error', "{$player->first_name} heeft betalingen of een abonnement, en die moeten in de administratie blijven. Zet de speler op inactief in plaats van te verwijderen.");
        }

        $player->delete();

        return redirect()
            ->route('players.index')
            ->with('status', 'De speler en alle bijbehorende rapporten zijn verwijderd.');
    }

    /** @return array<string, mixed> */
    protected function formData(?Player $player): array
    {
        return [
            'player' => $player ? [
                'id' => $player->id,
                'first_name' => $player->first_name,
                'last_name' => $player->last_name,
                'name' => $player->full_name,
                'photo' => $player->photo_url,
                'date_of_birth' => $player->date_of_birth->format('Y-m-d'),
                'position' => $player->position->value,
                'shirt_number' => $player->shirt_number,
                'is_active' => $player->is_active,
                'groups' => $player->groups->pluck('id')->all(),
            ] : null,
            'positions' => PlayerPosition::options(),
            'availableGroups' => Group::orderBy('name')->get(['id', 'name', 'age_category']),
        ];
    }
}
