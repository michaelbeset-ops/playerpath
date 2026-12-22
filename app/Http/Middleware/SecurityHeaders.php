<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kopteksten die de browser vertellen wat hij níét moet doen.
 *
 * Geen van deze regels vervangt de beveiliging in de app zelf; ze vangen de
 * gevallen op waarin er tóch iets misgaat. Daarom zitten ze hier en niet in
 * een configuratiebestand van de webserver: zo staan ze in de code, gaan ze
 * mee naar elke omgeving, en staat er een test op.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Eén willekeurige sleutel per verzoek, vóór de pagina gemaakt wordt:
        // @vite, @routes en het blokje in app.blade.php krijgen hem mee, en de
        // CSP hieronder laat alleen scripts met die sleutel toe.
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        // De app mag niet in een iframe van iemand anders staan: dat is hoe
        // clickjacking werkt - een onzichtbare knop over die van jou heen.
        //
        // Eén uitzondering: de aanmeldpagina. Die is bedoeld om op de eigen
        // website van de school te zetten, en daar staat niets achter een
        // sessie - geen inlog, geen gegevens van anderen, alleen een formulier
        // dat een inschrijving oplevert. Clickjacking valt daar niets mee te
        // winnen, en zonder deze uitzondering blijft het iframe leeg.
        $inTeBedden = $request->routeIs('enroll.*');

        if (! $inTeBedden) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        // De foutpagina van Laravel zelf (alleen met debug aan) leunt op losse
        // scripts; die laten we heel. Op productie staat debug uit.
        if (! (config('app.debug') && $response->getStatusCode() >= 500)) {
            $response->headers->set('Content-Security-Policy', self::policy($nonce, $inTeBedden));
        }

        // Een venster dat ons opent of dat wij openen krijgt geen greep op dit
        // venster.
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // Geen gokwerk over bestandstypen. Een geüpload "logo" dat stiekem
        // JavaScript is, wordt dan niet alsnog uitgevoerd.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Bij het doorklikken naar buiten alleen het domein meesturen, niet het
        // volledige adres: een deel-link van een spelerskaart hoort niet in de
        // logs van een vreemde site te belanden.
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // We vragen nergens om camera, microfoon of locatie.
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), interest-cohort=()');

        $this->keepNoCopy($request, $response);

        // HSTS alleen op productie én alleen over https. Lokaal zou dit je
        // browser dwingen om playerpath.test over https te openen, en dat
        // krijg je er maanden niet meer uit.
        if (app()->environment('production') && $request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * De Content-Security-Policy.
     *
     * Het slot zit op scripts: alleen van de eigen site, met de sleutel van dit
     * verzoek. Een ingetypte naam met een stukje script erin draait dan niet,
     * ook niet als er ergens een escape vergeten wordt. Stijlen mogen inline,
     * want Vue en de merkkleur zetten ze in de pagina.
     *
     * Komt er een nieuwe externe bron bij, dan hoort hij hier te staan; anders
     * blokkeert de browser hem stilzwijgend.
     */
    public static function policy(string $nonce, bool $embeddable = false): string
    {
        $scripts = ["'self'", "'nonce-{$nonce}'"];
        $verbindingen = ["'self'"];
        $stijlen = ["'self'", "'unsafe-inline'", 'https://fonts.bunny.net'];
        // Uploads staan op het adres uit APP_URL; op een subdomein van een
        // school is dat een andere host dan de pagina.
        $beelden = ["'self'", 'data:', 'blob:', self::origin((string) config('app.url'))];

        // Lokaal met `npm run dev`: de Vite-server staat op een eigen poort.
        if (($vite = self::viteServer()) !== null) {
            $scripts[] = $stijlen[] = $beelden[] = $verbindingen[] = $vite;
            $verbindingen[] = preg_replace('/^http/', 'ws', $vite);
        }

        return implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', $scripts),
            'style-src '.implode(' ', $stijlen),
            'img-src '.implode(' ', array_filter($beelden)),
            "font-src 'self' data: https://fonts.bunny.net",
            'connect-src '.implode(' ', $verbindingen),
            "worker-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            'frame-ancestors '.($embeddable ? '*' : "'self'"),
        ]);
    }

    /**
     * Wat iemand ingelogd ziet, bewaart de browser niet.
     *
     * Standaard mag een browser de pagina wél op schijf zetten. Op een gedeelde
     * telefoon of pc staat er dan na uitloggen nog een kopie. Een antwoord dat
     * zelf een bewaartijd heeft laten we zo; dat is een bewuste keuze.
     */
    private function keepNoCopy(Request $request, Response $response): void
    {
        if ($request->user() === null
            || $response->headers->hasCacheControlDirective('max-age')
            || $response->headers->hasCacheControlDirective('public')) {
            return;
        }

        $response->headers->set('Cache-Control', 'no-store, private');
    }

    private static function origin(string $url): ?string
    {
        return preg_match('#^https?://[^/\s]+#', $url, $treffer) === 1 ? $treffer[0] : null;
    }

    /** Het adres van de Vite-devserver, alleen als die draait en niet op productie. */
    private static function viteServer(): ?string
    {
        if (app()->isProduction() || ! Vite::isRunningHot()) {
            return null;
        }

        return self::origin(trim((string) @file_get_contents(Vite::hotFile())));
    }
}
