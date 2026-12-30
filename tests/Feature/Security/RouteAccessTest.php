<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Enrollment;
use App\Models\Goal;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\MatchAnalysis;
use App\Models\MediaItem;
use App\Models\Payment;
use App\Models\Player;
use App\Models\Product;
use App\Models\School;
use App\Models\Subscription;
use App\Models\Training;
use App\Models\Trajectory;
use App\Models\User;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Loopt élke route af, ook die er later bijkomt.
 *
 * Wie een route toevoegt en vergeet hem achter de inlog te zetten, of hem een
 * record van een andere school laat openen, krijgt hier een rode test.
 */
class RouteAccessTest extends TestCase
{
    use RefreshDatabase;

    /** Routes die zonder inlog bereikbaar horen te zijn. Hier iets bijzetten is een besluit. */
    private const OPENBAAR = [
        'home', 'help', 'login', 'login.store', 'logout', 'manifest', 'offline', 'schools.find',
        'password.request', 'password.email', 'password.reset', 'password.update',
        'two-factor.login', 'two-factor.login.store',
        'players.shared', 'players.child', 'invitations.accept', 'invitations.activate',
        'enroll.subdomain', 'enroll.show', 'enroll.store', 'enroll.preview',
        'public-pay.show', 'public-pay.pay', 'public-pay.return', 'demo-pay.show', 'demo-pay.complete',
        // Ondertekend, met de sleutel van het voorstel erin.
        'proposal.show', 'proposal.answer',
        'webhooks.mollie',
        // Van Laravel zelf: ondertekend, of zonder inhoud.
        'storage.local', 'storage.local.upload',
    ];

    private const OPENBARE_PADEN = ['up', 'uitnodiging/{token}'];

    public function test_alles_wat_niet_openbaar_is_vraagt_om_een_inlog(): void
    {
        $open = collect(Route::getRoutes())
            ->reject(fn ($r) => in_array($r->getName(), self::OPENBAAR, true) || in_array($r->uri(), self::OPENBARE_PADEN, true))
            ->reject(fn ($r) => str_starts_with($r->uri(), '_'))
            ->reject(fn ($r) => collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && preg_match('/^auth(:|$)/', $m)))
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()->all();

        $this->assertSame([], $open);
    }

    public function test_geen_enkele_route_opent_een_record_van_een_andere_school(): void
    {
        $this->seed(RoleSeeder::class);
        $eigen = School::factory()->create();
        $ander = School::factory()->create();

        $vreemd = app(Tenancy::class)->forSchool($ander, fn () => [
            'player' => Player::factory()->create()->id,
            'group' => Group::factory()->create()->id,
            'training' => Training::factory()->create()->id,
            'product' => Product::factory()->create()->id,
            'payment' => Payment::factory()->create()->id,
            'subscription' => Subscription::factory()->create()->id,
            'enrollment' => Enrollment::factory()->create()->id,
            'invoice' => Invoice::create([
                'number' => '2026-0001', 'year' => 2026, 'sequence' => 1, 'customer_name' => 'Iemand', 'description' => 'Training',
                'amount_cents' => 6000, 'vat_rate' => 21, 'seller' => [], 'issued_on' => '2026-09-01',
            ])->id,
            'trajectory' => Trajectory::create(['player_id' => Player::factory()->create()->id, 'name' => 'Traject', 'starts_on' => '2026-09-01'])->id,
            'analysis' => MatchAnalysis::create(['player_id' => Player::factory()->create()->id, 'opponent' => 'SV', 'played_on' => '2026-09-01'])->id,
            'media' => MediaItem::create([
                'player_id' => Player::factory()->create()->id, 'kind' => 'photo', 'path' => 'media/x.jpg', 'mime' => 'image/jpeg',
                'size' => 1, 'ready_at' => now(), 'expires_on' => now()->addMonth(),
            ])->id,
            'goal' => Goal::factory()->create()->id,
            'user' => User::factory()->for($ander)->create()->id,
        ]);

        // Trajecten aan, anders zegt een 404 niets over de school.
        EnrollmentSettings::save($eigen, ['private_lessons' => ['trajectories' => true]]);

        $getest = 0;

        foreach ([Role::Eigenaar, Role::Trainer, Role::Ouder] as $rol) {
            $user = User::factory()->for($eigen)->create();
            $user->assignRole($rol->value);

            foreach (Route::getRoutes() as $route) {
                $eerste = $route->parameterNames()[0] ?? null;

                if (! isset($vreemd[$eerste]) || in_array($route->getName(), self::OPENBAAR, true)) {
                    continue;
                }

                $adres = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $m[1] === $eerste ? $vreemd[$eerste] : 1, $route->uri());
                $methode = $route->methods()[0];
                $antwoord = $this->actingAs($user)->json($methode, $adres);

                $this->assertContains($antwoord->status(), [403, 404], "{$rol->value}: {$methode} {$adres} gaf {$antwoord->status()}");
                $getest++;
            }
        }

        $this->assertGreaterThan(150, $getest);
    }
}
