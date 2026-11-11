<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar">
    <span class="brand" data-bind="device-name"><?= $e($appName) ?></span>
    <span class="topbar-actions" hidden data-when="staff">
        <span data-bind="staff-name"></span>
        <button type="button" class="btn btn-light" data-action="lock">Vergrendelen</button>
    </span>
</header>
<main class="container">
    <p class="alert" role="alert" hidden data-bind="message"></p>

    <section class="panel narrow" data-when="unpaired" hidden>
        <h1>Dit toestel is niet gekoppeld</h1>
        <p><a class="btn" data-link="koppelen" href="#">Toestel koppelen</a></p>
    </section>

    <section data-when="tiles" hidden>
        <h1 class="center">Wie ben je?</h1>
        <div class="tiles" data-bind="tiles"></div>
        <p class="center muted" hidden data-bind="no-tiles">Er is nog niemand met een kassa-PIN voor deze vestiging.</p>
    </section>

    <section class="panel narrow center" data-when="pin" hidden>
        <h1 data-bind="pin-name"></h1>
        <div class="pin-dots" data-bind="pin-dots" aria-live="polite"></div>
        <div class="pinpad" data-bind="pinpad"></div>
        <p><button type="button" class="btn btn-secondary" data-action="back">Terug</button></p>
    </section>

    <section class="panel narrow center" data-when="staff" hidden>
        <h1>Aangemeld</h1>
        <p>Welkom, <strong data-bind="staff-name-2"></strong>.</p>
        <p class="muted">De kassamodule volgt in Sprint 3. Het toestel vergrendelt automatisch na <span data-bind="auto-lock"></span> seconden zonder aanraking.</p>
    </section>
</main>
