<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar guest-top">
    <span class="brand"><span data-bind="org"><?= $e($appName) ?></span> · <span data-bind="table">Tafel</span></span>
</header>
<main class="container guest-main">
    <p class="alert" role="alert" hidden data-bind="message"></p>
    <section data-bind="loading"><p class="muted">Het menu wordt geladen…</p></section>

    <section data-bind="orders" class="guest-orders" hidden aria-live="polite"></section>

    <section data-bind="menu" hidden>
        <nav class="guest-cats" data-bind="cats" aria-label="Categorieën"></nav>
        <div data-bind="products"></div>
        <details class="guest-bill" data-bind="bill-box" hidden>
            <summary>Wat deze tafel al bestelde · <strong data-bind="bill-total"></strong></summary>
            <ul class="guest-bill-lines" data-bind="bill"></ul>
            <p class="muted small">Je betaalt aan de toog of aan tafel.</p>
        </details>
        <p class="muted small guest-foot">Je bestelling gaat naar de bediening. Je betaalt aan de toog of aan tafel. Allergenen: vraag het gerust aan de bediening.</p>
    </section>

    <div class="guest-bar" data-bind="bar" hidden>
        <button type="button" class="btn guest-bar-btn" data-action="open-cart">Mandje · <span data-bind="cart-count">0</span> · <span data-bind="cart-total">€ 0,00</span></button>
    </div>

    <dialog class="guest-cart" data-bind="cart" aria-labelledby="guest-cart-title">
        <form method="dialog" class="form" data-form="cart">
            <h2 id="guest-cart-title">Je bestelling</h2>
            <ul class="guest-cart-lines" data-bind="cart-lines"></ul>
            <label data-bind="name-box" hidden>Je voornaam (zo roepen we je af)
                <input name="guest_name" maxlength="30" autocomplete="given-name" placeholder="bv. Jan">
            </label>
            <label>Opmerking voor de bediening (niet verplicht)
                <input name="note" maxlength="200" autocomplete="off" placeholder="bv. aan het raam">
            </label>
            <label class="guest-hp" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
            <p class="guest-cart-total">Totaal <strong data-bind="cart-sum">€ 0,00</strong></p>
            <p class="muted small" data-bind="confirm-note">De bediening bevestigt je bestelling.</p>
            <div class="guest-cart-actions">
                <button type="button" class="btn btn-secondary" data-action="close-cart">Verder kiezen</button>
                <button type="button" class="btn" data-action="send">Bestellen</button>
            </div>
        </form>
    </dialog>
</main>
