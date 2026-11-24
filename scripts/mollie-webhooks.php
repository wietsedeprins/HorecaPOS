<?php

/**
 * Na een verhuis naar een ander adres (Sprint 11, docs/VERHUIS-HOSTING.md): zet de webhook van alle
 * lopende Mollie-abonnementen op het nieuwe APP_URL. Eén keer uitvoeren op de NIEUWE server, nadat
 * .env (APP_URL, MOLLIE_PLATFORM_API_KEY) klopt:
 *
 *   php scripts/mollie-webhooks.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$app = App\Core\Bootstrap::createApplication($basePath, [], true);
$r = $app->container()->get(App\Modules\Billing\SubscriptionService::class)->refreshWebhooks();
echo 'Bijgewerkt: ' . $r['updated'] . PHP_EOL;
if ($r['failed'] !== []) {
    echo 'NIET gelukt voor organisatie(s): ' . implode(', ', $r['failed']) . ' (kijk in het Mollie-dashboard).' . PHP_EOL;
    exit(1);
}
