<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar">
    <span class="brand" data-bind="device-name"><?= $e($appName) ?> · Keuken</span>
    <span class="topbar-actions">
        <span data-bind="clock"></span>
        <span data-bind="staff-name"></span>
        <button type="button" class="btn btn-light" data-action="limits" aria-label="Wachttijden instellen">⏱</button>
        <button type="button" class="btn btn-light" data-action="staff">Aanmelden</button>
    </span>
</header>
<main class="kds">
    <p class="alert" role="alert" hidden data-bind="message"></p>
    <p class="alert printer-alert" role="status" hidden data-bind="printer-alert"></p>
    <section class="panel narrow" data-when="unpaired" hidden>
        <h1>Dit scherm is niet gekoppeld</h1>
        <p><a class="btn" data-link="koppelen" href="#">Toestel koppelen</a> (kies type "Keuken-/barscherm" in beheer)</p>
    </section>
    <section data-when="board" hidden>
        <p class="kds-legend" aria-hidden="true">
            <span><i class="g"></i><span data-bind="limit-green"></span></span>
            <span><i class="o"></i><span data-bind="limit-orange"></span></span>
            <span><i class="r"></i><span data-bind="limit-red"></span></span>
            <span>⏱ = grenzen aanpassen</span>
        </p>
        <p class="muted center" hidden data-bind="empty">Geen openstaande bestellingen.</p>
        <div class="kds-board" data-bind="board"></div>
    </section>
</main>

<div class="modal" hidden data-bind="login" role="dialog" aria-modal="true">
    <div class="modal-box panel center">
        <h2 data-bind="login-title">Wie ben je?</h2>
        <div class="tiles" data-bind="tiles"></div>
        <div hidden data-bind="pin-box">
            <div class="pin-dots" data-bind="pin-dots"></div>
            <div class="pinpad" data-bind="pinpad"></div>
        </div>
        <p class="alert" hidden data-bind="login-message"></p>
        <p><button type="button" class="btn btn-secondary" data-action="login-close">Sluiten</button></p>
    </div>
</div>
