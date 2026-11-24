<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar no-print">
    <span class="brand"><?= $e($appName) ?> · Lidkaarten</span>
    <span class="topbar-actions"><button type="button" class="btn btn-light" data-action="print">Afdrukken</button></span>
</header>
<main class="container invoice-page">
    <p class="alert no-print" role="alert" hidden data-bind="message"></p>
    <p class="muted small no-print">Formaat van een bankkaart (85,6 × 54 mm), 10 per A4. Knip uit en plastificeer eventueel. De QR-code werkt tot je een nieuwe kaart maakt.</p>
    <div class="member-cards" data-bind="cards"></div>
</main>
