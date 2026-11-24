<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Config;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;

/**
 * Publieke startpagina (Sprint 11, P1) en robots.txt. Zoekmachines mogen pas indexeren als
 * SITE_PUBLIC=true; Beheer, Kassa, Platform en de API nooit.
 */
final class HomeController
{
    public function __construct(
        private View $view,
        private Config $config,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $public = (bool) $this->config->get('saas.site_public', false);
        $response = Response::html($this->view->render('home', [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/'),
            'scripts' => [],
            'robots' => $public ? 'index, follow' : 'noindex, nofollow',
            'description' => 'Kassasysteem voor verenigingen: bestellen, afrekenen, drankkaart, evenementen en rapporten op gsm en tablet.',
            'signup' => (bool) $this->config->get('saas.signup_enabled', false),
            'priceCents' => (int) $this->config->get('saas.price_cents', 2000),
            'trialDays' => (int) $this->config->get('saas.trial_days', 15),
        ]));
        $response->setHeader('Cache-Control', 'no-cache');

        return $response;
    }

    public function robots(Request $request): Response
    {
        $public = (bool) $this->config->get('saas.site_public', false);
        $body = $public
            ? "User-agent: *\nAllow: /\$\nAllow: /help\nAllow: /juridisch/\nAllow: /aanmelden\nDisallow: /\n"
            : "User-agent: *\nDisallow: /\n";

        return new Response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'max-age=3600']);
    }
}
