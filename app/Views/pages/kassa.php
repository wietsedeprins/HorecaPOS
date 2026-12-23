<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="pos-head">
    <button type="button" class="head-btn head-back" hidden data-action="head-back" aria-label="Terug">‹</button>
    <span class="pos-title" data-bind="device-name"><?= $e($appName) ?></span>
    <span class="event-badge" hidden data-bind="event-badge"></span>
    <button type="button" class="head-btn" hidden data-action="search" aria-label="Product zoeken">🔍</button>
    <span class="head-staff" hidden data-staff-bar>
        <span class="head-name" data-bind="staff-name"></span>
        <button type="button" class="head-btn" data-action="lock" aria-label="Vergrendelen">🔒</button>
        <button type="button" class="head-btn" data-action="menu" aria-label="Menu" aria-haspopup="menu" aria-expanded="false">☰</button>
    </span>
</header>

<!-- Menu ☰ (U8, U11, U14): bijzaken, thema en lettergrootte per toestel -->
<div class="menu-backdrop" hidden data-action="menu-close"></div>
<div class="pos-menu" role="menu" hidden data-bind="menu">
    <button type="button" class="menu-item" role="menuitem" hidden data-action="availability">🚫 Uitverkocht</button>
    <button type="button" class="menu-item" role="menuitem" hidden data-action="drawer">💶 Kassalade</button>
    <button type="button" class="menu-item" role="menuitem" hidden data-action="tickets">🧾 Tickets</button>
    <button type="button" class="menu-item" role="menuitem" hidden data-action="deposit-return">♻️ Leeggoed terug</button>
    <button type="button" class="menu-item" role="menuitem" hidden data-action="report">📊 X/Z-rapport</button>
    <button type="button" class="menu-item" role="menuitem" hidden data-action="volunteer">🙋 Vrijwilliger toevoegen</button>
    <div class="menu-rule"></div>
    <div class="menu-label" id="menu-theme">Thema op dit toestel</div>
    <div class="seg" role="group" aria-labelledby="menu-theme" data-pref="theme">
        <button type="button" data-value="light">Licht</button>
        <button type="button" data-value="dark">Donker</button>
        <button type="button" data-value="auto">Automatisch</button>
    </div>
    <div class="menu-label" id="menu-size">Letters</div>
    <div class="seg" role="group" aria-labelledby="menu-size" data-pref="size">
        <button type="button" data-value="normal">Normaal</button>
        <button type="button" data-value="large">Groot</button>
    </div>
    <div class="menu-rule"></div>
    <button type="button" class="menu-item" role="menuitem" data-action="lock">🔒 Vergrendelen</button>
</div>

