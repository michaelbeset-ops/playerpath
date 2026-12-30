<?php

namespace Tests\Feature\Offerings;

use App\Actions\PrivateLessons\ProposePrivateTraining;
use App\Enums\EnrollmentStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Models\Enrollment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentOption;
use App\Models\Player;
use App\Models\Product;
use App\Models\School;
use App\Models\Slot;
use App\Models\Training;
use App\Models\User;
use App\Notifications\Betaalverzoek;
use App\Notifications\PrivetrainingIngepland;
use App\Notifications\TrainingVoorstel;
use App\Notifications\VoorstelBeantwoord;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Invoices\InvoiceBook;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Een school die vooral privétraining geeft: zelf inplannen, achteraf betalen,
 * een factuur per training, tegenvoorstellen en klanten zonder account.
 */
class PrivateLessonsTest extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected User $eigenaar;

    protected User $trainer;

    protected User $ouder;

    protected Player $speler;

    protected Product $prive;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-07 10:00:00');
        $this->seed(RoleSeeder::class);

        $this->school = School::factory()->create(['slug' => 'keepersschool-rob', 'contact_phone' => '06 12345678']);
        $this->eigenaar = $this->gebruiker(Role::Eigenaar);
        $this->trainer = $this->gebruiker(Role::Trainer);
        $this->ouder = $this->gebruiker(Role::Ouder);

        app(Tenancy::class)->set($this->school);
        $this->speler = Player::factory()->for($this->school)->create(['first_name' => 'Sem']);
        $this->speler->guardians()->attach($this->ouder->id);
        $this->prive = Product::factory()->for($this->school)->create([
            'name' => 'Privétraining', 'type' => ProductType::Privetraining, 'amount_cents' => 6000, 'vat_rate' => 21,
        ]);

        Notification::fake();
    }

    protected function gebruiker(Role $rol, ?School $school = null): User
    {
        $user = User::factory()->for($school ?? $this->school)->create();
        $user->assignRole($rol->value);

        return $user;
    }

    protected function instellen(array $prive = [], bool $facturen = true): void
    {
        EnrollmentSettings::save($this->school, [
            'private_lessons' => ['pay_after' => true, 'self_booking' => false, 'guest_requests' => true, 'weeks_regular' => 6, 'weeks_new' => 2, 'show_phone' => true, ...$prive],
            'invoicing' => [
                'enabled' => $facturen, 'name' => 'Keepersschool Rob', 'address' => 'Dorpsstraat 1', 'city' => '1234 AB Dorp',
                'kvk' => '12345678', 'vat_id' => 'NL001234567B01', 'iban' => 'NL02ABNA0123456789', 'start_number' => 12, 'start_year' => 2026,
            ],
        ]);
        $this->school->refresh();
    }

    /** @return array<string, mixed> */
    protected function inplannen(array $overschrijf = []): array
    {
        return array_merge([
            'player_id' => $this->speler->id,
            'product_id' => $this->prive->id,
            'date' => '2026-09-10',
            'starts_at' => '16:00',
            'ends_at' => '17:00',
            'weeks' => 1,
            'user_id' => $this->trainer->id,
            'location_id' => null,
        ], $overschrijf);
    }

    protected function plan(array $overschrijf = [])
    {
        $antwoord = $this->actingAs($this->eigenaar)->post('/privetraining/inplannen', $this->inplannen($overschrijf));
        app(Tenancy::class)->set($this->school);

        return $antwoord;
    }

    protected function aanvraag(array $overschrijf = []): Enrollment
    {
        $this->app['auth']->forgetGuards();
        $this->post('/inschrijven/keepersschool-rob', $this->formulier($overschrijf))->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        return Enrollment::latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    protected function formulier(array $overschrijf = []): array
    {
        return array_merge([
            'children' => [[
                'first_name' => 'Noor', 'last_name' => 'Bakker', 'date_of_birth' => '2015-03-01', 'position' => 'keeper',
                'product_id' => $this->prive->id,
                'payment_option_id' => PaymentOption::withoutSchoolScope()->where('product_id', $this->prive->id)->value('id'),
            ]],
            'guardian_name' => 'Klaas Bakker', 'guardian_email' => 'klaas@voorbeeld.nl', 'guardian_phone' => '0612345678',
            'preferred_dates' => ['2026-09-15'],
        ], $overschrijf);
    }

    public function test_zelf_inplannen_zes_weken_met_een_bericht_en_een_rekening_per_training(): void
    {
        $this->instellen();

        $this->plan(['weeks' => 6])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(6, Training::count());
        $this->assertSame('2026-10-15 16:00', Training::orderByDesc('starts_at')->first()->starts_at->format('Y-m-d H:i'));
        $this->assertSame([$this->trainer->id], Training::first()->trainers->modelKeys());
        $this->assertSame(6, Payment::where('amount_cents', 6000)->where('pay_after', true)->whereNull('requested_at')->count());
        $this->assertSame(0, Invoice::count(), 'Een factuur komt pas als er om betaling gevraagd wordt.');

        Notification::assertSentToTimes($this->ouder, PrivetrainingIngepland::class, 1);
        Notification::assertSentTo($this->ouder, PrivetrainingIngepland::class, function ($melding) {
            $regels = implode("\n", $melding->toMail($this->ouder)->introLines);

            return substr_count($regels, 'van **16:00 tot 17:00**') === 6 && str_contains($regels, 'achteraf');
        });
    }

    public function test_na_de_training_gaat_het_betaalverzoek_met_factuur_uit_en_maar_een_keer(): void
    {
        $this->instellen();
        $this->plan(['weeks' => 2]);

        $this->artisan('payments:request')->assertSuccessful();
        Notification::assertNotSentTo($this->ouder, Betaalverzoek::class);

        // De ouder ziet nog niets openstaan, de school ziet hem staan als "na de training".
        $this->actingAs($this->ouder)->get('/billing')->assertInertia(fn ($page) => $page->where('hasOutstanding', false)->has('payments', 0));
        $this->actingAs($this->eigenaar)->get('/payments?tab=all&period=all')->assertInertia(fn ($page) => $page
            ->where('payments.0.awaits_training', true)
            ->where('payments.0.status_label', 'Na de training')
            ->where('payments.0.customer', $this->ouder->name));

        Carbon::setTestNow('2026-09-10 17:05:00');
        $this->artisan('payments:request')->assertSuccessful();
        $this->artisan('payments:request')->assertSuccessful();
        app(Tenancy::class)->set($this->school);

        Notification::assertSentToTimes($this->ouder, Betaalverzoek::class, 1);

        $factuur = Invoice::sole();
        $this->assertSame('2026-0012', $factuur->number);
        $this->assertSame($this->ouder->name, $factuur->customer_name);
        $this->assertSame('2026-09-10', $factuur->service_date->toDateString());
        $this->assertSame([4959, 1041], [$factuur->amountExclVatCents(), $factuur->vatCents()]);
        $this->assertSame('2026-09-17', $factuur->payment->due_on->toDateString());

        Notification::assertSentTo($this->ouder, Betaalverzoek::class, function ($melding) {
            $mail = $melding->toMail($this->ouder);

            return count($mail->rawAttachments) === 1
                && str_starts_with($mail->rawAttachments[0]['data'], '%PDF')
                && str_contains(implode(' ', $mail->introLines), 'NL02ABNA0123456789');
        });

        $this->actingAs($this->ouder)->get('/billing')->assertInertia(fn ($page) => $page
            ->where('hasOutstanding', true)->has('payments', 1)->where('payments.0.invoices.0.number', '2026-0012'));
    }

    public function test_verzetten_en_afzeggen_nemen_de_rekening_mee(): void
    {
        $this->instellen();
        $this->plan();
        $training = Training::sole();

        $training->update(['starts_at' => '2026-09-20 16:00', 'ends_at' => '2026-09-20 17:00']);
        $this->assertSame('2026-09-27', Payment::sole()->due_on->toDateString());

        $training->forceFill(['cancelled_at' => now()])->save();
        $this->assertSame(PaymentStatus::Cancelled, Payment::sole()->status);

        $training->forceFill(['cancelled_at' => null])->save();
        $this->assertSame(PaymentStatus::Open, Payment::sole()->status);

        $training->delete();
        $this->assertSame(PaymentStatus::Cancelled, Payment::sole()->status);

        Carbon::setTestNow('2026-09-21 12:00:00');
        $this->artisan('payments:request');
        Notification::assertNotSentTo($this->ouder, Betaalverzoek::class);
    }

    public function test_vooraf_betalen_blijft_de_standaard(): void
    {
        $this->plan();

        $this->assertFalse(Payment::sole()->pay_after);
        $this->assertSame('2026-09-10', Payment::sole()->due_on->toDateString());
        $this->assertSame(0, Invoice::count());
    }

    public function test_een_nieuwe_klant_heeft_geen_account_nodig(): void
    {
        $this->instellen();
        $nieuw = [
            'player_id' => null, 'guardian_name' => 'Klaas Bakker', 'guardian_email' => 'klaas@voorbeeld.nl',
            'first_name' => 'Noor', 'last_name' => 'Bakker', 'date_of_birth' => '2015-03-01', 'position' => 'keeper', 'is_regular' => true,
        ];

        $this->plan($nieuw)->assertSessionHasNoErrors();

        $klant = User::where('email', 'klaas@voorbeeld.nl')->sole();
        $this->assertTrue($klant->is_guest);
        $this->assertTrue($klant->children()->sole()->is_regular);
        Notification::assertSentTo($klant, PrivetrainingIngepland::class, fn ($m) => $m->toMail($klant)->actionUrl === route('password.request'));

        // Hetzelfde adres nog eens: kies de klant uit de lijst.
        $this->plan($nieuw)->assertSessionHasErrors('guardian_email');
        $this->assertSame(1, Training::count());
    }

    public function test_alleen_de_eigenaar_plant_in_en_alleen_binnen_de_eigen_school(): void
    {
        foreach ([$this->trainer, $this->ouder] as $user) {
            $this->actingAs($user)->get('/privetraining/inplannen')->assertForbidden();
            $this->actingAs($user)->post('/privetraining/inplannen', $this->inplannen())->assertForbidden();
            $this->actingAs($user)->get('/instellingen/privetraining')->assertForbidden();
            $this->actingAs($user)->get('/facturen')->assertForbidden();
            $this->actingAs($user)->get('/facturen/instellingen')->assertForbidden();
        }

        $ander = School::factory()->create();
        [$speler, $product] = app(Tenancy::class)->forSchool($ander, fn () => [
            Player::factory()->for($ander)->create()->id,
            Product::factory()->for($ander)->create(['type' => ProductType::Privetraining])->id,
        ]);
        $trainer = $this->gebruiker(Role::Trainer, $ander)->id;

        $this->plan(['player_id' => $speler, 'product_id' => $product, 'user_id' => $trainer])
            ->assertSessionHasErrors(['player_id', 'product_id', 'user_id']);
        $this->assertSame(0, Training::count());
    }

    public function test_volgende_week_weer_vult_alles_in_en_laat_de_agenda_zien(): void
    {
        $this->plan();
        $training = Training::sole();

        $this->actingAs($this->eigenaar)->get("/trainings/{$training->id}")
            ->assertInertia(fn ($page) => $page->where('nextUrl', route('private-lessons.create', ['vervolg' => $training->id])));

        $this->get("/privetraining/inplannen?vervolg={$training->id}")->assertInertia(fn ($page) => $page
            ->where('preset.player_id', $this->speler->id)
            ->where('preset.date', '2026-09-17')
            ->where('preset.starts_at', '16:00')
            ->where('preset.user_id', $this->trainer->id));

        $this->get('/privetraining/inplannen?datum=2026-09-10')->assertInertia(fn ($page) => $page
            ->where('agenda.items.0.player', $this->speler->full_name));

        // Staat die week er al in, dan schuift hij door naar de eerste vrije.
        $this->plan(['date' => '2026-09-17']);
        $this->get("/privetraining/inplannen?vervolg={$training->id}")->assertInertia(fn ($page) => $page->where('preset.date', '2026-09-24'));

        // Dubbel plannen mag, maar het staat er wel bij.
        $this->plan(['starts_at' => '16:30', 'ends_at' => '17:30']);
        $this->assertStringContainsString('stond er al iets', session('status'));
    }

    public function test_aanvragen_zonder_account_en_achteraf_betalen(): void
    {
        $this->instellen();
        $aanvraag = $this->aanvraag();

        $klant = $aanvraag->guardian;
        $this->assertTrue($klant->is_guest);
        $this->assertNull($aanvraag->payment_method);

        // Nog een keer, voor hetzelfde kind: dezelfde klant, geen tweede speler.
        $tweede = $this->aanvraag();
        $this->assertSame($klant->id, $tweede->guardian->id);
        $this->assertSame($aanvraag->player_id, $tweede->player_id);

        $this->actingAs($this->eigenaar)->post("/enrollments/{$aanvraag->id}/inplannen", [
            'date' => '2026-09-15', 'starts_at' => '15:00', 'ends_at' => '16:00', 'user_id' => $this->trainer->id,
        ])->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        $this->assertSame(EnrollmentStatus::Confirmed, $aanvraag->refresh()->status);
        $this->assertTrue(Payment::sole()->awaitsTraining());
        $this->assertSame('2026-09-22', Payment::sole()->due_on->toDateString());

        Carbon::setTestNow('2026-09-15 16:01:00');
        $this->artisan('payments:request');
        Notification::assertSentToTimes($klant, Betaalverzoek::class, 1);
        $this->assertSame('Klaas Bakker', app(Tenancy::class)->forSchool($this->school, fn () => Invoice::sole()->customer_name));
    }

    public function test_zonder_account_kan_alleen_als_de_school_het_aanzet_en_nooit_op_een_echt_account(): void
    {
        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['payment_method' => 'cash']))->assertSessionHasErrors('password');

        $this->instellen();
        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['guardian_email' => $this->ouder->email]))
            ->assertSessionHasErrors('guardian_account');
        $this->assertSame(0, Enrollment::withoutSchoolScope()->count());
    }

    public function test_een_nieuwe_klant_kiest_twee_weken_vooruit_en_een_vaste_zes(): void
    {
        $this->instellen();
        app(Tenancy::class)->forget();

        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['preferred_dates' => ['2026-09-22']]))
            ->assertSessionHasErrors('preferred_dates.0');
        $this->get('/inschrijven/keepersschool-rob')->assertInertia(fn ($page) => $page
            ->where('config.request.until', '2026-09-21')
            ->where('config.request.guest', true)
            ->where('config.phone', '06 12345678'));

        $this->actingAs($this->eigenaar)->patch("/players/{$this->speler->id}/vaste-klant", ['is_regular' => true])->assertSessionHasNoErrors();
        $this->actingAs($this->ouder)->get('/inschrijven/keepersschool-rob')
            ->assertInertia(fn ($page) => $page->where('config.request.until', '2026-10-19'));
        $this->actingAs($this->ouder)->patch("/players/{$this->speler->id}/vaste-klant", ['is_regular' => false])->assertForbidden();
    }

    public function test_zonder_zelf_boeken_is_een_vrij_moment_niet_te_boeken(): void
    {
        $this->instellen();
        $slot = Slot::create(['product_id' => $this->prive->id, 'starts_at' => '2026-09-10 16:00', 'ends_at' => '2026-09-10 17:00']);

        $this->actingAs($this->ouder)->post("/shop/{$this->prive->id}", ['player_id' => $this->speler->id, 'slot_id' => $slot->id])
            ->assertSessionHasErrors('slot_id');
        $this->assertSame(0, Training::withoutSchoolScope()->count());

        $this->instellen(['self_booking' => true]);
        $this->actingAs($this->ouder)->post("/shop/{$this->prive->id}", ['player_id' => $this->speler->id, 'slot_id' => $slot->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('trainings.index'));
        $this->assertSame(1, Training::withoutSchoolScope()->count());
    }

    protected function voorstel(Enrollment $aanvraag, string $tijd = '15:00'): string
    {
        $this->actingAs($this->eigenaar)->post("/enrollments/{$aanvraag->id}/voorstel", [
            'date' => '2026-09-16', 'starts_at' => $tijd, 'ends_at' => '18:00', 'user_id' => $this->trainer->id, 'message' => 'Dinsdag zit vol.',
        ])->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);
        $this->app['auth']->forgetGuards();

        $klant = $aanvraag->refresh()->guardian;

        return Notification::sent($klant, TrainingVoorstel::class)->last()->toMail($klant)->actionUrl;
    }

    protected function beantwoord(string $url, bool $ja, ?string $reactie = null)
    {
        app(Tenancy::class)->forget();
        $antwoordUrl = $this->get($url)->assertOk()->viewData('page')['props']['answerUrl'];
        $antwoord = $this->post($antwoordUrl, ['accept' => $ja, 'reply' => $reactie]);
        app(Tenancy::class)->set($this->school);

        return $antwoord;
    }

    public function test_een_tegenvoorstel_staat_pas_na_akkoord_in_de_agenda(): void
    {
        $this->instellen();
        $aanvraag = $this->aanvraag();

        $oud = $this->voorstel($aanvraag);
        $nieuw = $this->voorstel($aanvraag, '17:00');
        $this->assertSame(0, Training::count());

        // Het vorige voorstel geldt niet meer, en zonder handtekening kom je er niet in.
        $this->get($oud)->assertNotFound();
        $this->get(strtok($nieuw, '?'))->assertForbidden();

        $this->beantwoord($nieuw, true)->assertRedirect();

        $training = Training::sole();
        $this->assertSame('2026-09-16 17:00', $training->starts_at->format('Y-m-d H:i'));
        $this->assertSame('accepted', $aanvraag->refresh()->proposal['status']);
        Notification::assertSentTo($this->eigenaar, VoorstelBeantwoord::class);

        // Nog eens klikken doet niets.
        $this->beantwoord($nieuw, true);
        $this->assertSame(1, Training::count());
    }

    public function test_weigeren_of_een_bezet_moment_plant_niets_in(): void
    {
        $this->instellen();
        $aanvraag = $this->aanvraag();

        $this->beantwoord($this->voorstel($aanvraag), false, 'Alleen op vrijdag');
        $this->actingAs($this->eigenaar)->get('/enrollments')->assertInertia(fn ($page) => $page
            ->where('pending.0.proposal.status', 'declined')->where('pending.0.proposal.reply', 'Alleen op vrijdag'));

        $url = $this->voorstel($aanvraag);
        $this->plan(['date' => '2026-09-16', 'starts_at' => '16:00', 'ends_at' => '17:00']);
        $this->beantwoord($url, true);

        $this->assertSame(1, Training::count());
        $this->assertSame('taken', $aanvraag->refresh()->proposal['status']);

        // Na veertien dagen is de link dood.
        $url = $this->voorstel($aanvraag, '10:00');
        Carbon::setTestNow(now()->addDays(ProposePrivateTraining::DAGEN_GELDIG + 1));
        $this->get($url)->assertForbidden();
    }

    public function test_facturen_nummeren_door_en_verdwijnen_nooit(): void
    {
        $this->instellen();
        $boek = app(InvoiceBook::class);
        [$a, $b] = [Payment::factory()->for($this->school)->create(['player_id' => $this->speler->id, 'amount_cents' => 6000]), Payment::factory()->for($this->school)->create(['player_id' => $this->speler->id, 'amount_cents' => 4500])];

        $this->assertSame('2026-0012', $boek->issue($a)->number);
        $this->assertSame('2026-0012', $boek->issue($a)->number);
        $b->transitionTo(PaymentStatus::Paid);
        $this->assertSame('2026-0013', $boek->current($b)->number);

        // Vervallen: een creditfactuur, en de oude blijft staan.
        $a->transitionTo(PaymentStatus::Cancelled);
        $this->assertNull($boek->current($a));
        $credit = Invoice::where('sequence', 14)->sole();
        $this->assertSame(-6000, $credit->amount_cents);
        $this->assertSame(3, Invoice::count());

        // Een nieuw jaar begint weer bij 1.
        Carbon::setTestNow('2027-01-02 10:00:00');
        $this->assertSame('2027-0001', $boek->issue(Payment::factory()->for($this->school)->create(['player_id' => $this->speler->id, 'amount_cents' => 100]))->number);
    }

    public function test_een_factuur_is_van_de_klant_en_de_eigenaar(): void
    {
        $this->instellen();
        $factuur = app(InvoiceBook::class)->issue(Payment::factory()->for($this->school)->create(['player_id' => $this->speler->id, 'amount_cents' => 6000]));
        $andereSchool = $this->gebruiker(Role::Eigenaar, School::factory()->create());

        foreach ([$this->eigenaar, $this->ouder] as $user) {
            $this->actingAs($user)->get("/facturen/{$factuur->id}")->assertOk()->assertHeader('content-type', 'application/pdf')->assertDownload('factuur-2026-0012.pdf');
        }
        foreach ([$this->trainer, $this->gebruiker(Role::Ouder)] as $user) {
            $this->actingAs($user)->get("/facturen/{$factuur->id}")->assertForbidden();
        }
        app(Tenancy::class)->forget();
        $this->actingAs($andereSchool)->get("/facturen/{$factuur->id}")->assertNotFound();

        $this->actingAs($this->eigenaar)->get('/facturen?search=2026-0012')
            ->assertInertia(fn ($page) => $page->has('invoices', 1)->where('invoices.0.customer', $this->ouder->name));
        $csv = $this->get('/exports/invoices?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-0012', $csv);
        $this->assertStringContainsString($this->ouder->name, $csv);
    }

    public function test_de_eigenaar_stuurt_een_betaalverzoek_eerder_of_maakt_een_factuur(): void
    {
        $this->instellen();
        $this->plan();
        $rekening = Payment::sole();

        $this->actingAs($this->ouder)->post("/payments/{$rekening->id}/betaalverzoek")->assertForbidden();
        $this->actingAs($this->eigenaar)->post("/payments/{$rekening->id}/betaalverzoek")->assertSessionHas('status', 'Het betaalverzoek is verstuurd.');
        Notification::assertSentToTimes($this->ouder, Betaalverzoek::class, 1);

        $this->instellen(facturen: false);
        $this->actingAs($this->eigenaar->fresh())->post("/payments/{$rekening->id}/factuur")->assertRedirect(route('invoices.settings'));
    }

    public function test_de_instellingen_opslaan(): void
    {
        $keuzes = ['pay_after' => true, 'self_booking' => false, 'guest_requests' => true, 'weeks_regular' => 6, 'weeks_new' => '', 'show_phone' => true];
        $this->actingAs($this->eigenaar)->get('/instellingen/privetraining')->assertOk();
        $this->post('/instellingen/privetraining', $keuzes)->assertSessionHasNoErrors();
        $this->assertNull(EnrollmentSettings::for($this->school->refresh())->get('private_lessons')['weeks_new']);

        $gegevens = ['enabled' => true, 'name' => 'Rob', 'address' => 'Dorpsstraat 1', 'city' => '1234 AB Dorp', 'kvk' => '12345678', 'iban' => 'nl02 abna 0123 4567 89', 'start_number' => 5, 'prefix' => 'KR-'];
        $this->get('/facturen/instellingen')->assertOk();
        // Zonder btw-id hoort er een reden op.
        $this->post('/facturen/instellingen', $gegevens)->assertSessionHasErrors('vat_note');
        $this->post('/facturen/instellingen', [...$gegevens, 'vat_note' => 'Vrijgesteld van btw (KOR)'])->assertSessionHasNoErrors();

        $this->school->refresh();
        $this->assertTrue(app(InvoiceBook::class)->isReady($this->school));
        app(Tenancy::class)->set($this->school);
        $factuur = app(InvoiceBook::class)->issue(Payment::factory()->for($this->school)->create(['player_id' => $this->speler->id, 'amount_cents' => 6000]));
        $this->assertSame('KR-2026-0005', $factuur->number);
        $this->assertSame('NL02ABNA0123456789', $factuur->seller['iban']);
    }
}
