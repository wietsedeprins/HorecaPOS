#!/usr/bin/env php
<?php

/**
 * Kopieert resources/css, resources/js, resources/app (manifest en iconen) en resources/img (afbeeldingen startpagina) naar public/assets/.
 * Geen Node.js nodig.
 * Later kan hier minificatie of cache-busting (hash in bestandsnaam) bij komen.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$base = dirname(__DIR__);
$map = [
    'resources/css' => ['public/assets/css', '*.css'],
    'resources/js' => ['public/assets/js', '*.js'],
    'resources/app' => ['public/assets/app', '*.{png,svg,webmanifest}'],
    'resources/img' => ['public/assets/img', '*.{jpg,png,svg,webp}'],
    'resources/fonts' => ['public/assets/fonts', '*.{woff2,txt}'], // Sprint 15: lettertypes zelf gehost
];
$count = 0;

foreach ($map as $from => [$to, $pattern]) {
    $target = $base . '/' . $to;
    if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
        fwrite(STDERR, "Kan map niet aanmaken: $to\n");
        exit(1);
    }
    foreach (glob($base . '/' . $from . '/' . $pattern, GLOB_BRACE) ?: [] as $file) {
        copy($file, $target . '/' . basename($file));
        $count++;
    }
}

echo "Assets gepubliceerd: $count bestand(en).\n";
