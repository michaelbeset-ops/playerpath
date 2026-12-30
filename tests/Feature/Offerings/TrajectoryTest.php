<?php

namespace Tests\Feature\Offerings;

use App\Actions\Platform\DeleteSchool;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Models\Consent;
use App\Models\ConsentDocument;
use App\Models\Group;
use App\Models\MatchAnalysis;
use App\Models\MediaItem;
use App\Models\Player;
use App\Models\Product;
use App\Models\School;
use App\Models\Training;
use App\Models\Trajectory;
use App\Models\User;
use App\Notifications\BeeldenGedeeld;
use App\Notifications\WedstrijdanalyseAangevraagd;
use App\Notifications\WedstrijdanalyseKlaar;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Trajecten: de pagina per klant, wedstrijdanalyses en gedeelde beelden. */
class TrajectoryTest extends TestCase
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
        Storage::fake(MediaItem::DISK);
        Notification::fake();

        $this->school = School::factory()->create();
        $this->eigenaar = $this->gebruiker(Role::Eigenaar);
        $this->trainer = $this->gebruiker(Role::Trainer);
        $this->ouder = $this->gebruiker(Role::Ouder);

        app(Tenancy::class)->set($this->school);
        $this->speler = Player::factory()->for($this->school)->create(['first_name' => 'Sem']);
        $this->speler->guardians()->attach($this->ouder->id);
        $this->prive = Product::factory()->for($this->school)->create(['type' => ProductType::Privetraining, 'amount_cents' => 6000]);

        $this->zetAan();
    }

    protected function gebruiker(Role $rol): User
    {
        $user = User::factory()->for($this->school)->create();
        $user->assignRole($rol->value);

        return $user;
    }

    protected function zetAan(bool $aan = true): void
    {
        EnrollmentSettings::save($this->school, ['private_lessons' => ['trajectories' => $aan]]);
    }

    protected function plan(array $extra = [])
    {
        $antwoord = $this->actingAs($this->eigenaar)->post('/privetraining/inplannen', [
            'player_id' => $this->speler->id, 'product_id' => $this->prive->id, 'date' => '2026-09-10',
            'starts_at' => '16:00', 'ends_at' => '17:00', 'weeks' => 1, 'user_id' => $this->trainer->id, ...$extra,
        ]);
        app(Tenancy::class)->set($this->school);

        return $antwoord;
    }

    protected function beeld(array $extra = []): MediaItem
    {
        $pad = "media/{$this->school->id}/{$this->speler->id}/".uniqid().'.jpg';
        Storage::disk(MediaItem::DISK)->put($pad, '0123456789');

        return MediaItem::create([
            'player_id' => $this->speler->id, 'kind' => 'photo', 'path' => $pad, 'mime' => 'image/jpeg', 'size' => 10,
            'ready_at' => now(), 'expires_on' => '2027-01-01', ...$extra,
        ]);
    }

    public function test_uit_is_echt_dicht(): void
    {
        $beeld = $this->beeld();
        $this->zetAan(false);

        foreach (['/trajecten', "/players/{$this->speler->id}/traject", "/beelden/{$beeld->id}"] as $adres) {
            $this->actingAs($this->eigenaar)->get($adres)->assertNotFound();
        }
        $this->assertNotContains('/trajecten', $this->navHrefs($this->inertiaProps($this->actingAs($this->eigenaar)->get('/dashboard'))['nav']));
    }

    public function test_een_reeks_inplannen_wordt_een_traject_en_een_losse_training_kan_erbij(): void
    {
        $this->plan(['weeks' => 10, 'trajectory' => 'new', 'trajectory_name' => 'Traject van 10 weken', 'trajectory_goal' => 'Hoge ballen'])
            ->assertSessionHasNoErrors();

        $traject = Trajectory::sole();
        $this->assertSame(10, $traject->trainings()->count());
        $this->assertSame('2026-11-12', $traject->ends_on->toDateString());

        $this->plan(['date' => '2026-11-20', 'trajectory' => 'current'])->assertSessionHasNoErrors();
        $this->assertSame(11, $traject->trainings()->count());
        $this->assertSame('2026-11-20', $traject->fresh()->ends_on->toDateString());

        $this->plan(['date' => '2026-11-21', 'trajectory' => 'none']);
        $this->assertSame(11, $traject->trainings()->count());

        // Zonder naam geen half traject met wel tien trainingen.
        $aantal = Training::count();
        $this->plan(['date' => '2026-12-01', 'trajectory' => 'new', 'trajectory_name' => ''])->assertSessionHasErrors('trajectory_name');
        $this->assertSame($aantal, Training::count());
    }

    public function test_een_los_begonnen_traject_neemt_de_trainingen_uit_de_periode_mee(): void
    {
        $this->plan(['weeks' => 3]);

        $this->actingAs($this->trainer)->post("/players/{$this->speler->id}/trajecten", [
            'name' => 'Voorjaar', 'starts_on' => '2026-09-07', 'ends_on' => '2026-09-18',
        ])->assertRedirect("/players/{$this->speler->id}/traject")->assertSessionHasNoErrors();

        app(Tenancy::class)->set($this->school);
        $this->assertSame(2, Trajectory::sole()->trainings()->count());
    }

    public function test_school_en_ouder_zien_de_voortgang_en_een_ander_gezin_niet(): void
    {
        $this->plan(['weeks' => 4, 'trajectory' => 'new', 'trajectory_name' => 'Vier weken']);
        Carbon::setTestNow('2026-09-18 10:00:00');

        foreach ([$this->eigenaar, $this->trainer, $this->ouder] as $wie) {
            $props = $this->inertiaProps($this->actingAs($wie)->get("/players/{$this->speler->id}/traject")->assertOk());
            $this->assertSame([2, 4], [$props['trajectory']['done'], $props['trajectory']['total']]);
            $this->assertSame($wie !== $this->ouder, $props['can']['manage']);
            $this->assertContains('/trajecten', $this->navHrefs($this->inertiaProps($this->actingAs($wie)->get('/dashboard'))['nav']));
        }

        $this->actingAs($this->ouder)->get('/trajecten')->assertRedirect("/players/{$this->speler->id}/traject");

        $ander = $this->gebruiker(Role::Ouder);
        $this->actingAs($ander)->get("/players/{$this->speler->id}/traject")->assertForbidden();
        $this->assertNotContains('/trajecten', $this->navHrefs($this->inertiaProps($this->actingAs($ander)->get('/dashboard'))['nav']));
    }

    public function test_afronden_kan_terug_en_alleen_de_eigenaar_verwijdert(): void
    {
        $this->plan(['trajectory' => 'new', 'trajectory_name' => 'Kort']);
        $traject = Trajectory::sole();

        $this->actingAs($this->ouder)->patch("/trajecten/{$traject->id}", ['completed' => true])->assertForbidden();
        $this->actingAs($this->trainer)->patch("/trajecten/{$traject->id}", ['completed' => true]);
        $this->assertNotNull($traject->fresh()->completed_at);
        $this->actingAs($this->trainer)->patch("/trajecten/{$traject->id}", ['completed' => false]);
        $this->assertNull($traject->fresh()->completed_at);

        $this->actingAs($this->trainer)->delete("/trajecten/{$traject->id}")->assertForbidden();
        $this->actingAs($this->eigenaar)->delete("/trajecten/{$traject->id}")->assertRedirect();
        app(Tenancy::class)->set($this->school);
        $this->assertSame(1, Training::count());
    }

    public function test_een_trainer_ziet_de_klant_die_hij_prive_traint_en_verder_niemand(): void
    {
        $ander = Player::factory()->for($this->school)->create();
        $groep = Group::factory()->for($this->school)->create();
        Training::factory()->for($this->school)->create(['group_id' => $groep->id])->trainers()->attach($this->trainer, ['school_id' => $this->school->id]);

        $this->actingAs($this->trainer)->get("/players/{$this->speler->id}/traject")->assertForbidden();
        $this->plan();
        $this->actingAs($this->trainer)->get("/players/{$this->speler->id}/traject")->assertOk();
        $this->actingAs($this->trainer)->get("/players/{$ander->id}/traject")->assertForbidden();
    }

    public function test_een_klant_vraagt_een_analyse_aan_en_krijgt_hem_terug(): void
    {
        $this->plan(['trajectory' => 'new', 'trajectory_name' => 'Traject']);
        $adres = "/players/{$this->speler->id}/wedstrijdanalyses";
        $wedstrijd = ['opponent' => 'SV Noord', 'played_on' => '2026-09-05', 'video_url' => 'https://voorbeeld.nl/x', 'question' => 'Uitkomen?'];

        $this->actingAs($this->ouder)->post($adres, [...$wedstrijd, 'video_url' => 'javascript:alert(1)'])->assertSessionHasErrors('video_url');
        $this->actingAs($this->ouder)->post($adres, [...$wedstrijd, 'analysis' => 'Zelf geschreven'])->assertSessionHasErrors('analysis');
        $this->actingAs($this->gebruiker(Role::Ouder))->post($adres, $wedstrijd)->assertForbidden();
        $this->actingAs($this->ouder)->post($adres, $wedstrijd)->assertSessionHasNoErrors();

        app(Tenancy::class)->set($this->school);
        $analyse = MatchAnalysis::sole();
        $this->assertSame(Trajectory::sole()->id, $analyse->trajectory_id);
        Notification::assertSentTo([$this->eigenaar, $this->trainer], WedstrijdanalyseAangevraagd::class);

        $signaal = collect($this->inertiaProps($this->actingAs($this->eigenaar)->get('/dashboard'))['attention'])->firstWhere('key', 'match_analyses');
        $this->assertSame('Sem wacht op een wedstrijdanalyse', $signaal['title']);

        $this->actingAs($this->ouder)->patch("/wedstrijdanalyses/{$analyse->id}", ['analysis' => 'x'])->assertForbidden();
        $this->actingAs($this->trainer)->patch("/wedstrijdanalyses/{$analyse->id}", ['analysis' => 'Goed gekeept.'])->assertSessionHasNoErrors();
        $this->actingAs($this->trainer)->patch("/wedstrijdanalyses/{$analyse->id}", ['analysis' => 'Goed gekeept!']);
        Notification::assertSentToTimes($this->ouder, WedstrijdanalyseKlaar::class, 1);

        // Wat de trainer schreef haalt een ouder niet meer weg.
        $this->actingAs($this->ouder)->delete("/wedstrijdanalyses/{$analyse->id}")->assertForbidden();
    }

    public function test_een_foto_wordt_verkleind_en_is_alleen_voor_dit_gezin(): void
    {
        $adres = "/players/{$this->speler->id}/beelden";
        $foto = fn () => ['kind' => 'photo', 'file' => UploadedFile::fake()->image('x.jpg', 3000, 1500), 'caption' => 'Duik'];

        $this->actingAs($this->ouder)->postJson($adres, $foto())->assertForbidden();
        $this->actingAs($this->trainer)->postJson($adres, $foto())->assertCreated();
        $this->actingAs($this->trainer)->postJson($adres, $foto())->assertCreated();
        $this->actingAs($this->trainer)->postJson($adres, ['kind' => 'photo', 'file' => UploadedFile::fake()->create('x.jpg', 5)])->assertUnprocessable();
        Notification::assertSentToTimes($this->ouder, BeeldenGedeeld::class, 1);

        app(Tenancy::class)->set($this->school);
        $beeld = MediaItem::first();
        $this->assertSame(1600, getimagesize(Storage::disk(MediaItem::DISK)->path($beeld->path))[0]);
        $this->assertSame('2027-03-07', $beeld->expires_on->toDateString());

        $this->actingAs($this->ouder)->get("/beelden/{$beeld->id}")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $bewaren = (string) $this->actingAs($this->ouder)->get("/beelden/{$beeld->id}")->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $bewaren);
        $this->assertStringContainsString('no-store', $bewaren);
        $this->assertStringContainsString('attachment', $this->actingAs($this->ouder)->get("/beelden/{$beeld->id}/download")->headers->get('Content-Disposition'));
        $this->actingAs($this->gebruiker(Role::Ouder))->get("/beelden/{$beeld->id}")->assertForbidden();
        auth()->logout();
        $this->get("/beelden/{$beeld->id}")->assertRedirect('/login');
    }

    public function test_een_video_komt_in_stukken_binnen_en_dubbele_stukken_tellen_niet(): void
    {
        $inhoud = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat('v', 5000);
        $stukken = [substr($inhoud, 0, 3000), substr($inhoud, 3000)];
        $start = fn (int $grootte) => $this->actingAs($this->trainer)->postJson("/players/{$this->speler->id}/beelden", ['kind' => 'video', 'size' => $grootte]);
        $stuur = fn (int $id, int $vanaf, string $deel) => $this->postJson("/beelden/{$id}/deel", ['offset' => $vanaf, 'chunk' => UploadedFile::fake()->createWithContent('deel', $deel)]);

        $start(300 * 1024 * 1024)->assertUnprocessable();
        $id = $start(strlen($inhoud))->assertCreated()->json('id');

        $stuur($id, 0, $stukken[0])->assertExactJson(['received' => 3000]);
        $stuur($id, 0, $stukken[0])->assertExactJson(['received' => 3000]);
        $this->postJson("/beelden/{$id}/klaar")->assertUnprocessable();
        $this->get("/beelden/{$id}")->assertNotFound();
        $stuur($id, 3000, $stukken[1].'te veel')->assertExactJson(['received' => 3000]);
        $this->actingAs($this->eigenaar)->postJson("/beelden/{$id}/deel")->assertForbidden();
        $this->actingAs($this->trainer);
        $stuur($id, 3000, $stukken[1])->assertExactJson(['received' => strlen($inhoud)]);
        $this->postJson("/beelden/{$id}/klaar")->assertOk();
        $stuur($id, 0, 'x')->assertForbidden();

        // Vooruitspoelen vraagt om een stukje, niet om het hele bestand.
        $this->actingAs($this->ouder)->get("/beelden/{$id}", ['Range' => 'bytes=0-9'])
            ->assertStatus(206)->assertHeader('Content-Length', 10)->assertHeader('Content-Type', 'video/mp4');

        // Iets anders dat zich voordoet als video gaat meteen weg.
        $html = '<html><script>alert(1)</script></html>';
        $nep = $start(strlen($html))->json('id');
        $stuur($nep, 0, $html);
        $this->postJson("/beelden/{$nep}/klaar")->assertUnprocessable();
        $this->assertDatabaseMissing('media_items', ['id' => $nep]);
    }

    public function test_de_school_ziet_of_er_toestemming_voor_beeld_is(): void
    {
        $toestemming = fn () => $this->inertiaProps($this->actingAs($this->eigenaar)->get("/players/{$this->speler->id}/traject")->assertOk())['photoConsent'];
        $this->assertFalse($toestemming());

        app(Tenancy::class)->set($this->school);
        $document = ConsentDocument::put('beeldrecht', 'Foto en video', 'Wij maken foto’s.', true);
        Consent::create([
            'user_id' => $this->ouder->id, 'player_id' => $this->speler->id, 'consent_document_id' => $document->id,
            'version' => 1, 'accepted_at' => now(),
        ]);
        $this->assertTrue($toestemming());
    }

    public function test_beelden_verdwijnen_na_de_termijn_en_met_de_speler_en_de_school(): void
    {
        $schijf = Storage::disk(MediaItem::DISK);
        $verlopen = $this->beeld(['expires_on' => '2026-09-06']);
        $vandaag = $this->beeld(['expires_on' => '2026-09-07']);
        $blijven = $this->beeld(['ready_at' => null]);
        $blijven->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->actingAs($this->ouder)->get("/beelden/{$verlopen->id}")->assertNotFound();
        $this->actingAs($this->ouder)->get("/beelden/{$vandaag->id}")->assertOk();

        app(Tenancy::class)->forget();
        $this->artisan('media:prune')->assertSuccessful();
        app(Tenancy::class)->set($this->school);
        $this->assertSame([$vandaag->id], MediaItem::pluck('id')->all());
        $schijf->assertMissing([$verlopen->path, $blijven->path]);
        $schijf->assertExists($vandaag->path);

        $this->actingAs($this->ouder)->delete("/beelden/{$vandaag->id}")->assertRedirect();
        $schijf->assertMissing($vandaag->path);

        app(Tenancy::class)->set($this->school);
        $een = $this->beeld();
        $this->speler->delete();
        $schijf->assertMissing($een->path);

        $this->speler = Player::factory()->for($this->school)->create();
        $twee = $this->beeld();
        app(DeleteSchool::class)->handle($this->school);
        $schijf->assertMissing($twee->path);
    }
}
