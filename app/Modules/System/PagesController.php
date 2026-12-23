<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Config;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;

/** Server-gerenderde schermen; de gegevens komen via de API (JavaScript). */
final class PagesController
{
    public function __construct(
        private View $view,
        private Config $config,
    ) {
    }

    public function beheer(Request $request): Response
    {
        // Sprint 18: één gebundeld script (zie AssetBundles) als het gepubliceerd is.
        // Sprint 19: eigen stijl voor Beheer (zijbalk), zie resources/css/admin.css.
        return $this->page('pages/beheer', \App\Core\AssetBundles::scripts('beheer.bundle.js', dirname(__DIR__, 3) . '/public'), 'admin-app', ['styles' => ['admin.css']]);
    }

    /** Sprint 10: zelf aanmelden (vereniging) en bevestigen via de link uit de e-mail. */
    public function aanmelden(Request $request): Response
    {
        return $this->page('pages/aanmelden', ['api.js', 'aanmelden.js'], 'admin-app', ['styles' => ['admin.css']]);
    }

    /** Sprint 10: platformbeheer (eigen accounts, verplichte tweestapsverificatie). */
    public function platform(Request $request): Response
    {
        return $this->page('pages/platform', ['api.js', 'platform-hardware.js', 'platform.js'], 'admin-app', ['styles' => ['admin.css']]);
    }

    /** Sprint 10: voorwaarden, privacyverklaring, verwerkersovereenkomst, subverwerkers (publiek). */
    public function juridisch(Request $request, string $doc): Response
    {
        $file = LegalText::file(dirname(__DIR__, 3), $doc);
        if ($file === null || !is_file($file)) {
            throw \App\Core\Http\HttpException::notFound();
        }

        return $this->page('pages/juridisch', [], null, ['html' => LegalText::toHtml((string) file_get_contents($file))]);
    }

    /** Sprint 11: factuur of creditnota bekijken en afdrukken. */
    public function factuur(Request $request): Response
    {
        return $this->page('pages/factuur', ['api.js', 'factuur.js']);
    }

    /** Sprint 12: lidkaarten afdrukken (QR-code per lid). */
    public function lidkaarten(Request $request): Response
    {
        return $this->page('pages/lidkaarten', ['api.js', 'lidkaarten.js']);
    }

    public function koppelen(Request $request): Response
    {
        return $this->page('pages/koppelen', ['api.js', 'koppelen.js']);
    }

    /** Sprint 14: bestelpagina voor de gast (QR-code op de tafel). */
    public function gast(Request $request): Response
    {
        $r = $this->page('pages/gast', ['gast.js'], 'guest-app'); // zonder api.js: geen sessie of cookie voor de gast
        $r->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $r->setHeader('Referrer-Policy', 'no-referrer'); // de code in de link niet doorgeven

        return $r;
    }

    /** Sprint 14: QR-kaartjes per tafel afdrukken. */
    public function qrKaarten(Request $request): Response
    {
        return $this->page('pages/qrkaarten', ['api.js', 'qrkaarten.js']);
    }

    public function kds(Request $request): Response
    {
        return $this->page('pages/kds', ['api.js', 'kds.js'], 'kds-app');
    }

    /** Sprint 25: kiosk (zelf bestellen en betalen), schermvullend op een Raspberry Pi. */
    public function kiosk(Request $request): Response
    {
        return $this->page('pages/kiosk', ['api.js', 'kiosk.js'], 'kiosk-app');
    }

    /**
     * Sprint 26: hier komt de gsm van de klant na een QR-betaling (Mollie stuurt hem terug). Geen
     * gegevens, geen sessie: alleen "kijk op het scherm van de kiosk", in drie talen.
     */
    public function betaald(Request $request): Response
    {
        $r = $this->page('pages/betaald', [], 'guest-app');
        $r->setHeader('X-Robots-Tag', 'noindex, nofollow');
        $r->setHeader('Referrer-Policy', 'no-referrer');

        return $r;
    }

    public function kassa(Request $request): Response
    {
        // Sprint 21A: offline.js tussen api.js en kassa.js (bewaart gegevens, wachtrij zonder internet).
        return $this->page('pages/kassa', ['api.js', 'offline.js', 'receipt.js', 'kassa.js'], 'pos-app');
    }

    /**
     * Sprint 21A: service worker van de kassa. Via PHP en niet als statisch bestand: de CSP van het
     * script geldt voor de worker zelf, en die van statische bestanden (default-src 'none') zou hem
     * elke aanvraag verbieden. Hier geldt de gewone CSP van de app (alleen 'self').
     */
    public function serviceWorker(Request $request): Response
    {
        $file = dirname(__DIR__, 3) . '/resources/js/sw.js';
        $response = new Response((string) file_get_contents($file), 200, ['Content-Type' => 'text/javascript; charset=UTF-8']);
        $response->setHeader('Cache-Control', 'no-cache');

        return $response;
    }

    /** @param list<string> $scripts */
    private function page(string $template, array $scripts, ?string $bodyClass = null, array $extra = []): Response
    {
        $response = Response::html($this->view->render($template, $extra + [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/'),
            'scripts' => $scripts,
            'bodyClass' => $bodyClass,
        ]));
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }
}
