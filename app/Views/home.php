<?php
/** @var callable $e */
/** @var string $appName */
/** @var string $basePath */
?>
<header class="topbar">
    <span class="brand"><?= $e($appName) ?></span>
    <span class="status" data-health-url="<?= $e($basePath) ?>/api/health" aria-live="polite">
        <span class="dot" aria-hidden="true"></span><span class="status-text">Verbinding controleren…</span>
    </span>
</header>

<main class="container">
    <section class="hero">
        <h1>Welkom bij <?= $e($appName) ?></h1>
        <p>Kassasysteem voor de Belgische horeca. Deze omgeving bevat de technische basis (Sprint 0); kassa, bestellingen en betalingen volgen in volgende sprints.</p>
    </section>

    <section class="grid" aria-label="Geplande modules">
        <article class="card"><h2>Kassa</h2><p>Tafels, bestellingen en afrekenen op tablet en vaste kassa.</p><span class="badge">Gepland</span></article>
        <article class="card"><h2>Keuken &amp; bar</h2><p>Bestellingen op keuken- en bardisplays en bonprinters.</p><span class="badge">Gepland</span></article>
        <article class="card"><h2>Beheer</h2><p>Producten, prijzen, btw, personeel en rapporten.</p><span class="badge">Gepland</span></article>
    </section>
</main>

<footer class="footer">
    <small>&copy; <?= $e(date('Y')) ?> <?= $e($appName) ?></small>
</footer>
