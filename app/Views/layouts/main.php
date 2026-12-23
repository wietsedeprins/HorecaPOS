<?php
/** @var callable $e */
/** @var callable $asset */
/** @var string $appName */
/** @var string $basePath */
/** @var string $content */
/** @var list<string> $scripts */
$scripts = $scripts ?? ['app.js'];
// Docker-testomgeving: duidelijk anders dan productie, zodat niemand er per vergissing echt verkoopt.
$isStaging = ($appEnv ?? 'production') === 'staging';
?>
<!doctype html>
<html lang="<?= $e($htmlLang ?? 'nl-BE') ?>"<?= $isStaging ? ' class="env-staging"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="<?= $e($robots ?? 'noindex, nofollow') ?>">
<?php if (isset($description)): ?>    <meta name="description" content="<?= $e($description) ?>">
<?php endif; ?>
    <meta name="theme-color" content="<?= $isStaging ? '#ea580c' : '#14532d' ?>">
    <!-- "Zet op beginscherm" / "App installeren": schermvullend met eigen icoon (geen offline-modus). -->
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= $e($appName) ?>">
    <link rel="manifest" href="<?= $e($asset('app/manifest.webmanifest')) ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $e($asset('app/icon.svg')) ?>">
    <link rel="apple-touch-icon" href="<?= $e($asset('app/apple-touch-icon.png')) ?>">
    <title><?= $isStaging ? 'TEST · ' : '' ?><?= $e(isset($pageTitle) ? $pageTitle . ' · ' . $appName : $appName) ?></title>
    <link rel="stylesheet" href="<?= $e($asset('css/app.css')) ?>">
<?php foreach (($styles ?? []) as $style): ?>    <link rel="stylesheet" href="<?= $e($asset('css/' . $style)) ?>">
<?php endforeach; ?>
<?php foreach (($alternates ?? []) as $hl => $href): ?>    <link rel="alternate" hreflang="<?= $e($hl) ?>" href="<?= $e($href) ?>">
<?php endforeach; ?>
</head>
<body data-base-path="<?= $e($basePath) ?>"<?= isset($bodyClass) ? ' class="' . $e($bodyClass) . '"' : '' ?>>
<?php if ($isStaging): ?><div class="env-banner" role="status">TESTOMGEVING · niet voor echte verkoop</div>
<?php endif; ?>
<?= $content ?>
<?php foreach ($scripts as $script): ?>
<script src="<?= $e($asset('js/' . $script)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
