<?php
/** @var callable $e */
/** @var callable $asset */
/** @var string $appName */
/** @var string $basePath */
/** @var string $content */
/** @var list<string> $scripts */
$scripts = $scripts ?? ['app.js'];
?>
<!doctype html>
<html lang="nl-BE">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#14532d">
    <title><?= $e($appName) ?></title>
    <link rel="stylesheet" href="<?= $e($asset('css/app.css')) ?>">
</head>
<body data-base-path="<?= $e($basePath) ?>">
<?= $content ?>
<?php foreach ($scripts as $script): ?>
<script src="<?= $e($asset('js/' . $script)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
