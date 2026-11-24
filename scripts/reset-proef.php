#!/usr/bin/env php
<?php

/**
 * Maakt het SQL-script voor de nulstelling na het proefdraaien (live-sprint L6), om zelf in
 * phpMyAdmin uit te voeren. Zonder datum staat er JJJJ-MM-DD: dan weigert het script tot je de
 * laatste proefdag invult.
 *
 *   php scripts/reset-proef.php [JJJJ-MM-DD] > nulstelling.sql
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Modules\Organization\TrialResetSql;

$day = $argv[1] ?? 'JJJJ-MM-DD';
if ($day !== 'JJJJ-MM-DD' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
    fwrite(STDERR, "Datum als JJJJ-MM-DD, bv. 2026-11-30.\n");
    exit(1);
}
echo TrialResetSql::build($day);
