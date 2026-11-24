<?php /** @var callable $e */ /** @var string $appName */ /** @var string $basePath */ /** @var list<array<string, string>> $articles */ ?>
<header class="topbar site-top">
    <a class="brand" href="<?= $e($basePath) ?>/"><?= $e($appName) ?></a>
    <nav class="site-nav"><a class="btn btn-light btn-small" href="<?= $e($basePath) ?>/beheer">Beheer</a></nav>
</header>
<main class="container help">
    <h1>Hulp</h1>
    <label class="help-search">Zoeken <input type="search" data-bind="help-search" placeholder="bv. drankkaart, printer, PIN" autocomplete="off"></label>
    <p class="muted" data-bind="help-none" hidden>Niets gevonden. Probeer een ander woord.</p>
    <div class="help-list">
        <?php foreach ($articles as $a): ?>
        <a class="card help-card" href="<?= $e($basePath) ?>/help/<?= $e($a['slug']) ?>" data-text="<?= $e($a['text']) ?>">
            <h2><?= $e($a['title']) ?></h2>
            <p><?= $e($a['summary']) ?></p>
        </a>
        <?php endforeach; ?>
    </div>
</main>
<footer class="footer site-footer"><small><a href="<?= $e($basePath) ?>/">Startpagina</a> · <a href="<?= $e($basePath) ?>/juridisch/privacy">Privacy</a></small></footer>
