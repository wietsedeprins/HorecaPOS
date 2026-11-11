<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Config;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;

final class HomeController
{
    public function __construct(
        private View $view,
        private Config $config,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        return Response::html($this->view->render('home', [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/'),
        ]));
    }
}
