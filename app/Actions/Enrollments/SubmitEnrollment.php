<?php

namespace App\Actions\Enrollments;

use App\Actions\Offerings\JoinOffering;
use App\Actions\PrivateLessons\CreateCustomer;
use App\Enums\EnrollmentStatus;
use App\Enums\ParticipationStatus;
use App\Enums\PlayerPosition;
use App\Enums\ProductAudience;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Models\Consent;
use App\Models\ConsentDocument;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\PaymentOption;
use App\Models\Player;
use App\Models\Product;
use App\Models\User;
use App\Notifications\InschrijvingOntvangen;
use App\Notifications\NieuweInschrijving;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Enrollment\OrderWriter;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Een aanmelding vanaf het openbare formulier vastleggen.
 *
 * In één transactie: het ouderaccount (of het bestaande), per kind een speler
 * en een inschrijving, één order met de regels uit OrderBuilder, en de
 * gegeven toestemmingen met de documentversie van dit moment.
 *
 * De status volgt de instellingen van de school:
 *
 * - vol aanbod → **wachtlijst**, zonder order: op de wachtlijst staat niets open;
 * - handmatig goedkeuren → **wacht op goedkeuring**; pas daarna kan er betaald worden;
 * - automatisch → **wacht op betaling**, of meteen **bevestigd** als er niets te betalen is.
 *
 * Een **privétraining** is altijd een aanvraag: de school belt eerst en plant
 * hem dan in (PlanPrivateTraining). Ook bij automatisch goedkeuren wacht hij
 * dus op de school, met alles wat op dezelfde order staat.
 *
 * De speler ontstaat hier al, óók bij wachten: anders kan de school niemand
 * bereiken, en de ouder kan meteen inloggen en zijn kind zien. In een groep
 * komt het kind pas bij de bevestiging (ConfirmEnrollment).
 */
class SubmitEnrollment
{
    /**
     * Een zachte vraag, geen verwijt: wie al een account heeft, logt in en gaat
     * verder. Zegt niet letterlijk dat het adres bekend is.
     */
    public const BESTAAND_ACCOUNT = 'Heb je al een account met dit e-mailadres? Log dan eerst in, dan gaat de inschrijving daarna gewoon verder. Of gebruik een ander e-mailadres.';

    public function __construct(
        protected OrderWriter $orders,
        protected ConfirmEnrollment $bevestig,
        protected JoinOffering $deelname,
        protected CreateCustomer $klant,
    ) {}

