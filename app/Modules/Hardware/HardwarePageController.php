<?php

declare(strict_types=1);

namespace App\Modules\Hardware;

use App\Core\Config;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;
use App\Modules\System\HomeController;

/** Sprint 16: publieke hardwarepagina in het Nederlands, Frans en Engels (catalogus, keuzehulp, aanvraag). */
final class HardwarePageController
{
    public function __construct(
        private View $view,
        private Config $config,
        private HardwareService $hardware,
    ) {
    }

    public function nl(Request $request): Response
    {
        return $this->render('nl');
    }

    public function fr(Request $request): Response
    {
        return $this->render('fr');
    }

    public function en(Request $request): Response
    {
        return $this->render('en');
    }

    private function render(string $lang): Response
    {
        $public = (bool) $this->config->get('saas.site_public', false);
        $base = rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/');
        $url = rtrim((string) $this->config->get('app.url', ''), '/');
        /** @var array<string, array<string, mixed>> $texts */
        $texts = require dirname(__DIR__, 2) . '/Views/hardware-text.php';
        $t = $texts[$lang];
        try {
            $catalog = $this->hardware->catalog($lang);
        } catch (\Throwable) {
            $catalog = ['products' => [], 'bundles' => [], 'sales' => false, 'rental' => false]; // nog geen migratie
        }

        $response = Response::html($this->view->render('hardware', [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => $base,
            'scripts' => ['hardware-site.js'],
            'styles' => ['site.css'],
            'bodyClass' => 'site-page',
            'htmlLang' => HomeController::LANGS[$lang],
            'pageTitle' => (string) $t['title'],
            'alternates' => $url !== '' ? ['nl-BE' => $url . '/hardware', 'fr-BE' => $url . '/fr/hardware', 'en' => $url . '/en/hardware', 'x-default' => $url . '/hardware'] : [],
            'robots' => $public ? 'index, follow' : 'noindex, nofollow',
            'description' => (string) $t['description'],
            'lang' => $lang,
            't' => $t,
            'catalog' => $catalog,
            'categories' => HardwareService::CATEGORIES,
        ]));
        $response->setHeader('Cache-Control', 'no-cache');
        $response->setHeader('Content-Language', $lang);

        return $response;
    }
}
