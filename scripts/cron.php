<?php

/**
 * Periodieke taken (Sprint 10): e-mailwachtrij, herinneringen over het abonnement, opruimen.
 * Niet verplicht: de taken lopen ook vanzelf na gewone aanvragen. Heeft de hosting cron, plan dan
 * bv. elke 10 minuten:  php /pad/naar/horecapos/scripts/cron.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$app = App\Core\Bootstrap::createApplication($basePath, [], true);
$result = $app->container()->get(App\Services\Tasks\TaskRunner::class)->runDue();
foreach ($result as $task => $value) {
    echo $task . ': ' . $value . PHP_EOL;
}
if ($result === []) {
    echo 'Niets aan de beurt.' . PHP_EOL;
}
