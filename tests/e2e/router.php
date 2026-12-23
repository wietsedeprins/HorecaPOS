<?php
// Router voor `php -S`: bestaande bestanden in public/ rechtstreeks, de rest naar de app.
// Alleen voor lokale browsertests, nooit op een server.
$public = dirname(__DIR__, 2) . '/public';
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($public . $path)) {
    return false;
}
require $public . '/index.php';
