<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Player;
use App\Models\School;
use App\Models\User;
use App\Rules\ReasonableImageSize;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;
use ZipArchive;

class FilesTest extends TestCase
{
    use RefreshDatabase;

    private User $eigenaar;

    private Player $speler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $school = School::factory()->create();
        $this->eigenaar = User::factory()->for($school)->create();
        $this->eigenaar->assignRole(Role::Eigenaar->value);
        app(Tenancy::class)->set($school);
        $this->speler = Player::factory()->for($school)->create(['first_name' => '=1+1', 'last_name' => '@SUM(A1)']);
    }

    public function test_een_naam_wordt_in_excel_nooit_een_formule(): void
    {
        $pad = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($pad, $this->actingAs($this->eigenaar)->get('/exports/players?format=xlsx')->assertOk()->streamedContent());

        $zip = new ZipArchive;
        $zip->open($pad);
        $blad = $zip->getFromName('xl/worksheets/sheet1.xml');
        $alles = $blad.$zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        unlink($pad);

        $this->assertStringContainsString('=1+1', $alles);
        $this->assertStringNotContainsString('<f>', $blad);
    }

    public function test_en_in_csv_ook_niet(): void
    {
        $csv = $this->actingAs($this->eigenaar)->get('/exports/players?format=csv')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertDoesNotMatchRegularExpression('/(^|;)"?[=@]/m', $csv);
    }

    public function test_een_onleesbare_foto_wordt_niet_bewaard(): void
    {
        Storage::fake('public');

        // Een geldige kop, maar geen plaatje erachter.
        $nep = UploadedFile::fake()->createWithContent('foto.png', substr((string) UploadedFile::fake()->image('f.png', 300, 300)->getContent(), 0, 40).'<script>alert(1)</script>');

        $this->actingAs($this->eigenaar)->post("/players/{$this->speler->id}/photo", ['photo' => $nep])->assertSessionHasErrors('photo');
        $this->assertNull($this->speler->refresh()->photo_path);
    }

    public function test_een_afbeelding_met_veel_te_veel_pixels_wordt_geweigerd(): void
    {
        // Alleen de kop van een png van 30.000 bij 30.000.
        $kop = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 30000, 30000)."\x08\x02\x00\x00\x00";
        $kop .= pack('N', crc32(substr($kop, 12)));

        $goed = fn (UploadedFile $f) => Validator::make(['photo' => $f], ['photo' => new ReasonableImageSize])->passes();

        $this->assertFalse($goed(UploadedFile::fake()->createWithContent('groot.png', $kop)));
        $this->assertTrue($goed(UploadedFile::fake()->image('gewoon.png', 400, 400)));
    }
}