    /**
     * @param  array{name: string, email: string, phone?: string|null, password?: string|null}  $ouderGegevens
     * @param  list<array{
     *     player_id?: int|null, first_name: string, last_name: string, date_of_birth: string, position: string,
     *     product_id: int, payment_option_id: int, details?: array<string, mixed>
     * }>  $kinderen
     * @param  list<string>  $toestemmingen  de sleutels die zijn aangevinkt
     * @param  array{preferred_dates?: list<string>, preferred_dayparts?: list<string>}  $voorkeur  alleen bij een aanvraag
     * @return array{order: Order|null, enrollments: list<Enrollment>, guardian: User, new_account: bool}
     */
    public function handle(
        EnrollmentSettings $settings,
        ?User $ingelogd,
        array $ouderGegevens,
        array $kinderen,
        array $toestemmingen,
        ?string $code = null,
        ?string $note = null,
        ?string $ip = null,
        array $voorkeur = [],
    ): array {
        $nieuwAccount = false;

        $uitkomst = DB::transaction(function () use ($settings, $ingelogd, $ouderGegevens, $kinderen, $toestemmingen, $code, $note, $ip, $voorkeur, &$nieuwAccount) {
            $ouder = $ingelogd ?? $this->ouder($ouderGegevens, $nieuwAccount);

            $documenten = ConsentDocument::query()->get()->keyBy('key');
            $regels = [];
            $inschrijvingen = [];
            $opWachtlijst = false;

            foreach ($kinderen as $i => $kind) {
                $aanbod = Product::findOrFail($kind['product_id']);
                $optie = PaymentOption::where('product_id', $aanbod->id)->whereNull('archived_at')->findOrFail($kind['payment_option_id']);
                $vol = $aanbod->isFull();

                // Vol en geen wachtlijst: dan is er niets om op te wachten.
                if ($vol && ! $settings->hasWaitlist()) {
                    throw ValidationException::withMessages([
                        "children.{$i}.product_id" => 'Dit aanbod zit vol. Kies een ander aanbod.',
                    ]);
                }

                $speler = $this->speler($ouder, $kind, $aanbod);

                $inschrijving = Enrollment::create([
                    'first_name' => $speler->first_name,
                    'last_name' => $speler->last_name,
                    'date_of_birth' => $speler->date_of_birth,
                    'position' => $speler->position,
                    'guardian_name' => $ouder->name,
                    'guardian_email' => $ouder->email,
                    'guardian_phone' => $ouderGegevens['phone'] ?? null,
                    'relationship' => $ouderGegevens['relationship'] ?? null,
                    'guardian_user_id' => $ouder->id,
                    'product_id' => $aanbod->id,
                    'payment_option_id' => $optie->id,
                    'payment_method' => $ouderGegevens['payment_method'] ?? null,
                    'waitlist' => $vol,
                    'note' => $note,
                    // Alleen de velden die het formulier kent; geen vrije sleutels.
                    // Bij een aanvraag vragen we geen toestemmingen, dus ook niets medisch.
                    'details' => ($aanbod->type === ProductType::Privetraining
                        ? [...Arr::only($kind['details'] ?? [], ['kledingmaat', 'niveau']), ...array_filter($voorkeur)]
                        : Arr::only($kind['details'] ?? [], ['kledingmaat', 'niveau', 'medisch'])) ?: null,
                ]);

                $inschrijving->forceFill(['player_id' => $speler->id])->save();

                if ($vol) {
                    $opWachtlijst = true;
                    $inschrijving->transitionTo(EnrollmentStatus::Waitlist);
                    // De plek op de wachtlijst zelf, zodat het aanbodbeheer hem ziet.
                    $this->deelname->handle($aanbod, $speler, status: ParticipationStatus::Waitlist, enrollmentId: $inschrijving->id);
                } else {
                    $regels[] = ['product' => $aanbod, 'option' => $optie, 'child_name' => $speler->first_name, 'player_id' => $speler->id, 'enrollment' => $inschrijving];
                }

                $inschrijvingen[] = $inschrijving;

                // Toestemmingen: per kind, met de versie van nu.
                foreach ($toestemmingen as $sleutel) {
                    // Nog nooit door de school aangepast: dan is de standaardtekst
                    // versie 1, en die leggen we nu vast zodat de toestemming ergens
                    // aan hangt.
                    $document = $documenten->get($sleutel);

                    if ($document === null && isset(ConsentDocument::SOORTEN[$sleutel])) {
                        $standaard = ConsentDocument::SOORTEN[$sleutel];
                        $document = ConsentDocument::put($sleutel, $standaard['title'], $standaard['body'], $sleutel === 'avg');
                        $documenten->put($sleutel, $document);
                    }

                    if ($document === null) {
                        continue;
                    }

                    Consent::create([
                        'user_id' => $ouder->id,
                        'player_id' => $speler->id,
                        'consent_document_id' => $document->id,
                        'version' => $document->version,
                        'accepted_at' => now(),
                        'ip_address' => $ip,
                    ]);
                }
            }

            $order = null;

            if ($regels !== []) {
                $order = $this->orders->write($settings, $regels, $ouder, $code, $note);

                $aanvraag = collect($regels)->contains(fn (array $regel) => $regel['enrollment']->isPrivateRequest());

                if ($settings->approvesManually() || $aanvraag) {
                    foreach ($regels as $regel) {
                        $regel['enrollment']->transitionTo(EnrollmentStatus::AwaitingApproval);
                    }
                } else {
                    // Automatisch: de betaling bevestigt, of er valt niets te betalen.
                    foreach ($regels as $regel) {
                        $this->bevestig->openOrConfirm($regel['enrollment'], $order);
                    }
                }
            }

            return ['order' => $order, 'enrollments' => $inschrijvingen, 'guardian' => $ouder, 'waitlist' => $opWachtlijst];
        });

        // Pas na de transactie: een mislukte opslag mag nooit alsnog mails opleveren.
        $eigenaren = User::where('school_id', $uitkomst['guardian']->school_id)->role(Role::Eigenaar->value)->get();
        Notification::send($eigenaren, new NieuweInschrijving($uitkomst['enrollments'][0]));

        $uitkomst['guardian']->notify(new InschrijvingOntvangen($uitkomst['enrollments'], $uitkomst['order'], $nieuwAccount));

        return [...$uitkomst, 'new_account' => $nieuwAccount];
    }

