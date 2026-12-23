<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Clock\ClockInterface;
use App\Core\Config;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;
use App\Modules\Qr\DemoService;

/**
 * Publieke startpagina (Sprint 11, P1; nieuw in Sprint 15) en robots.txt. Zoekmachines mogen pas
 * indexeren als SITE_PUBLIC=true; Beheer, Kassa, Platform en de API nooit.
 *
 * Sprint 15: in het Nederlands (/), Frans (/fr) en Engels (/en); een mini-demo van de kassa;
 * "Scan mij" naar de demotafel (als er een demovereniging is); een getuigenis (alleen als ze in
 * .env staat); een accent per seizoen; lettertype Manrope van de eigen server.
 */
final class HomeController
{
    public const LANGS = ['nl' => 'nl-BE', 'fr' => 'fr-BE', 'en' => 'en'];
    public const SEASONS = ['winter', 'carnaval', 'zomer', 'seizoen'];

    public function __construct(
        private View $view,
        private Config $config,
        private ClockInterface $clock,
        private DemoService $demo,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        return $this->render($request, 'nl');
    }

    public function fr(Request $request): Response
    {
        return $this->render($request, 'fr');
    }

    public function en(Request $request): Response
    {
        return $this->render($request, 'en');
    }

    private function render(Request $request, string $lang): Response
    {
        $public = (bool) $this->config->get('saas.site_public', false);
        $base = rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/');
        $url = rtrim((string) $this->config->get('app.url', ''), '/');
        /** @var array<string, array<string, mixed>> $texts */
        $texts = require dirname(__DIR__, 2) . '/Views/home-text.php';
        $t = $texts[$lang];
        $priceCents = (int) $this->config->get('saas.price_cents', 2000);
        $days = (int) $this->config->get('saas.trial_days', 15);

        // "Scan mij": QR-code van de demotafel (de afbeelding komt uit de server, geen externe dienst).
        $demoLink = null;
        $demoQr = null;
        try {
            $demoLink = $this->demo->link();
            if ($demoLink !== null) {
                $demoQr = (new \chillerlan\QRCode\QRCode(new \chillerlan\QRCode\QROptions(['outputBase64' => true, 'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M])))->render($demoLink);
            }
        } catch (\Throwable) {
            $demoLink = null; // nog geen migratie of databank niet bereikbaar: zonder demo verder
        }

        $quote = (array) $this->config->get('saas.testimonial', []);
        $season = $this->season((string) ($request->query('seizoen') ?? ''));

        $response = Response::html($this->view->render('home', [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => $base,
            'scripts' => ['site.js'],
            'styles' => ['site.css'],
            'bodyClass' => 'site-page' . ($season !== null ? ' season-' . $season : ''),
            'htmlLang' => self::LANGS[$lang],
            'pageTitle' => (string) $t['title'],
            'alternates' => $url !== '' ? ['nl-BE' => $url . '/', 'fr-BE' => $url . '/fr', 'en' => $url . '/en', 'x-default' => $url . '/'] : [],
            'robots' => $public ? 'index, follow' : 'noindex, nofollow',
            'description' => (string) $t['description'],
            'lang' => $lang,
            't' => $t,
            'signup' => (bool) $this->config->get('saas.signup_enabled', false),
            'priceCents' => $priceCents,
            'trialDays' => $days,
            'moduleCents' => 1000,
            'kioskCents' => 1500, // standaardprijs per kiosk (POS_subscriptions.module_kiosk_price_cents)
            'demoLink' => $demoLink,
            'demoQr' => $demoQr,
            'quote' => trim((string) ($quote['quote'] ?? '')) !== '' ? $quote : null,
            'season' => $season,
        ]));
        $response->setHeader('Cache-Control', 'no-cache');
        $response->setHeader('Content-Language', $lang);

        return $response;
    }

    /**
     * Feestmodus: een ander accent per periode. ?seizoen=winter|carnaval|zomer|seizoen toont er
     * één om te bekijken; ?seizoen=geen zet het uit.
     */
    private function season(string $preview): ?string
    {
        if (in_array($preview, self::SEASONS, true)) {
            return $preview;
        }
        if ($preview === 'geen') {
            return null;
        }
        $md = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('m-d');

        return match (true) {
            $md >= '12-01' || $md <= '01-06' => 'winter',
            $md >= '02-01' && $md <= '03-05' => 'carnaval',
            $md >= '06-15' && $md <= '08-31' => 'zomer',
            $md >= '09-01' && $md <= '09-30' => 'seizoen',
            default => null,
        };
    }

    public function robots(Request $request): Response
    {
        $public = (bool) $this->config->get('saas.site_public', false);
        $body = $public
            ? "User-agent: *\nAllow: /\$\nAllow: /fr\$\nAllow: /en\$\nAllow: /help\nAllow: /hardware\nAllow: /fr/hardware\nAllow: /en/hardware\nAllow: /juridisch/\nAllow: /aanmelden\nDisallow: /\n"
            : "User-agent: *\nDisallow: /\n";

        return new Response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'max-age=3600']);
    }
}
