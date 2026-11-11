#!/usr/bin/env php
<?php

/**
 * PHP-syntaxcontrole (php -l) voor alle projectbestanden buiten vendor/.
 */

declare(strict_types=1);

$base = dirname(__DIR__);
$dirs = ['app', 'config', 'public', 'scripts', 'tests'];
$failed = 0;
$checked = 0;

foreach ($dirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $checked++;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $failed++;
            echo implode("\n", $out) . "\n";
        }
        $out = [];
    }
}

echo "Gecontroleerd: $checked bestanden, fouten: $failed\n";
exit($failed > 0 ? 1 : 0);
