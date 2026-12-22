<?php

namespace Tests\Feature\Enrollments;

use App\Http\Middleware\ValidateCsrfTokens;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * Het inschrijfformulier ingesloten op de site van de school (een iframe).
 *
 * Daar bewaart de browser onze cookie niet, dus er is geen sessie en geen
 * CSRF-token. Zonder sessie mag het formulier toch worden verstuurd. Wat de
 * server dan antwoordt staat in EnrollmentTest.
 */
class EmbeddedEnrollmentTest extends TestCase
{
    private function verzoek(string $route, bool $metCookie): Request
    {
        $request = Request::create('/inschrijven/school', 'POST');

        if ($metCookie) {
            $request->cookies->set(config('session.cookie'), 'iets');
        }

        $request->setRouteResolver(fn () => (new Route('POST', 'inschrijven/{school}', []))->name($route));

        return $request;
    }

    public function test_alleen_het_formulier_zonder_sessie_is_vrij_van_csrf(): void
    {
        $this->assertTrue(ValidateCsrfTokens::anoniemFormulier($this->verzoek('enroll.store', false)));
        $this->assertTrue(ValidateCsrfTokens::anoniemFormulier($this->verzoek('enroll.preview', false)));

        // Met een sessie (ook een ingelogde ouder): gewoon de controle.
        $this->assertFalse(ValidateCsrfTokens::anoniemFormulier($this->verzoek('enroll.store', true)));
        $this->assertFalse(ValidateCsrfTokens::anoniemFormulier($this->verzoek('enroll.preview', true)));

        // Andere routes nooit.
        $this->assertFalse(ValidateCsrfTokens::anoniemFormulier($this->verzoek('login.store', false)));
        $this->assertFalse(ValidateCsrfTokens::anoniemFormulier($this->verzoek('players.child-link.store', false)));
    }

    public function test_de_vervangende_middleware_zit_in_de_web_groep(): void
    {
        $groep = app(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['web'];

        $this->assertContains(ValidateCsrfTokens::class, $groep);
        $this->assertNotContains(ValidateCsrfToken::class, $groep);
    }
}
