<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View;

/** Eerste platformbeheerder via de browser (Sprint 12b). Zonder geldig token of als er al een is: 404. */
final class PlatformSetupController
{
    public function __construct(private PlatformSetupService $setup, private View $view, private Config $config)
    {
    }

    public function page(Request $request): Response
    {
        if (!$this->setup->isAvailable()) {
            throw HttpException::notFound();
        }
        $response = Response::html($this->view->render('pages/platform-setup', [
            'appName' => (string) $this->config->get('app.name', 'HorecaPOS'),
            'basePath' => rtrim('/' . trim((string) $this->config->get('app.base_path', ''), '/'), '/'),
            'scripts' => ['api.js', 'platform-setup.js'],
        ]));
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }

    public function run(Request $request): JsonResponse
    {
        if (!$this->setup->isAvailable()) {
            throw HttpException::notFound();
        }
        $in = new Input($request->all());
        $data = [
            'setup_token' => (string) $in->secret('setup_token', true, 200),
            'display_name' => (string) $in->string('display_name', true, 100, 2),
            'email' => (string) $in->email('email', true),
            'password' => (string) $in->secret('password', true),
        ];
        $in->validate();
        $this->setup->run($request, $data);

        return JsonResponse::data(['created' => true], 201);
    }
}
