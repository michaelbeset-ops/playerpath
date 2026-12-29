<?php

namespace Tests\Feature\Offerings;

use App\Enums\EnrollmentStatus;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Models\Consent;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\PaymentOption;
use App\Models\Player;
use App\Models\Product;
use App\Models\School;
use App\Models\Slot;
use App\Models\Training;
use App\Models\User;
use App\Notifications\InschrijvingGoedgekeurd;
use App\Notifications\NieuweInschrijving;
use App\Notifications\PrivetrainingIngepland;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Een privétraining aanvragen zonder moment: de ouder vraagt, de school belt
 * en zet de training daarna zelf in de agenda.
 */
class PrivateTrainingRequestTest extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected User $eigenaar;

    protected User $trainer;

    protected Product $prive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->school = School::factory()->create(['slug' => 'keepersschool-rob']);
        $this->eigenaar = User::factory()->for($this->school)->create();
        $this->eigenaar->assignRole(Role::Eigenaar->value);
        $this->trainer = User::factory()->for($this->school)->create(['name' => 'Piet Trainer']);
        $this->trainer->assignRole(Role::Trainer->value);

        app(Tenancy::class)->set($this->school);
        $this->prive = Product::factory()->for($this->school)->create([
            'name' => 'Privétraining',
            'type' => ProductType::Privetraining,
            'amount_cents' => 4500,
        ]);
        app(Tenancy::class)->forget();

        Notification::fake();
    }

    /** @return array<string, mixed> */
    protected function formulier(array $overschrijf = []): array
    {
        return array_merge([
            'children' => [[
                'first_name' => 'Sem',
                'last_name' => 'de Vries',
                'date_of_birth' => now()->subYears(10)->toDateString(),
                'position' => 'keeper',
                'product_id' => $this->prive->id,
                'payment_option_id' => PaymentOption::withoutSchoolScope()->where('product_id', $this->prive->id)->value('id'),
            ]],
            'guardian_name' => 'Marieke de Vries',
            'guardian_email' => 'marieke@voorbeeld.nl',
            'guardian_phone' => '0612345678',
            'password' => 'wachtwoord123',
            'payment_method' => 'cash',
            'preferred_dates' => [now()->addWeeks(2)->toDateString(), now()->addWeek()->toDateString()],
            'preferred_dayparts' => ['middag'],
        ], $overschrijf);
    }

    protected function aanvraag(): Enrollment
    {
        $this->post('/inschrijven/keepersschool-rob', $this->formulier())->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        return Enrollment::firstOrFail();
    }

    /** @return array<string, mixed> */
    protected function afspraak(array $overschrijf = []): array
    {
        return array_merge([
            'date' => now()->addWeeks(4)->toDateString(),
            'starts_at' => '15:00',
            'ends_at' => '16:00',
            'user_id' => $this->trainer->id,
            'location_id' => null,
        ], $overschrijf);
    }

    protected function planIn(Enrollment $aanvraag, array $overschrijf = [])
    {
        return $this->actingAs($this->eigenaar)->post("/enrollments/{$aanvraag->id}/inplannen", $this->afspraak($overschrijf));
    }

    public function test_een_aanvraag_wacht_op_de_school_ook_bij_automatisch_goedkeuren(): void
    {
        EnrollmentSettings::save($this->school, ['approval' => 'automatic']);
        $this->assertFalse(EnrollmentSettings::for($this->school->refresh())->approvesManually());

        $aanvraag = $this->aanvraag();

        $this->assertSame(EnrollmentStatus::AwaitingApproval, $aanvraag->status);
        $this->assertSame(
            [now()->addWeek()->toDateString(), now()->addWeeks(2)->toDateString()],
            array_map(fn ($dag) => $dag->toDateString(), $aanvraag->preferredDates()),
        );
        $this->assertSame('middag', $aanvraag->preferredDayparts());
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, Training::count());

        Notification::assertSentTo($this->eigenaar, NieuweInschrijving::class, fn ($melding) => $melding->toArray($this->eigenaar)['title'] === 'Aanvraag privétraining: Sem de Vries'
            && str_contains($melding->toMail($this->eigenaar)->subject, 'Aanvraag privétraining')
            && str_contains(implode(' ', $melding->toMail($this->eigenaar)->introLines), now()->addWeek()->translatedFormat('l j F').' of '));

        $this->actingAs($this->eigenaar)->get('/enrollments')->assertInertia(fn ($page) => $page
            ->where('pending.0.can_plan', true)
            ->where('pending.0.can_approve', false)
            ->where('pending.0.guardian_phone', '0612345678')
            ->where('pending.0.planned', null)
            ->where('pending.0.details', null)
            ->where('pending.0.preferred.dates.0.value', now()->addWeek()->toDateString())
            ->count('trainers', 2));
    }

    public function test_zonder_telefoonnummer_kan_de_school_niet_bellen(): void
    {
        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['guardian_phone' => '']))
            ->assertSessionHasErrors('guardian_phone');
    }

    public function test_een_aanvraag_kiest_dagen_uit_de_agenda(): void
    {
        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['preferred_dates' => []]))
            ->assertSessionHasErrors('preferred_dates');
        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['preferred_dates' => [now()->subDay()->toDateString()]]))
            ->assertSessionHasErrors('preferred_dates.0');
        $this->post('/inschrijven/keepersschool-rob', $this->formulier(['preferred_dayparts' => ['nacht']]))
            ->assertSessionHasErrors('preferred_dayparts.0');
    }

    public function test_een_aanvraag_vraagt_en_bewaart_geen_toestemmingen_of_medische_gegevens(): void
    {
        $formulier = $this->formulier(['consents' => ['avg', 'beeldrecht']]);
        $formulier['children'][0]['details'] = ['medisch' => 'Pinda-allergie', 'niveau' => 'JO11-2'];

        $this->post('/inschrijven/keepersschool-rob', $formulier)->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        $this->assertSame(0, Consent::count());
        $this->assertArrayNotHasKey('medisch', Enrollment::sole()->details);
        $this->assertSame('JO11-2', Enrollment::sole()->details['niveau']);
    }

    public function test_een_gewone_inschrijving_vraagt_de_toestemming_nog_wel(): void
    {
        app(Tenancy::class)->set($this->school);
        $blok = Product::factory()->for($this->school)->blok(capaciteit: 10)->create();
        $formulier = $this->formulier();
        $formulier['children'][] = [...$formulier['children'][0], 'first_name' => 'Liam', 'product_id' => $blok->id, 'payment_option_id' => $blok->paymentOptions()->value('id')];
        app(Tenancy::class)->forget();

        // Ook als er een aanvraag naast staat: het blok is een echte inschrijving.
        $this->post('/inschrijven/keepersschool-rob', $formulier)->assertSessionHasErrors('consents');
    }

    public function test_inplannen_zet_de_training_in_de_agenda_en_opent_de_rekening(): void
    {
        $aanvraag = $this->aanvraag();
        $ouder = $aanvraag->guardian;

        $this->planIn($aanvraag)->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        $training = Training::sole();
        $this->assertSame(now()->addWeeks(4)->toDateString().' 15:00', $training->starts_at->format('Y-m-d H:i'));
        $this->assertSame([$this->trainer->id], $training->trainers->pluck('id')->all());
        $this->assertSame([$aanvraag->player_id], $training->expectedPlayers()->pluck('id')->all());

        $this->assertSame(EnrollmentStatus::AwaitingPayment, $aanvraag->refresh()->status);
        $this->assertSame(4500, (int) Payment::sole()->amount_cents);

        // Eén bericht, met de afspraak en het bedrag erin.
        Notification::assertSentToTimes($ouder, PrivetrainingIngepland::class, 1);
        Notification::assertNotSentTo($ouder, InschrijvingGoedgekeurd::class);
        Notification::assertSentTo($ouder, PrivetrainingIngepland::class, fn ($melding) => $melding->payment?->amount_cents === 4500
            && str_contains(implode(' ', $melding->toMail($ouder)->introLines), '15:00 tot 16:00'));

        // De ouder ziet hem, de trainer ook.
        $this->actingAs($ouder)->get("/trainings/{$training->id}")->assertOk();
        $this->actingAs($this->trainer)->get("/trainings/{$training->id}")->assertOk();
    }

    public function test_dezelfde_aanvraag_wordt_geen_twee_trainingen(): void
    {
        $aanvraag = $this->aanvraag();

        $this->planIn($aanvraag)->assertSessionHasNoErrors();
        $this->planIn($aanvraag)->assertSessionHasErrors('enrollment');

        app(Tenancy::class)->set($this->school);
        $this->assertSame(1, Training::count());
        $this->assertSame(1, Payment::count());
    }

    public function test_een_teruggedraaide_afspraak_is_opnieuw_in_te_plannen_zonder_tweede_rekening(): void
    {
        $aanvraag = $this->aanvraag();
        $this->planIn($aanvraag);
        app(Tenancy::class)->set($this->school);

        $this->actingAs($this->eigenaar)->delete("/aanbod/{$this->prive->id}/momenten/".Slot::sole()->id)->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        // Geen vrij moment in de shop: het uur was een afspraak met dit gezin.
        $this->assertSame(0, Slot::count());
        $this->assertSame(0, Training::count());

        $this->planIn($aanvraag, ['starts_at' => '17:00', 'ends_at' => '18:00'])->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);
        $this->assertSame('17:00', Training::sole()->starts_at->format('H:i'));
        $this->assertSame(1, Payment::count());
    }

    public function test_annuleren_haalt_de_training_uit_de_agenda(): void
    {
        $aanvraag = $this->aanvraag();
        $this->planIn($aanvraag);

        $this->actingAs($this->eigenaar)->post("/enrollments/{$aanvraag->id}/annuleren")->assertSessionHasNoErrors();
        app(Tenancy::class)->set($this->school);

        $this->assertSame(EnrollmentStatus::Cancelled, $aanvraag->refresh()->status);
        $this->assertSame(0, Training::count());
        $this->assertSame(0, Slot::count());
    }

    public function test_alleen_de_eigenaar_van_deze_school_plant_in_met_eigen_mensen(): void
    {
        $aanvraag = $this->aanvraag();
        $ouder = $aanvraag->guardian;

        $andere = School::factory()->create();
        $vreemde = User::factory()->for($andere)->create();
        $vreemde->assignRole(Role::Eigenaar->value);
        // De school komt uit het account, niet uit wat de test had klaarstaan.
        app(Tenancy::class)->forget();
        $this->actingAs($vreemde)->post("/enrollments/{$aanvraag->id}/inplannen", $this->afspraak())->assertNotFound();
        app(Tenancy::class)->forget();

        $this->actingAs($this->trainer)->post("/enrollments/{$aanvraag->id}/inplannen", $this->afspraak())->assertForbidden();
        $this->actingAs($ouder)->post("/enrollments/{$aanvraag->id}/inplannen", $this->afspraak())->assertForbidden();

        $this->planIn($aanvraag, ['user_id' => $vreemde->id])->assertSessionHasErrors('user_id');
        $this->planIn($aanvraag, ['date' => now()->subDay()->toDateString()])->assertSessionHasErrors('date');

        app(Tenancy::class)->set($this->school);
        $this->assertSame(0, Training::count());
    }

    public function test_een_gewone_inschrijving_is_niet_in_te_plannen(): void
    {
        app(Tenancy::class)->set($this->school);
        $blok = Product::factory()->for($this->school)->blok(capaciteit: 10)->create();
        $speler = Player::factory()->for($this->school)->create();
        $gewoon = Enrollment::factory()->for($this->school)->create(['product_id' => $blok->id]);
        $gewoon->forceFill(['player_id' => $speler->id, 'status' => EnrollmentStatus::AwaitingApproval])->save();

        $this->planIn($gewoon)->assertSessionHasErrors('enrollment');
        app(Tenancy::class)->set($this->school);
        $this->assertSame(0, Slot::count());
    }
}