<main class="pos-main" data-bind="main">
    <p class="alert" role="alert" hidden data-bind="message"></p>
    <div class="alert printer-alert" role="status" hidden data-bind="printer-alert"></div>
    <div class="alert printer-alert" role="status" hidden data-bind="terminal-alert"></div>
    <div class="alert printer-alert" role="status" hidden data-bind="stock-alert"></div>

    <section class="panel narrow" data-when="unpaired" hidden>
        <h1>Dit toestel is niet gekoppeld</h1>
        <p><a class="btn" data-link="koppelen" href="#">Toestel koppelen</a></p>
    </section>

    <section class="pos-pad" data-when="tiles" hidden>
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

    <!-- Tafeloverzicht (U7, U8) -->
    <section class="pos-pad" data-when="floor" hidden>
        <div class="floor-bar">
            <nav class="zone-tabs" data-bind="zones" aria-label="Zones"></nav>
            <span class="spacer"></span>
            <button type="button" class="btn btn-outline" hidden data-action="qr">QR</button>
            <button type="button" class="btn" data-action="new-counter">+ Toog</button>
            <button type="button" class="btn btn-outline" data-action="new-takeaway">+ Meenemen</button>
        </div>
        <div hidden data-bind="counter-box">
            <h2 class="sub-title">Toog en meenemen</h2>
            <div class="table-grid" data-bind="counter-orders"></div>
            <h2 class="sub-title">Tafels</h2>
        </div>
        <div class="table-grid" data-bind="tables"></div>
        <p class="floor-legend" aria-hidden="true">
            <span><i class="lg-free"></i>vrij</span><span><i class="lg-busy"></i>bezet</span><span><i class="lg-ready"></i>klaar in keuken</span><span>⏱ lang niets besteld</span>
        </p>
    </section>

    <!-- Bestelscherm (U1–U6): op de gsm producten + uitschuifpaneel, op de tablet twee kolommen -->
    <section class="order-screen" data-when="order" hidden>
        <div class="order-left">
            <div class="order-scroll" data-bind="order-scroll">
                <div class="search-row" hidden data-bind="search-row">
                    <input type="search" data-bind="search" placeholder="Zoek een product, bv. duv" autocomplete="off" aria-label="Product zoeken">
                    <button type="button" class="btn btn-secondary" data-action="search-close">Sluit</button>
                </div>
                <div class="product-grid" data-bind="products"></div>
            </div>
            <nav class="cat-tabs" data-bind="categories" aria-label="Categorieën"></nav>
        </div>

        <div class="sheet-backdrop" hidden data-action="sheet-close"></div>
        <aside class="order-panel" data-bind="order-panel" aria-label="Bestelling">
            <div class="sheet-grab" data-bind="sheet-grab"><i></i></div>
            <div class="op-head">
                <div class="op-title">
                    <h2 data-bind="order-title"></h2>
                    <span class="muted small" data-bind="order-sub"></span>
                </div>
                <button type="button" class="btn btn-small btn-secondary member-btn" hidden data-action="member-toggle" aria-pressed="false">Lid</button>
                <button type="button" class="head-btn op-close" data-action="sheet-close" aria-label="Sluiten">✕</button>
            </div>
            <div class="op-lines" data-bind="op-lines">
                <p class="muted center op-empty" data-bind="order-empty">Tik op een product om het toe te voegen.</p>
                <h3 class="line-group" hidden data-bind="draft-title">Nieuw · nog niet verstuurd</h3>
                <ol class="ticket-lines draft" data-bind="draft-lines"></ol>
                <p class="muted small swipe-tip" hidden data-bind="swipe-tip">Tip: veeg een regel naar links om hem te verwijderen.</p>
                <h3 class="line-group" hidden data-bind="sent-title">Al verstuurd</h3>
                <ol class="ticket-lines" data-bind="sent-lines"></ol>
            </div>
            <div class="op-foot">
                <label class="course-row">Gang
                    <select data-bind="course">
                        <option value="">—</option><option value="1">1 voorgerecht</option><option value="2">2 hoofdgerecht</option><option value="3">3 dessert</option>
                    </select>
                </label>
                <p class="ticket-total"><span>Totaal</span> <strong data-bind="order-total">€ 0,00</strong></p>
                <div class="op-buttons">
                    <button type="button" class="btn btn-outline btn-big" hidden data-action="checkout">Afrekenen</button>
                    <button type="button" class="btn btn-big" data-action="send" disabled>Versturen</button>
                </div>
                <div class="op-more" hidden data-bind="order-actions">
                    <button type="button" class="btn btn-small btn-outline" hidden data-action="proforma">Rekening</button>
                    <button type="button" class="btn btn-small btn-outline" hidden data-action="label">Naam</button>
                    <button type="button" class="btn btn-small btn-outline" hidden data-action="split">Splitsen</button>
                    <button type="button" class="btn btn-small btn-outline" data-action="move">Andere tafel</button>
                    <button type="button" class="btn btn-small btn-outline" data-action="merge">Samenvoegen</button>
                    <button type="button" class="btn btn-small btn-danger-outline" data-action="cancel-order">Annuleren</button>
                </div>
            </div>
        </aside>

        <div class="order-bar">
            <button type="button" class="order-bar-sum" data-action="sheet-open">
                <strong data-bind="order-bar-total"></strong>
                <span data-bind="order-bar-hint"></span>
            </button>
            <button type="button" class="btn btn-big" data-action="order-bar-send" disabled>Versturen</button>
        </div>
    </section>

    <!-- Afrekenen (U9): gsm in twee stappen (data-step), tablet naast elkaar -->
    <section class="checkout-screen" data-when="checkout" data-step="1" hidden>
        <div class="co-lines">
            <div class="co-scroll">
                <h2 class="sub-title">Wat betaalt deze klant?</h2>
                <div class="toolbar">
                    <button type="button" class="btn btn-secondary btn-small" data-action="select-all">Alles</button>
                    <button type="button" class="btn btn-secondary btn-small" data-action="select-none">Niets</button>
                    <button type="button" class="btn btn-outline btn-small" data-action="add-order">+ Tafel mee afrekenen</button>
                    <button type="button" class="btn btn-outline btn-small" data-action="ticket-discount">Korting op ticket</button>
                </div>
                <div data-bind="checkout-lines"></div>
            </div>
            <div class="co-bar">
                <div class="co-bar-sum"><span>Stap 1 van 2 · te betalen</span><strong data-bind="step1-total"></strong></div>
                <button type="button" class="btn btn-big" data-action="checkout-next">Verder →</button>
            </div>
        </div>
        <aside class="co-pay">
            <div class="co-scroll">
                <div class="due">
                    <span data-bind="due-label">Te betalen</span>
                    <strong data-bind="due-amount"></strong>
                    <span class="muted small" data-bind="due-sub"></span>
                </div>
                <div data-bind="checkout-sums"></div>
                <h3 class="line-group" hidden data-bind="payments-title">Betalingen</h3>
                <div data-bind="checkout-payments"></div>
                <div class="pay-methods" data-bind="pay-methods">
                    <button type="button" class="pay-method" data-action="pay-cash"><i aria-hidden="true">💶</i>Cash</button>
                    <button type="button" class="pay-method" data-action="pay-card"><i aria-hidden="true">💳</i>Kaart</button>
                    <button type="button" class="pay-method" hidden data-action="pay-tokens"><i aria-hidden="true">🎫</i><span data-bind="tokens-label">Drankkaart</span></button>
                    <button type="button" class="pay-method" hidden data-action="pay-balance"><i aria-hidden="true">👤</i><span data-bind="balance-label">Saldo lid</span></button>
                    <button type="button" class="pay-method" data-action="pay-voucher"><i aria-hidden="true">🎟</i>Bon</button>
                    <button type="button" class="pay-method" data-action="pay-other"><i aria-hidden="true">…</i>Overige</button>
                </div>
                <!-- Cash: snelle bedragen en wisselgeld (U9) -->
                <div class="cash-panel" hidden data-bind="cash-panel">
                    <label>Gegeven <input inputmode="decimal" autocomplete="off" data-bind="cash-given"></label>
                    <div class="quick-cash" data-bind="cash-quick"></div>
                    <div class="change-box"><span data-bind="change-label">Wisselgeld</span><strong data-bind="change-amount">€ 0,00</strong></div>
                    <button type="button" class="btn btn-big btn-block" data-action="cash-confirm">Bevestig cash</button>
                </div>
                <!-- Kaart via de terminal (Sprint 7): fooi, versturen, wachten, resultaat -->
                <div class="term-panel" hidden data-bind="term-panel">
                    <div data-bind="term-setup">
                        <h3 class="line-group">Fooi</h3>
                        <div class="quick-cash" data-bind="tip-quick"></div>
                        <div class="change-box"><span data-bind="term-label">Op de terminal</span><strong data-bind="term-total"></strong></div>
                        <button type="button" class="btn btn-big btn-block" data-action="term-send">Naar terminal</button>
                        <button type="button" class="btn btn-outline btn-small btn-block" data-action="card-manual">Kaart manueel (terminal werkt niet)</button>
                    </div>
                    <div hidden data-bind="term-wait">
                        <div class="term-wait" role="status" aria-live="polite"><span class="spinner" aria-hidden="true"></span><strong data-bind="term-wait-text"></strong></div>
                        <p class="muted small" data-bind="term-wait-sub"></p>
                        <button type="button" class="btn btn-danger-outline btn-block" data-action="term-cancel">Annuleren op de terminal</button>
                    </div>
                    <div hidden data-bind="term-result">
                        <p class="alert" data-bind="term-error"></p>
                        <div class="toolbar">
                            <button type="button" class="btn" data-action="term-retry">Opnieuw proberen</button>
                            <button type="button" class="btn btn-outline" data-action="card-manual">Kaart manueel</button>
                        </div>
                    </div>
                </div>
                <div class="unattached-use" data-bind="unattached-use"></div>
                <div class="toolbar">
                    <button type="button" class="btn btn-outline btn-small" data-action="split-even">Gelijk verdelen</button>
                    <span class="muted small" data-bind="split-hint"></span>
                </div>
            </div>
            <div class="co-foot">
                <button type="button" class="btn btn-big btn-block" hidden data-action="confirm-pay">Bevestigen</button>
            </div>
        </aside>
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

<!-- Bevestiging na betalen (U10) -->
<div class="paid-screen" hidden data-bind="paid" role="status" aria-live="assertive">
    <div class="paid-check" aria-hidden="true">✓</div>
    <h2>Betaald</h2>
    <p data-bind="paid-amount"></p>
    <div class="paid-change" hidden data-bind="paid-change-box"><span>Wisselgeld</span><strong data-bind="paid-change"></strong></div>
    <p class="paid-print" data-bind="paid-print"></p>
    <div class="paid-actions">
        <button type="button" class="btn btn-light" hidden data-action="paid-print">🖨 Ticket afdrukken</button>
        <button type="button" class="btn btn-light" data-action="paid-ticket">Ticket bekijken</button>
        <button type="button" class="btn btn-light" data-action="paid-done">Naar de tafels</button>
    </div>
    <p class="paid-hint" data-bind="paid-hint"></p>
</div>

<div class="toast" role="status" aria-live="polite" hidden data-bind="toast"></div>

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
