<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;

final class SetupController
{
    public function __construct(
        private SetupService $setup,
        private View $view,
        private Config $config,
    ) {
    }

    /** GET /setup — alleen zichtbaar zolang de installatie beschikbaar is. */
    public function page(Request $request): Response
    {
        if (!$this->setup->isAvailable()) {
            throw HttpException::notFound();
        }
        $response = Response::html($this->view->render('pages/setup', [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/'),
            'scripts' => ['api.js', 'setup.js'],
        ]));
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }

    /** POST /api/v1/setup */
    public function run(Request $request): JsonResponse
    {
        if (!$this->setup->isAvailable()) {
            throw HttpException::notFound();
        }
        $in = new Input($request->all());
        $data = [
            'setup_token' => (string) $in->secret('setup_token', true, 200),
            'organization_name' => (string) $in->string('organization_name', true, 150),
            'location_name' => (string) $in->string('location_name', true, 150),
            'display_name' => (string) $in->string('display_name', true, 50),
            'email' => (string) $in->email('email', true),
            'password' => (string) $in->secret('password', true),
        ];
        $in->validate();

        $result = $this->setup->run($request, $data);

        return JsonResponse::data(['created' => true, 'organization_id' => $result['organization_id']], 201);
    }
}
