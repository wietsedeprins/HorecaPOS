<?php
/** @var callable $e */
/** @var string $appName */
/** @var string $basePath */
/** @var string $content */
?>
<!doctype html>
<html lang="nl-BE">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#14532d">
    <title><?= $e($appName) ?></title>
    <link rel="stylesheet" href="<?= $e($basePath) ?>/assets/css/app.css">
</head>
<body>
<?= $content ?>
<script src="<?= $e($basePath) ?>/assets/js/app.js" defer></script>
</body>
</html>
