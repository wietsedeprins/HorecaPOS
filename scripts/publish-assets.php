#!/usr/bin/env php
<?php

/**
 * Kopieert resources/css en resources/js naar public/assets/. Geen Node.js nodig.
 * Later kan hier minificatie of cache-busting (hash in bestandsnaam) bij komen.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$base = dirname(__DIR__);
$map = ['resources/css' => 'public/assets/css', 'resources/js' => 'public/assets/js'];
$count = 0;

foreach ($map as $from => $to) {
    $target = $base . '/' . $to;
    if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
        fwrite(STDERR, "Kan map niet aanmaken: $to\n");
        exit(1);
    }
    foreach (glob($base . '/' . $from . '/*.{css,js}', GLOB_BRACE) ?: [] as $file) {
        copy($file, $target . '/' . basename($file));
        $count++;
    }
}

echo "Assets gepubliceerd: $count bestand(en).\n";
