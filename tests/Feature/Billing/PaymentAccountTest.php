<?php

namespace Tests\Feature\Billing;

use App\Enums\MandateStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Http\Controllers\Platform\ImpersonationController;
use App\Models\Payment;
use App\Models\PlatformLog;
use App\Models\Player;
use App\Models\School;
use App\Models\User;
use App\Notifications\BeveiligingGewijzigd;
use App\Support\Payments\MollieAccount;
use App\Support\Payments\MollieGateway;
use App\Support\Payments\NotConnectedGateway;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\SchoolGateway;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Api\MollieApiClient;
use Tests\TestCase;

/** Elke school haar eigen Mollie-rekening, en nooit die van een ander. */
class PaymentAccountTest extends TestCase
{
    use RefreshDatabase;

    private const SLEUTEL = 'live_abcdefghijklmnopqrstuvwxyz123456';

    private const ANDER = 'live_zyxwvutsrqponmlkjihgfedcba654321';

    protected School $school;

    protected School $andere;

    protected User $eigenaar;

    /** @var array<string, MollieApiClient> per sleutel de nagebootste rekening */
    protected array $rekeningen = [];

    /** @var list<string> welke sleutels er zijn gebruikt */
    protected array $gebruikt = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        config(['services.mollie.key' => null, 'services.payments.demo' => false]);

        $this->school = School::factory()->create(['name' => 'Eigen']);
        $this->andere = School::factory()->create(['name' => 'Andere']);
        $this->eigenaar = User::factory()->for($this->school)->create();
        $this->eigenaar->assignRole(Role::Eigenaar->value);

