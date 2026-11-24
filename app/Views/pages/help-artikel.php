<?php /** @var callable $e */ /** @var string $appName */ /** @var string $basePath */ /** @var string $html */ /** @var array<string, string>|null $prev */ /** @var array<string, string>|null $next */ ?>
<header class="topbar site-top">
    <a class="brand" href="<?= $e($basePath) ?>/"><?= $e($appName) ?></a>
    <nav class="site-nav"><a class="btn btn-light btn-small" href="<?= $e($basePath) ?>/beheer">Beheer</a></nav>
</header>
<main class="container help">
    <p><a href="<?= $e($basePath) ?>/help">← Alle hulpartikels</a></p>
    <article class="panel legal"><?= $html /* LegalText::toHtml escapet alles zelf */ ?></article>
    <nav class="help-pager">
        <?php if ($prev !== null): ?><a href="<?= $e($basePath) ?>/help/<?= $e($prev['slug']) ?>">‹ <?= $e($prev['title']) ?></a><?php else: ?><span></span><?php endif; ?>
        <?php if ($next !== null): ?><a href="<?= $e($basePath) ?>/help/<?= $e($next['slug']) ?>"><?= $e($next['title']) ?> ›</a><?php endif; ?>
    </nav>
</main>
