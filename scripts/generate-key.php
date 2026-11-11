#!/usr/bin/env php
<?php

/**
 * Genereert een APP_KEY (256 bit). Zet de uitvoer in .env op de server (via SFTP) en bewaar
 * een kopie veilig (wachtwoordmanager). Verlies betekent: alle kassa-PIN's opnieuw instellen.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

echo 'APP_KEY=base64:' . base64_encode(random_bytes(32)) . PHP_EOL;
