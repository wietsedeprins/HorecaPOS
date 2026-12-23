<?php /** @var callable $e */ /** @var string $appName */ ?>
<main class="kiosk" data-bind="kiosk">
    <section class="kiosk-screen kiosk-center" data-when="loading">
        <p class="kiosk-muted" data-t="loading">Even geduld…</p>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="unpaired" hidden>
        <h1>Deze kiosk is niet gekoppeld</h1>
        <p class="kiosk-muted">Maak in Beheer → Toestellen een toestel van het type "Kiosk" en koppel het met de code.</p>
        <p><a class="btn kiosk-btn" data-link="koppelen" href="#">Koppelen</a></p>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="closed" hidden>
        <p class="kiosk-org" data-bind="org"></p>
        <h1 class="kiosk-big" data-t="closed_title">Tijdelijk gesloten</h1>
        <p class="kiosk-muted" data-bind="closed-text">Bestel aan de toog. Bedankt!</p>
    </section>

    <section class="kiosk-screen kiosk-center kiosk-welcome" data-when="welcome" hidden>
        <p class="kiosk-org" data-bind="org"></p>
        <h1 class="kiosk-big" data-t="welcome_title">Bestel en betaal hier</h1>
        <p class="kiosk-muted" data-t="welcome_tap">Tik om te beginnen</p>
        <div class="kiosk-modes">
            <button type="button" class="kiosk-mode" data-mode="eat_in"><span class="kiosk-mode-icon" aria-hidden="true">🍽</span><span data-t="eat_in">Hier opeten</span></button>
            <button type="button" class="kiosk-mode" data-mode="take_away"><span class="kiosk-mode-icon" aria-hidden="true">🛍</span><span data-t="take_away">Meenemen</span></button>
        </div>
        <p class="kiosk-note" data-t="no_alcohol">Geen alcohol aan de kiosk: die bestel je aan de toog.</p>
        <div class="kiosk-langs" role="group" aria-label="Taal / Langue / Language">
            <button type="button" class="kiosk-lang" data-lang="nl" lang="nl">Nederlands</button>
            <button type="button" class="kiosk-lang" data-lang="fr" lang="fr">Français</button>
            <button type="button" class="kiosk-lang" data-lang="en" lang="en">English</button>
        </div>
    </section>

    <section class="kiosk-screen kiosk-menu" data-when="menu" hidden>
        <header class="kiosk-top">
            <button type="button" class="kiosk-link" data-action="restart" data-t="stop_x">✕ Stoppen</button>
            <strong data-bind="mode-label"></strong>
        </header>
        <nav class="kiosk-cats" data-bind="cats" aria-label="Categorieën"></nav>
        <div class="kiosk-products" data-bind="products"></div>
        <footer class="kiosk-bar">
            <button type="button" class="btn kiosk-btn kiosk-cart-btn" data-action="cart" disabled>
                <span data-bind="cart-count">0</span> · <span data-t="cart">Mandje</span> · <span data-bind="cart-total">€ 0,00</span>
            </button>
        </footer>
    </section>

    <section class="kiosk-screen kiosk-cart" data-when="cart" hidden>
        <header class="kiosk-top">
            <button type="button" class="kiosk-link" data-action="back" data-t="back_order">← Verder bestellen</button>
            <strong data-t="your_order">Je bestelling</strong>
        </header>
        <div class="kiosk-lines" data-bind="lines"></div>
        <p class="kiosk-total"><span data-t="total">Totaal</span> <strong data-bind="total"></strong></p>
        <p class="alert" role="alert" hidden data-bind="cart-message"></p>
        <footer class="kiosk-bar kiosk-pay-choice">
            <button type="button" class="btn kiosk-btn" data-action="pay" data-method="card"><span aria-hidden="true">💳 </span><span data-t="pay_card">Betalen met kaart of gsm</span></button>
            <button type="button" class="btn kiosk-btn" data-action="pay" data-method="qr"><span aria-hidden="true">▦ </span><span data-t="pay_qr">Betalen met QR-code</span></button>
        </footer>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="paying" hidden>
        <h1 class="kiosk-big" data-bind="pay-amount"></h1>
        <div data-bind="pay-card">
            <p class="kiosk-pay-icon" aria-hidden="true">💳</p>
            <p class="kiosk-lead" data-t="pay_on_terminal">Betaal op de terminal naast het scherm.</p>
        </div>
        <div data-bind="pay-qr" hidden>
            <img class="kiosk-qr" alt="QR-code" data-bind="qr-img">
            <p class="kiosk-lead" data-t="scan_qr">Scan de code met je Bancontact- of bankapp.</p>
        </div>
        <p class="kiosk-muted" data-bind="pay-status">Wachten op de betaling…</p>
        <button type="button" class="btn btn-secondary kiosk-btn" data-action="cancel-pay" data-t="cancel">Annuleren</button>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="failed" hidden>
        <h1 class="kiosk-big" data-t="not_paid">Niet betaald</h1>
        <p class="kiosk-lead" data-bind="fail-text">De betaling is niet gelukt. Je bestelling is niet doorgegeven.</p>
        <div class="kiosk-actions">
            <button type="button" class="btn kiosk-btn" data-action="retry" data-t="retry">Opnieuw proberen</button>
            <button type="button" class="btn btn-secondary kiosk-btn" data-action="restart" data-t="stop">Stoppen</button>
        </div>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="done" hidden>
        <p class="kiosk-lead" data-t="thanks_number">Bedankt! Je bestelnummer</p>
        <p class="kiosk-number" data-bind="number"></p>
        <p class="kiosk-lead" data-bind="done-mode"></p>
        <p class="kiosk-muted" data-bind="done-receipt">Neem je bon. We roepen je nummer af.</p>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="problem" hidden>
        <h1 class="kiosk-big" data-t="paid">Betaald</h1>
        <p class="kiosk-lead" data-t="problem_text">Je betaling is gelukt, maar de bestelling kon niet automatisch door.</p>
        <p class="kiosk-lead"><strong data-t="problem_go">Ga met dit scherm naar de toog.</strong></p>
        <p class="kiosk-muted" data-bind="problem-ref"></p>
        <button type="button" class="btn btn-secondary kiosk-btn" data-action="restart" data-t="ready">Klaar</button>
    </section>

    <section class="kiosk-screen kiosk-center" data-when="offline" hidden>
        <h1 class="kiosk-big" data-t="offline_title">Even geen verbinding</h1>
        <p class="kiosk-muted" data-t="offline_text">De kiosk probeert opnieuw. Bestel intussen aan de toog.</p>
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
            <button type="button" class="kiosk-qty-btn" data-action="qty-minus" aria-label="−">−</button>
            <span data-bind="detail-qty">1</span>
            <button type="button" class="kiosk-qty-btn" data-action="qty-plus" aria-label="+">+</button>
        </div>
        <p class="alert" role="alert" hidden data-bind="detail-message"></p>
        <div class="kiosk-actions">
            <button type="button" class="btn btn-secondary kiosk-btn" data-action="detail-close" data-t="back">Terug</button>
            <button type="button" class="btn kiosk-btn" data-action="detail-add"><span data-t="add">Toevoegen</span> · <span data-bind="detail-price"></span></button>
        </div>
    </div>
</div>

<div class="modal kiosk-modal" hidden data-bind="suggest" role="dialog" aria-modal="true" aria-labelledby="kiosk-suggest-title">
    <div class="modal-box kiosk-detail">
        <h2 id="kiosk-suggest-title" data-bind="suggest-title"></h2>
        <p class="kiosk-muted" data-bind="suggest-text"></p>
        <div class="kiosk-choices kiosk-suggest" data-bind="suggest-items"></div>
        <div class="kiosk-actions">
            <button type="button" class="btn btn-secondary kiosk-btn" data-action="suggest-close" data-t="no_thanks">Nee, bedankt</button>
        </div>
    </div>
</div>