    /** @param  array{name: string, email: string, password?: string|null}  $gegevens */
    protected function ouder(array $gegevens, bool &$nieuwAccount): User
    {
        $bestaand = User::where('email', $gegevens['email'])->first();

        // Een aanvraag zonder account (de controller bepaalt of dat mag). Wie
        // dat eerder ook al deed is dezelfde klant; een echt account niet, dat
        // vraagt altijd om inloggen.
        if (blank($gegevens['password'] ?? null)) {
            if ($bestaand === null) {
                return $this->klant->guest($gegevens['name'], $gegevens['email']);
            }

            if ($bestaand->is_guest && $bestaand->school_id === app(Tenancy::class)->id() && $bestaand->deactivated_at === null) {
                return $bestaand;
            }
        }

        if ($bestaand !== null) {
            // Zonder inloggen mag je geen bestaand account gebruiken: anders
            // schrijft iemand een kind in op andermans naam.
            // De tekst zegt niet letterlijk dat het adres bekend is.
            throw new RuntimeException(self::BESTAAND_ACCOUNT);
        }

        $ouder = User::create([
            'school_id' => app(Tenancy::class)->id(),
            'name' => $gegevens['name'],
            'email' => $gegevens['email'],
            'password' => $gegevens['password'],
        ]);
        // Bewust níet bevestigd: dit formulier is openbaar en iedereen kan
        // hier elk adres invullen. Bevestigd wordt het met de knop in de
        // ontvangstmail, of door via de mail een wachtwoord te kiezen. Tot
        // dan kan de school dit account niet aan een ander kind koppelen
        // (GuardianController), zodat een vreemde met andermans adres niet
        // bij de gegevens van diens kind komt.
        $ouder->assignRole(Role::Ouder->value);

        $nieuwAccount = true;

        return $ouder;
    }

    /**
     * Een bestaand kind van deze ouder, of een nieuw profiel.
     *
     * Vraagt de school niet naar de positie (veld uit), dan komt er null
     * binnen. Een speler heeft er wel een nodig; die volgt dan uit de
     * doelgroep van het aanbod, en anders is het keeper - zoals het formulier
     * vroeger voorkoos. De school kan hem op de spelerspagina aanpassen.
     *
     * @param  array{player_id?: int|null, first_name: string, last_name: string, date_of_birth: string, position?: string|null}  $kind
     */
    protected function speler(User $ouder, array $kind, Product $aanbod): Player
    {
        if (! empty($kind['player_id'])) {
            $speler = $ouder->children()->findOrFail($kind['player_id']);

            return $speler;
        }

        // Een klant zonder account kiest geen kind uit een lijst; vraagt hij
        // nog eens voor hetzelfde kind, dan is dat geen tweede speler.
        if ($ouder->is_guest) {
            $bekend = $ouder->children()
                ->whereRaw('lower(first_name) = ?', [mb_strtolower($kind['first_name'])])
                ->whereRaw('lower(last_name) = ?', [mb_strtolower($kind['last_name'])])
                ->whereDate('date_of_birth', $kind['date_of_birth'])
                ->first();

            if ($bekend !== null) {
                return $bekend;
            }
        }

        $speler = Player::create([
            'first_name' => $kind['first_name'],
            'last_name' => $kind['last_name'],
            'date_of_birth' => $kind['date_of_birth'],
            'position' => ! empty($kind['position'])
                ? $kind['position']
                : ($aanbod->audience === ProductAudience::Field ? PlayerPosition::Field : PlayerPosition::Keeper)->value,
            'is_active' => true,
        ]);

        $speler->guardians()->syncWithoutDetaching([$ouder->id => ['relationship' => $kind['relationship'] ?? null]]);

        return $speler;
    }
}
