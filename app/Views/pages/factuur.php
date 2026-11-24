<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar no-print">
    <span class="brand"><?= $e($appName) ?> · Factuur</span>
    <span class="topbar-actions">
        <button type="button" class="btn btn-light" data-action="print">Afdrukken / PDF bewaren</button>
    </span>
</header>
<main class="container invoice-page">
    <p class="alert no-print" role="alert" hidden data-bind="message"></p>
    <article class="invoice" data-bind="invoice" hidden></article>
</main>
