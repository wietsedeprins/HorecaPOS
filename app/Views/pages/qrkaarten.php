<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar no-print">
    <span class="brand"><?= $e($appName) ?> · QR-kaartjes</span>
    <span class="topbar-actions"><button type="button" class="btn btn-light" data-action="print">Afdrukken</button></span>
</header>
<main class="container invoice-page">
    <p class="alert no-print" role="alert" hidden data-bind="message"></p>
    <p class="muted small no-print">Eén kaartje per tafel, 6 per A4. Knip uit en zet ze in een tafelstandaard of plastificeer ze. Een kaartje werkt tot je in Beheer een nieuwe code maakt voor die tafel.</p>
    <div class="qr-cards" data-bind="cards"></div>
</main>
