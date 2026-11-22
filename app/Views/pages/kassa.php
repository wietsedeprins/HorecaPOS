<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar">
    <span class="brand" data-bind="device-name"><?= $e($appName) ?></span>
    <span class="topbar-actions" hidden data-staff-bar>
        <span data-bind="staff-name"></span>
        <button type="button" class="btn btn-light" data-action="lock">Vergrendelen</button>
    </span>
</header>
<main class="container pos">
    <p class="alert" role="alert" hidden data-bind="message"></p>
    <div class="alert printer-alert" role="status" hidden data-bind="printer-alert"></div>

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

    <!-- Tafeloverzicht -->
    <section data-when="floor" hidden>
        <div class="toolbar">
            <nav class="tabs" data-bind="zones" aria-label="Zones"></nav>
            <span class="spacer"></span>
            <button type="button" class="btn" data-action="new-counter">+ Toog</button>
            <button type="button" class="btn" data-action="new-takeaway">+ Meenemen</button>
            <button type="button" class="btn btn-secondary" hidden data-action="availability">Uitverkocht</button>
            <button type="button" class="btn btn-secondary" hidden data-action="drawer">Lade</button>
            <button type="button" class="btn btn-secondary" hidden data-action="tickets">Tickets</button>
            <button type="button" class="btn btn-secondary" hidden data-action="report">Rapport</button>
        </div>
        <div class="table-grid" data-bind="tables"></div>
        <h2 class="small-title" hidden data-bind="counter-title">Toog en meenemen</h2>
        <div class="table-grid" data-bind="counter-orders"></div>
    </section>

    <!-- Bestelscherm -->
    <section data-when="order" hidden>
        <div class="order-layout">
            <div class="order-menu">
                <nav class="tabs" data-bind="categories" aria-label="Categorieën"></nav>
                <div class="product-grid" data-bind="products"></div>
            </div>
            <aside class="order-ticket panel">
                <h2 data-bind="order-title"></h2>
                <p class="muted small" data-bind="order-sub"></p>
                <ol class="ticket-lines" data-bind="sent-lines"></ol>
                <h3 class="small-title" hidden data-bind="draft-title">Nieuw (nog niet verstuurd)</h3>
                <ol class="ticket-lines draft" data-bind="draft-lines"></ol>
                <div class="toolbar">
                    <label class="inline small">Gang
                        <select data-bind="course">
                            <option value="">—</option><option value="1">1 voorgerecht</option><option value="2">2 hoofdgerecht</option><option value="3">3 dessert</option>
                        </select>
                    </label>
                </div>
                <p class="ticket-total">Totaal <strong data-bind="order-total">€ 0,00</strong></p>
                <div class="toolbar">
                    <button type="button" class="btn btn-big" data-action="send" disabled>Versturen</button>
                    <button type="button" class="btn btn-secondary" data-action="order-back">Terug</button>
                </div>
                <div class="toolbar" hidden data-bind="pay-actions">
                    <button type="button" class="btn btn-big" data-action="checkout">Afrekenen</button>
                    <button type="button" class="btn btn-secondary" data-action="proforma">Rekening</button>
                </div>
                <div class="toolbar" hidden data-bind="order-actions">
                    <button type="button" class="btn btn-secondary btn-small" data-action="move">Andere tafel</button>
                    <button type="button" class="btn btn-secondary btn-small" data-action="merge">Tafel samenvoegen</button>
                    <button type="button" class="btn btn-danger btn-small" data-action="cancel-order">Bestelling annuleren</button>
                </div>
            </aside>
        </div>
        <div class="order-bar" data-bind="order-bar">
            <span class="grow" data-bind="order-bar-total"></span>
            <button type="button" class="btn btn-secondary" data-action="order-bar-view">Bestelling</button>
            <button type="button" class="btn" data-action="order-bar-send" disabled>Versturen</button>
        </div>
    </section>

    <!-- Afrekenen: regels kiezen (splitsen), samenvoegen, korting, betalingen -->
    <section data-when="checkout" hidden>
        <div class="checkout-layout">
            <div class="panel">
                <h2 data-bind="checkout-title">Afrekenen</h2>
                <div class="toolbar">
                    <button type="button" class="btn btn-secondary btn-small" data-action="select-all">Alles</button>
                    <button type="button" class="btn btn-secondary btn-small" data-action="select-none">Niets</button>
                    <button type="button" class="btn btn-secondary btn-small" data-action="add-order">+ Tafel mee afrekenen</button>
                    <button type="button" class="btn btn-secondary btn-small" data-action="ticket-discount">Korting op ticket</button>
                </div>
                <div data-bind="checkout-lines"></div>
            </div>
            <aside class="panel">
                <div data-bind="checkout-sums"></div>
                <h3 class="small-title" hidden data-bind="payments-title">Betalingen</h3>
                <div data-bind="checkout-payments"></div>
                <div class="pay-buttons">
                    <button type="button" class="btn" data-action="pay-cash">Cash</button>
                    <button type="button" class="btn" data-action="pay-card">Kaart</button>
                    <button type="button" class="btn btn-secondary" data-action="pay-voucher">Bon</button>
                    <button type="button" class="btn btn-secondary" data-action="pay-other">Overige</button>
                </div>
                <div class="toolbar">
                    <button type="button" class="btn btn-secondary btn-small" data-action="split-even">Gelijk verdelen</button>
                    <span class="muted small" data-bind="split-hint"></span>
                </div>
                <div class="toolbar">
                    <button type="button" class="btn btn-big" hidden data-action="confirm-pay">Bevestigen</button>
                    <button type="button" class="btn btn-secondary" data-action="checkout-back">Terug</button>
                </div>
            </aside>
        </div>
    </section>

    <!-- Ticket (scherm + afdrukken, 58 mm) -->
    <section class="panel" data-when="ticket" hidden>
        <h1 data-bind="ticket-heading">Ticket</h1>
        <div class="receipt-wrap" data-bind="ticket-receipt"></div>
        <div class="toolbar">
            <button type="button" class="btn btn-big" data-action="ticket-print">Afdrukken</button>
            <button type="button" class="btn btn-danger" hidden data-action="ticket-refund">Terugbetalen</button>
            <button type="button" class="btn btn-secondary" data-action="ticket-done">Klaar</button>
        </div>
    </section>

    <!-- Kassalade -->
    <section class="panel" data-when="drawer" hidden>
        <h1>Kassalade</h1>
        <div data-bind="drawer-body"></div>
        <p><button type="button" class="btn btn-secondary" data-action="drawer-back">Terug</button></p>
    </section>

    <!-- Recente tickets -->
    <section class="panel" data-when="tickets" hidden>
        <h1>Tickets</h1>
        <form class="toolbar" data-form="ticket-search">
            <label class="inline">Ticketnummer <input type="number" name="number" min="1" inputmode="numeric"></label>
            <button type="submit" class="btn btn-small">Zoeken</button>
        </form>
        <div class="list-buttons" data-bind="ticket-list"></div>
        <p><button type="button" class="btn btn-secondary" data-action="tickets-back">Terug</button></p>
    </section>

    <!-- X/Z-rapport -->
    <section class="panel" data-when="report" hidden>
        <h1 data-bind="report-heading">Rapport</h1>
        <div class="receipt-wrap" data-bind="report-receipt"></div>
        <div class="toolbar">
            <button type="button" class="btn" data-action="report-print">Afdrukken</button>
            <button type="button" class="btn btn-danger" hidden data-action="close-day">Dag afsluiten (Z-rapport)</button>
            <button type="button" class="btn btn-secondary" data-action="report-back">Terug</button>
        </div>
    </section>

    <section class="panel" data-when="availability" hidden>
        <h1>Uitverkocht</h1>
        <p class="muted">Tik op een product om het uitverkocht te zetten of weer beschikbaar te maken.</p>
        <div class="availability-list" data-bind="availability-list"></div>
        <p><button type="button" class="btn btn-secondary" data-action="availability-close">Klaar</button></p>
    </section>
</main>

<!-- Keuzevenster (varianten, extra's, managergoedkeuring, tafel kiezen) -->
<div class="modal" hidden data-bind="modal" role="dialog" aria-modal="true">
    <div class="modal-box panel">
        <h2 data-bind="modal-title"></h2>
        <div data-bind="modal-body"></div>
        <p class="alert" hidden data-bind="modal-message"></p>
        <div class="toolbar">
            <button type="button" class="btn" data-action="modal-ok">OK</button>
            <button type="button" class="btn btn-secondary" data-action="modal-cancel">Annuleren</button>
        </div>
    </div>
</div>
