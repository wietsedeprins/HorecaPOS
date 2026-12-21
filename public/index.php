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
Request::setTrustedProxies((array) $app->container()->get(Config::class)->get('app.trusted_proxies', []));
$request = Request::fromGlobals((string) $app->container()->get(Config::class)->get('app.base_path', ''));
$app->handle($request)->send();

// Periodieke taken (e-mailwachtrij, herinneringen, opruimen) zonder cron: na het antwoord, bij
// ongeveer één op tien aanvragen. Een slot in de database voorkomt dubbel werk; fouten worden
// gelogd en raken de gebruiker niet.
if (random_int(1, 10) === 1) {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
    try {
        $app->container()->get(App\Services\Tasks\TaskRunner::class)->runDue();
    } catch (Throwable) {
        // De volgende aanvraag probeert het opnieuw.
    }
}
