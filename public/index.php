<?php

/**
 * Front controller: het enige PHP-bestand dat publiek bereikbaar is.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__);

if (!is_file($basePath . '/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'De applicatie is niet volledig geïnstalleerd.';
    exit;
}

require $basePath . '/vendor/autoload.php';

use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Http\Request;

$app = Bootstrap::createApplication($basePath, [], true);
$request = Request::fromGlobals((string) $app->container()->get(Config::class)->get('app.base_path', ''));
$app->handle($request)->send();