        $this->app->instance(MollieAccount::class, new class($this->rekeningen, $this->gebruikt) extends MollieAccount
        {
            public function __construct(private array &$rekeningen, private array &$gebruikt) {}

            public function client(string $key): MollieApiClient
            {
                $this->gebruikt[] = $key;

                return $this->rekeningen[$key] ?? new MockMollieClient([]);
            }

            public function describe(string $key): ?array
            {
                return str_contains($key, 'onbekend') ? null : [
                    'profile_id' => 'pfl_'.substr($key, 5, 6), 'name' => 'Rekening '.substr($key, 5, 3),
                    'live' => str_starts_with($key, 'live_'), 'methods' => ['ideal'],
                ];
            }
        });
        $this->app->forgetInstance(PaymentGateway::class);
    }

    protected function koppel(School $school, string $sleutel): void
    {
        $school->forceFill(['payment_key' => $sleutel, 'payment_profile_id' => 'pfl_'.substr($sleutel, 5, 6), 'payment_profile_name' => 'X', 'payment_live' => true, 'payment_connected_at' => now()])->save();
    }

    protected function betaling(School $school, array $extra = []): Payment
    {
        $speler = Player::factory()->for($school)->create();

        return Payment::factory()->for($school)->create(['player_id' => $speler->id, 'amount_cents' => 6000, 'status' => PaymentStatus::Open, ...$extra]);
    }

    protected function betaald(string $id, int $betaling, int $school): MockResponse
    {
        return MockResponse::ok([
            'resource' => 'payment', 'id' => $id, 'status' => 'paid', 'paidAt' => now()->toIso8601String(), 'method' => 'ideal',
            'amount' => ['currency' => 'EUR', 'value' => '60.00'],
            'metadata' => ['payment_id' => $betaling, 'school_id' => $school], '_links' => (object) [],
        ]);
    }

    public function test_de_eigenaar_koppelt_met_zijn_wachtwoord_en_de_sleutel_komt_nergens_terug(): void
    {
        Notification::fake();
        $tweede = User::factory()->for($this->school)->create();
        $tweede->assignRole(Role::Eigenaar->value);

        $this->actingAs($this->eigenaar)->put('/instellingen/online-betalen', ['key' => self::SLEUTEL, 'password' => 'fout'])->assertSessionHasErrors('password');
        $this->assertNull($this->school->fresh()->payment_key);

        $this->put('/instellingen/online-betalen', ['key' => ' '.self::SLEUTEL.' ', 'password' => 'password'])->assertSessionHasNoErrors();

        $school = $this->school->fresh();
        $this->assertSame(self::SLEUTEL, $school->payment_key);
        $this->assertTrue($school->payment_live);
        $this->assertStringNotContainsString(self::SLEUTEL, (string) DB::table('schools')->where('id', $school->id)->value('payment_key'));
        $this->assertArrayNotHasKey('payment_key', $school->toArray());
        $this->assertStringNotContainsString('abcdefghij', $this->get('/instellingen/online-betalen')->assertOk()->getContent());

        // Alle eigenaren horen het, en het staat in het logboek zonder sleutel.
        Notification::assertSentOnDemandTimes(BeveiligingGewijzigd::class, 2);
        $this->assertStringNotContainsString('live_', PlatformLog::where('action', 'school.payment_account')->sole()->toJson());
    }

    public function test_alleen_de_eigenaar_en_nooit_tijdens_meekijken(): void
    {
        foreach ([Role::Trainer, Role::Ouder] as $rol) {
            $user = User::factory()->for($this->school)->create();
            $user->assignRole($rol->value);
            $this->actingAs($user)->get('/instellingen/online-betalen')->assertForbidden();
            $this->put('/instellingen/online-betalen', ['key' => self::SLEUTEL, 'password' => 'password'])->assertForbidden();
            $this->delete('/instellingen/online-betalen', ['password' => 'password'])->assertForbidden();
        }

        $beheerder = User::factory()->create(['school_id' => null]);
        $beheerder->assignRole(Role::Platformbeheerder->value);
        $this->actingAs($beheerder)->withSession(['auth.password_confirmed_at' => time()])->post('/beheer/gebruikers/'.$this->eigenaar->id.'/bekijken');

        $this->assertTrue(session()->has(ImpersonationController::SESSIE));
        $this->put('/instellingen/online-betalen', ['key' => self::SLEUTEL, 'password' => 'password'])->assertRedirect('/settings/profile');

        $this->assertNull($this->school->fresh()->payment_key);
    }

    public function test_een_verkeerde_sleutel_wordt_geweigerd(): void
    {
        $this->actingAs($this->eigenaar);

        foreach (['', 'abc', 'live_kort', 'live_onbekendonbekendonbekendonbekend'] as $sleutel) {
            $this->put('/instellingen/online-betalen', ['key' => $sleutel, 'password' => 'password'])->assertSessionHasErrors('key');
        }
    }

    public function test_het_geld_gaat_naar_de_rekening_van_de_eigen_school(): void
    {
        $this->koppel($this->school, self::SLEUTEL);
        $this->koppel($this->andere, self::ANDER);
        $betaling = $this->betaling($this->school);

        $this->rekeningen[self::SLEUTEL] = new MockMollieClient([CreatePaymentRequest::class => MockResponse::ok([
            'resource' => 'payment', 'id' => 'tr_1', 'status' => 'open', 'amount' => ['currency' => 'EUR', 'value' => '60.00'],
            'metadata' => (object) [], '_links' => ['checkout' => ['href' => 'https://mollie.test/1', 'type' => 'text/html']],
        ])]);

        app(Tenancy::class)->forSchool($this->andere, fn () => app(PaymentGateway::class)->start($betaling, 'https://x.test', 'https://x.test'));

        $this->assertSame([self::SLEUTEL], $this->gebruikt);
    }

    public function test_zonder_eigen_rekening_geen_online_betaling_ook_niet_als_er_een_gedeelde_sleutel_is(): void
    {
        config(['services.mollie.key' => self::ANDER]);
        $this->rekeningen[self::ANDER] = new MockMollieClient([]);
        $gateway = app(PaymentGateway::class);
        $this->assertInstanceOf(SchoolGateway::class, $gateway);

        $this->assertInstanceOf(NotConnectedGateway::class, $gateway->for($this->school));

        // Wie er al gebruik van maakte houdt hem, tot ze zelf koppelt.
        $this->andere->forceFill(['uses_platform_payments' => true])->save();
        $this->assertInstanceOf(MollieGateway::class, $gateway->for($this->andere));
    }

    public function test_de_openbare_betaalpagina_kijkt_naar_de_school_van_de_rekening(): void
    {
        $this->koppel($this->andere, self::ANDER);
        $this->rekeningen[self::ANDER] = new MockMollieClient([]);
        $open = fn (Payment $p) => $this->get(\URL::temporarySignedRoute('public-pay.show', now()->addDay(), ['payment' => $p->id]));

        $open($this->betaling($this->school))->assertInertia(fn ($page) => $page->where('connected', false));
        $open($this->betaling($this->andere))->assertInertia(fn ($page) => $page->where('connected', true));
    }

    public function test_de_webhook_verwerkt_een_betaling_op_de_eigen_rekening(): void
    {
        $this->koppel($this->school, self::SLEUTEL);
        $betaling = $this->betaling($this->school);
        // Het kenmerk is door een tweede poging overschreven.
        $betaling->forceFill(['external_reference' => 'tr_nieuw'])->save();
        $this->rekeningen[self::SLEUTEL] = new MockMollieClient([GetPaymentRequest::class => $this->betaald('tr_oud', $betaling->id, $this->school->id)]);

        $this->post('/webhooks/mollie?school='.$this->school->id, ['id' => 'tr_oud'])->assertOk();

        $this->assertSame(PaymentStatus::Paid, $betaling->fresh()->status);
    }

    public function test_een_school_kan_met_haar_eigen_rekening_geen_rekening_van_een_ander_voldoen(): void
    {
        $this->koppel($this->school, self::SLEUTEL);
        $this->koppel($this->andere, self::ANDER);
        $slachtoffer = $this->betaling($this->andere);

        // Een betaling op de eigen rekening die zegt van een andere school te zijn.
        $this->rekeningen[self::SLEUTEL] = new MockMollieClient([GetPaymentRequest::class => $this->betaald('tr_vals', $slachtoffer->id, $this->andere->id)]);

        $this->post('/webhooks/mollie?school='.$this->school->id, ['id' => 'tr_vals'])->assertOk();

        $this->assertSame(PaymentStatus::Open, $slachtoffer->fresh()->status);
    }

    public function test_een_andere_rekening_maakt_oude_machtigingen_en_betaallinks_ongeldig(): void
    {
        $this->koppel($this->school, self::SLEUTEL);
        $betaling = $this->betaling($this->school);
        $betaling->forceFill(['external_reference' => 'tr_1', 'checkout_url' => 'https://mollie.test/oud'])->save();
        $speler = Player::withoutSchoolScope()->findOrFail($betaling->player_id);
        $speler->forceFill(['payment_customer_reference' => 'cst_1'])->save();
        $mandaat = $this->eigenaar->mandates()->make(['provider' => 'mollie', 'customer_reference' => 'cst_2', 'mandate_reference' => 'mdt_1', 'status' => MandateStatus::Valid]);
        $mandaat->forceFill(['school_id' => $this->school->id])->save();

        // Een nieuwe sleutel van dezelfde rekening laat alles staan.
        $this->actingAs($this->eigenaar)->put('/instellingen/online-betalen', ['key' => 'live_abcdef'.str_repeat('9', 26), 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertNotNull($betaling->fresh()->checkout_url);

        $this->put('/instellingen/online-betalen', ['key' => self::ANDER, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertNull($betaling->fresh()->checkout_url);
        $this->assertSame('tr_1', $betaling->fresh()->external_reference);
        $this->assertNull(Player::withoutSchoolScope()->find($speler->id)->payment_customer_reference);
        $this->assertSame(MandateStatus::Revoked, $mandaat->fresh()->status);

        $this->delete('/instellingen/online-betalen', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertNull($this->school->fresh()->payment_key);
    }
}
