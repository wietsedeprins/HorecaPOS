<?php /** @var callable $e */ /** @var string $appName */ ?>
<main class="kiosk" data-bind="kiosk">
    <section class="kiosk-screen kiosk-center" data-when="loading">
        <p class="kiosk-muted">Even geduld…</p>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="unpaired" hidden>
        <h1>Deze kiosk is niet gekoppeld</h1>
        <p class="kiosk-muted">Maak in Beheer → Toestellen een toestel van het type "Kiosk" en koppel het met de code.</p>
        <p><a class="btn kiosk-btn" data-link="koppelen" href="#">Koppelen</a></p>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="closed" hidden>
        <p class="kiosk-org" data-bind="org"></p>
        <h1 class="kiosk-big">Tijdelijk gesloten</h1>
        <p class="kiosk-muted" data-bind="closed-text">Bestel aan de toog. Bedankt!</p>
    </section>

    <section class="kiosk-screen kiosk-center kiosk-welcome" data-when="welcome" hidden>
        <p class="kiosk-org" data-bind="org"></p>
        <h1 class="kiosk-big">Bestel en betaal hier</h1>
        <p class="kiosk-muted">Tik om te beginnen</p>
        <div class="kiosk-modes">
            <button type="button" class="kiosk-mode" data-mode="eat_in"><span class="kiosk-mode-icon" aria-hidden="true">🍽</span>Hier opeten</button>
            <button type="button" class="kiosk-mode" data-mode="take_away"><span class="kiosk-mode-icon" aria-hidden="true">🛍</span>Meenemen</button>
        </div>
        <p class="kiosk-note">Geen alcohol aan de kiosk: die bestel je aan de toog.</p>
    </section>

    <section class="kiosk-screen kiosk-menu" data-when="menu" hidden>
        <header class="kiosk-top">
            <button type="button" class="kiosk-link" data-action="restart">✕ Stoppen</button>
            <strong data-bind="mode-label"></strong>
        </header>
        <nav class="kiosk-cats" data-bind="cats" aria-label="Categorieën"></nav>
        <div class="kiosk-products" data-bind="products"></div>
        <footer class="kiosk-bar">
            <button type="button" class="btn kiosk-btn kiosk-cart-btn" data-action="cart" disabled>
                <span data-bind="cart-count">0</span> · Mandje · <span data-bind="cart-total">€ 0,00</span>
            </button>
        </footer>
    </section>

    <section class="kiosk-screen kiosk-cart" data-when="cart" hidden>
        <header class="kiosk-top">
            <button type="button" class="kiosk-link" data-action="back">← Verder bestellen</button>
            <strong>Je bestelling</strong>
        </header>
        <div class="kiosk-lines" data-bind="lines"></div>
        <p class="kiosk-total">Totaal <strong data-bind="total"></strong></p>
        <p class="alert" role="alert" hidden data-bind="cart-message"></p>
        <footer class="kiosk-bar">
            <button type="button" class="btn kiosk-btn" data-action="pay">Betalen met kaart of gsm</button>
        </footer>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="paying" hidden>
        <h1 class="kiosk-big" data-bind="pay-amount"></h1>
        <p class="kiosk-pay-icon" aria-hidden="true">💳</p>
        <p class="kiosk-lead">Betaal op de terminal naast het scherm.</p>
        <p class="kiosk-muted" data-bind="pay-status">Wachten op de betaling…</p>
        <button type="button" class="btn btn-secondary kiosk-btn" data-action="cancel-pay">Annuleren</button>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="failed" hidden>
        <h1 class="kiosk-big">Niet betaald</h1>
        <p class="kiosk-lead" data-bind="fail-text">De betaling is niet gelukt. Je bestelling is niet doorgegeven.</p>
        <div class="kiosk-actions">
            <button type="button" class="btn kiosk-btn" data-action="retry">Opnieuw proberen</button>
            <button type="button" class="btn btn-secondary kiosk-btn" data-action="restart">Stoppen</button>
        </div>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="done" hidden>
        <p class="kiosk-lead">Bedankt! Je bestelnummer</p>
        <p class="kiosk-number" data-bind="number"></p>
        <p class="kiosk-lead" data-bind="done-mode"></p>
        <p class="kiosk-muted">Neem je bon. We roepen je nummer af.</p>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="problem" hidden>
        <h1 class="kiosk-big">Betaald</h1>
        <p class="kiosk-lead">Je betaling is gelukt, maar de bestelling kon niet automatisch door.</p>
        <p class="kiosk-lead"><strong>Ga met dit scherm naar de toog.</strong></p>
        <p class="kiosk-muted" data-bind="problem-ref"></p>
        <button type="button" class="btn btn-secondary kiosk-btn" data-action="restart">Klaar</button>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="offline" hidden>
        <h1 class="kiosk-big">Even geen verbinding</h1>
        <p class="kiosk-muted">De kiosk probeert opnieuw. Bestel intussen aan de toog.</p>
    </section>
</main>

<div class="modal kiosk-modal" hidden data-bind="detail" role="dialog" aria-modal="true" aria-labelledby="kiosk-detail-title">
    <div class="modal-box kiosk-detail">
        <img class="kiosk-detail-img" alt="" hidden data-bind="detail-img">
        <h2 id="kiosk-detail-title" data-bind="detail-name"></h2>
        <p class="kiosk-muted" data-bind="detail-desc"></p>
        <p class="kiosk-muted small" data-bind="detail-allergens"></p>
        <div data-bind="detail-variants"></div>
        <div data-bind="detail-groups"></div>
        <div class="kiosk-qty">
            <button type="button" class="kiosk-qty-btn" data-action="qty-minus" aria-label="Eén minder">−</button>
            <span data-bind="detail-qty">1</span>
            <button type="button" class="kiosk-qty-btn" data-action="qty-plus" aria-label="Eén meer">+</button>
        </div>
        <p class="alert" role="alert" hidden data-bind="detail-message"></p>
        <div class="kiosk-actions">
            <button type="button" class="btn btn-secondary kiosk-btn" data-action="detail-close">Terug</button>
            <button type="button" class="btn kiosk-btn" data-action="detail-add">Toevoegen · <span data-bind="detail-price"></span></button>
        </div>
    </div>
</div>
