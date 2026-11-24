<?php /** @var callable $e */ /** @var string $appName */ /** @var string $html */ /** @var string $basePath */ ?>
<header class="topbar">
    <a class="brand" href="<?= $e($basePath) ?>/aanmelden"><?= $e($appName) ?></a>
</header>
<main class="container">
    <article class="panel legal">
        <?= $html /* LegalText::toHtml escapet alles zelf */ ?>
    </article>
    <p class="muted small">
        <a href="<?= $e($basePath) ?>/juridisch/voorwaarden">Voorwaarden</a> ·
        <a href="<?= $e($basePath) ?>/juridisch/privacy">Privacy</a> ·
        <a href="<?= $e($basePath) ?>/juridisch/verwerkersovereenkomst">Verwerkersovereenkomst</a> ·
        <a href="<?= $e($basePath) ?>/juridisch/subverwerkers">Subverwerkers</a>
    </p>
</main>
