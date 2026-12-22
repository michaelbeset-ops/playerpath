<?php

namespace Tests\Feature\Security;

use App\Models\School;
use App\Models\User;
use App\Support\Security\TrustedHosts;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_scripts_draaien_alleen_met_de_sleutel_van_dit_verzoek(): void
    {
        $antwoord = $this->get('/login')->assertOk();
        $beleid = $antwoord->headers->get('Content-Security-Policy');

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([^']+)'/", $beleid);
        preg_match("/'nonce-([^']+)'/", $beleid, $treffer);

        // Elk script in de pagina draagt precies die sleutel.
        preg_match_all('/<script\b[^>]*>/', $antwoord->getContent(), $scripts);
        $this->assertNotEmpty($scripts[0]);
        foreach ($scripts[0] as $script) {
            $this->assertStringContainsString('nonce="'.$treffer[1].'"', $script);
        }

        $scriptRegel = collect(explode('; ', $beleid))->first(fn ($r) => str_starts_with($r, 'script-src'));
        $this->assertStringNotContainsString('unsafe', $scriptRegel);
        $this->assertStringContainsString("frame-ancestors 'self'", $beleid);
        $this->assertNotSame($beleid, $this->get('/login')->headers->get('Content-Security-Policy'));
    }

    public function test_alleen_de_aanmeldpagina_mag_in_een_andere_site_staan(): void
    {
        $school = School::factory()->create();

        $antwoord = $this->get('/inschrijven/'.$school->slug)->assertOk()->assertHeaderMissing('X-Frame-Options');

        $this->assertStringContainsString('frame-ancestors *', $antwoord->headers->get('Content-Security-Policy'));
    }

    public function test_wat_je_ingelogd_ziet_bewaart_de_browser_niet(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->for(School::factory())->create();

        $kop = $this->actingAs($user)->get('/settings/profile')->assertOk()->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $kop);
    }

    public function test_uitloggen_wist_de_cache_van_de_browser(): void
    {
        $user = User::factory()->for(School::factory())->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/')->assertHeader('Clear-Site-Data', '"cache"');
        $this->assertGuest();
    }

    public function test_een_vreemde_referer_bepaalt_niet_waar_je_heen_gaat(): void
    {
        $this->withHeader('Referer', 'https://vreemd.example/pagina')
            ->post('/forgot-password', ['email' => 'niemand@voorbeeld.nl'])
            ->assertRedirect('/');
    }

    public function test_alleen_eigen_adressen_worden_vertrouwd(): void
    {
        config(['app.url' => 'https://app.voorbeeld.nl', 'app.domain' => null, 'app.trusted_hosts' => ['extra.voorbeeld.nl']]);

        $past = fn (string $host) => collect(TrustedHosts::patterns())->contains(fn ($p) => preg_match('{'.$p.'}i', $host) === 1);

        $this->assertTrue($past('app.voorbeeld.nl'));
        $this->assertTrue($past('extra.voorbeeld.nl'));
        $this->assertFalse($past('app.voorbeeld.nl.vreemd.example'));
        $this->assertFalse($past('appxvoorbeeld.nl'));
        $this->assertFalse($past('school.voorbeeld.nl'));

        config(['app.domain' => 'voorbeeld.nl']);
        $this->assertTrue($past('school.voorbeeld.nl'));
        $this->assertFalse($past('vreemdvoorbeeld.nl'));
    }
}
