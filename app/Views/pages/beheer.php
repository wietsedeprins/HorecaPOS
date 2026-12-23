<?php /** @var callable $e */ /** @var string $appName */ ?>
<?php require __DIR__ . '/../partials/admin-icons.php'; ?>
<div class="admin-shell">
    <!-- Sprint 19: zijbalk met de onderdelen per groep. data-main/data-group/data-tab blijven de haakjes voor beheer.js. -->
    <aside class="sidebar" id="beheer-nav" data-when="auth" hidden>
        <div class="side-logo">
            <span class="side-mark" aria-hidden="true" data-bind="org-initial">H</span>
            <span class="side-logo-text"><b data-bind="org-name"><?= $e($appName) ?></b><small><?= $e($appName) ?> · Beheer</small></span>
        </div>
        <nav class="side-nav" aria-label="Beheer">
            <div class="side-group" data-group="start">
                <button type="button" class="side-item" data-tab="start" data-main="start"><svg class="ico" aria-hidden="true"><use href="#i-home"/></svg><span>Start</span></button>
            </div>
            <div class="side-group" data-group="verkoop">
                <button type="button" class="side-label" data-main="verkoop">Verkoop</button>
                <button type="button" class="side-item" data-tab="catalog"><svg class="ico" aria-hidden="true"><use href="#i-tag"/></svg><span>Catalogus</span></button>
                <button type="button" class="side-item" data-tab="floor"><svg class="ico" aria-hidden="true"><use href="#i-grid"/></svg><span>Zaalplan</span></button>
                <button type="button" class="side-item" data-tab="stock"><svg class="ico" aria-hidden="true"><use href="#i-box"/></svg><span>Voorraad</span></button>
                <button type="button" class="side-item" data-tab="deposits"><svg class="ico" aria-hidden="true"><use href="#i-box"/></svg><span>Waarborgen en leeggoed</span></button>
                <button type="button" class="side-item" data-tab="qr"><svg class="ico" aria-hidden="true"><use href="#i-qr"/></svg><span>QR-bestellen</span></button>
            </div>
            <div class="side-group" data-group="cijfers">
                <button type="button" class="side-label" data-main="cijfers">Cijfers</button>
                <button type="button" class="side-item" data-tab="reports"><svg class="ico" aria-hidden="true"><use href="#i-receipt"/></svg><span>Dagafsluiting (X/Z)</span></button>
                <button type="button" class="side-item" data-tab="analytics"><svg class="ico" aria-hidden="true"><use href="#i-chart"/></svg><span>Rapporten</span></button>
                <button type="button" class="side-item" data-tab="annual"><svg class="ico" aria-hidden="true"><use href="#i-chart"/></svg><span>Jaaroverzicht</span></button>
                <button type="button" class="side-item" data-tab="activity"><svg class="ico" aria-hidden="true"><use href="#i-pulse"/></svg><span>Activiteit</span></button>
                <button type="button" class="side-item" data-tab="offline"><svg class="ico" aria-hidden="true"><use href="#i-list"/></svg><span>Offline verkopen</span></button>
            </div>
            <div class="side-group" data-group="vereniging">
                <button type="button" class="side-label" data-main="vereniging">Vereniging</button>
                <button type="button" class="side-item" data-tab="club"><svg class="ico" aria-hidden="true"><use href="#i-flag"/></svg><span>Leden en drankkaarten</span></button>
            </div>
            <div class="side-group" data-group="team">
                <button type="button" class="side-label" data-main="team">Team</button>
                <button type="button" class="side-item" data-tab="users"><svg class="ico" aria-hidden="true"><use href="#i-users"/></svg><span>Personeel</span></button>
                <button type="button" class="side-item" data-tab="roles"><svg class="ico" aria-hidden="true"><use href="#i-shield"/></svg><span>Rollen</span></button>
            </div>
            <div class="side-group" data-group="toestellen">
                <button type="button" class="side-label" data-main="toestellen">Toestellen</button>
                <button type="button" class="side-item" data-tab="devices"><svg class="ico" aria-hidden="true"><use href="#i-tablet"/></svg><span>Kassa's en schermen</span></button>
                <button type="button" class="side-item" data-tab="printers"><svg class="ico" aria-hidden="true"><use href="#i-printer"/></svg><span>Printers</span></button>
                <button type="button" class="side-item" data-tab="terminals"><svg class="ico" aria-hidden="true"><use href="#i-card"/></svg><span>Betaalterminal</span></button>
                <button type="button" class="side-item" data-tab="hardware"><svg class="ico" aria-hidden="true"><use href="#i-cpu"/></svg><span>Hardware</span></button>
            </div>
            <div class="side-group" data-group="instellingen">
                <button type="button" class="side-label" data-main="instellingen">Instellingen</button>
                <button type="button" class="side-item" data-tab="settings"><svg class="ico" aria-hidden="true"><use href="#i-cog"/></svg><span>Organisatie en functies</span></button>
                <button type="button" class="side-item" data-tab="locations"><svg class="ico" aria-hidden="true"><use href="#i-pin"/></svg><span>Vestigingen</span></button>
                <button type="button" class="side-item" data-tab="billing"><svg class="ico" aria-hidden="true"><use href="#i-euro"/></svg><span>Abonnement</span></button>
                <button type="button" class="side-item" data-tab="audit"><svg class="ico" aria-hidden="true"><use href="#i-list"/></svg><span>Audit-log</span></button>
            </div>
            <div class="side-group" data-group="account" hidden>
                <button type="button" class="side-item" data-tab="account" hidden><span>Mijn account</span></button>
            </div>
        </nav>
        <div class="side-user">
            <button type="button" class="side-me" data-action="my-account" title="Mijn account: wachtwoord, PIN, tweestapsverificatie">
                <span class="avatar" aria-hidden="true" data-bind="user-initials"></span>
                <span class="side-me-text"><b data-bind="user-name"></b><small data-bind="user-sub"></small></span>
            </button>
            <a class="icon-btn" href="help" target="_blank" rel="noopener" data-bind="help-link" title="Hulp bij dit onderdeel" aria-label="Hulp bij dit onderdeel"><svg class="ico" aria-hidden="true"><use href="#i-help"/></svg></a>
            <button type="button" class="icon-btn" data-action="logout" title="Afmelden" aria-label="Afmelden"><svg class="ico" aria-hidden="true"><use href="#i-out"/></svg></button>
        </div>
    </aside>
    <button type="button" class="nav-backdrop" data-action="nav-close" aria-label="Menu sluiten" tabindex="-1"></button>

    <div class="admin-body">
        <header class="admin-topbar" data-when="auth" hidden>
            <button type="button" class="icon-btn" data-action="nav-toggle" aria-controls="beheer-nav" aria-expanded="false" aria-label="Menu"><svg class="ico" aria-hidden="true"><use href="#i-menu"/></svg></button>
            <span class="side-mark small-mark" aria-hidden="true" data-bind="org-initial">H</span>
            <b class="admin-topbar-title" data-bind="org-name"><?= $e($appName) ?></b>
        </header>

<main class="admin-main">
    <div class="auth-logo"><span class="side-mark" aria-hidden="true"><?= $e(mb_substr($appName, 0, 1)) ?></span><span><b><?= $e($appName) ?></b><small>Beheer</small></span></div>
    <p class="alert" role="alert" hidden data-bind="message"></p>
    <div class="alert printer-alert" role="status" hidden data-bind="billing-alert"></div>

    <section class="panel narrow" data-when="guest" hidden>
        <h1>Aanmelden</h1>
        <form data-form="login" class="form">
            <label>E-mailadres <input type="email" name="email" autocomplete="username" required></label>
            <label>Wachtwoord <input type="password" name="password" autocomplete="current-password" required></label>
            <button type="submit" class="btn">Aanmelden</button>
        </form>
        <p><button type="button" class="btn btn-secondary btn-small" data-action="forgot">Wachtwoord vergeten?</button></p>
        <form data-form="forgot" class="form" hidden>
            <label>Je e-mailadres <input type="email" name="email" autocomplete="username" required></label>
            <button type="submit" class="btn">Stuur een link</button>
        </form>
    </section>

    <section class="panel narrow" data-when="reset" hidden>
        <h1>Nieuw wachtwoord</h1>
        <form data-form="reset" class="form">
            <label>Nieuw wachtwoord (minstens 12 tekens) <input type="password" name="password" minlength="12" autocomplete="new-password" required></label>
            <label>Nog eens <input type="password" name="password2" minlength="12" autocomplete="new-password" required></label>
            <button type="submit" class="btn">Wachtwoord instellen</button>
        </form>
    </section>

    <section class="panel narrow" data-when="mfa-verify" hidden>
        <h1>Tweestapsverificatie</h1>
        <p>Geef de 6-cijferige code uit je authenticator-app in. Toestel kwijt? Gebruik een herstelcode.</p>
        <form data-form="mfa-verify" class="form">
            <label>Code <input name="code" class="code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="11" required></label>
            <button type="submit" class="btn">Bevestigen</button>
        </form>
        <p><button type="button" class="btn btn-secondary" data-action="restart-login">Opnieuw aanmelden</button></p>
    </section>

    <section class="panel narrow" data-when="mfa-enroll" hidden>
        <h1>Tweestapsverificatie instellen</h1>
        <p>Verplicht voor beheer. Scan de QR-code met een authenticator-app (bv. de app Wachtwoorden op iPhone/Mac,
            Google of Microsoft Authenticator, 1Password) en geef de code in die de app toont.</p>
        <p class="center"><img data-bind="mfa-qr" alt="QR-code voor je authenticator-app" class="qr" hidden></p>
        <p class="muted">Kun je niet scannen? Geef deze sleutel handmatig in: <code data-bind="mfa-secret"></code></p>
        <form data-form="mfa-enroll" class="form">
            <label>Code uit de app <input name="code" class="code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
            <button type="submit" class="btn">Instellen</button>
        </form>
    </section>

    <section class="panel narrow" data-when="mfa-codes" hidden>
        <h1>Je herstelcodes</h1>
        <p><strong>Bewaar deze codes nu</strong> in je wachtwoordbeheerder of op papier. Elke code werkt één keer,
            als je je telefoon kwijt bent. Je ziet ze maar één keer.</p>
        <ol class="recovery-codes" data-bind="mfa-codes"></ol>
        <p><button type="button" class="btn" data-action="codes-saved">Ik heb ze bewaard</button></p>
    </section>

    <div data-when="auth" hidden>
        <header class="page-head">
            <p class="page-crumb" data-bind="page-crumb"></p>
            <h1 class="page-title" data-bind="page-title">Beheer</h1>
        </header>

        <div data-panel="start" hidden>
            <h2>Start</h2>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="sc-location"></select></label>
                <span class="muted small" data-bind="dash-day"></span>
            </div>
            <!-- Sprint 19: kerncijfers van vandaag (alleen met het recht om rapporten te zien). -->
            <div data-bind="dash" hidden>
                <div class="kpi-grid">
                    <div class="kpi"><small>Omzet vandaag</small><b data-bind="dash-net">—</b><em data-bind="dash-compare"></em></div>
                    <div class="kpi"><small>Tickets</small><b data-bind="dash-count">—</b><em data-bind="dash-count-compare"></em></div>
                    <div class="kpi"><small>Gemiddeld ticket</small><b data-bind="dash-average">—</b><em data-bind="dash-tips"></em></div>
                    <div class="kpi"><small>Open bestellingen</small><b data-bind="dash-open">—</b><em data-bind="dash-open-tables"></em></div>
                </div>
            </div>
            <div class="dash-grid" data-bind="dash-grid">
                <section class="panel" data-bind="dash-chart-card" hidden>
                    <h3 class="dash-card-title">Omzet laatste 7 dagen</h3>
                    <div class="bars" data-bind="dash-bars" role="img"></div>
                </section>
                <section class="panel">
                    <h3 class="dash-card-title">Klaar om te verkopen?</h3>
                    <p class="muted small">Deze lijst wijzigt niets; tik op een punt om het op te lossen.</p>
                    <ul class="check-list" data-bind="sc-items"></ul>
                    <p><button type="button" class="btn btn-small btn-secondary" data-action="sc-refresh">Opnieuw controleren</button></p>
                </section>
            </div>
        </div>

        <section class="panel" data-panel="settings" hidden>
            <h2>Organisatie en functies</h2>
            <h3 class="small-title">Organisatie: btw en ticket</h3>
            <form class="form sc-settings" data-form="sc-settings">
                <label>Btw
                    <select name="vat_regime" data-bind="sc-regime">
                        <option value="exempt">Niet btw-plichtig (vereniging)</option>
                        <option value="liable">Btw-plichtig</option>
                    </select>
                </label>
                <label>Naam op het ticket
                    <input name="receipt_name" maxlength="150" data-bind="sc-receipt-name" placeholder="leeg = naam van de organisatie">
                </label>
                <p class="muted small" data-bind="sc-preview"></p>
                <div><button type="submit" class="btn" data-bind="sc-save">Bewaren</button></div>
            </form>
            <p class="muted small" data-bind="sc-readonly" hidden>Alleen de eigenaar kan deze instellingen wijzigen.</p>
            <h3 class="small-title">Functies</h3>
            <p class="muted small">Zet uit wat je vereniging (nog) niet gebruikt. Uitgezet verdwijnt het uit Beheer en van de kassa; je gegevens blijven bewaard en komen terug als je het weer aanzet.</p>
            <form class="form" data-form="features">
                <label class="check"><input type="checkbox" name="tokens" data-bind="ft-tokens"> Drankkaart (kaart met vakjes)</label>
                <label class="check"><input type="checkbox" name="members" data-bind="ft-members"> Ledenbeheer (ledenlijst, lidgeld, lidkaarten, digitale drankkaart)</label>
                <label class="check"><input type="checkbox" name="member_prices" data-bind="ft-member_prices"> Ledenprijzen (knop Lid op de kassa)</label>
                <label class="check"><input type="checkbox" name="events" data-bind="ft-events"> Evenementen (evenementprijzen en -rapport)</label>
                <label class="check"><input type="checkbox" name="stock" data-bind="ft-stock"> Voorraad</label>
                <div><button type="submit" class="btn" data-bind="ft-save">Functies bewaren</button></div>
            </form>
            <p class="muted small" data-bind="ft-readonly" hidden>Alleen de eigenaar kan functies aan- of uitzetten.</p>
        </section>

        <section class="panel" data-panel="qr" hidden>
            <h2>QR-bestellen</h2>
            <p class="muted small">Gasten scannen de QR-code op hun tafel en bestellen met hun gsm. De bediening bevestigt de bestelling aan de kassa; daarna gaat ze naar keuken en bar. Betalen gebeurt zoals altijd aan de toog of aan tafel.</p>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="qr-location"></select></label>
            </div>
            <p class="alert" data-bind="qr-module" hidden></p>
            <form class="form narrow" data-form="qr-settings">
                <label class="check"><input type="checkbox" name="enabled"> <span>QR-bestellen aan in deze vestiging</span></label>
                <label class="check"><input type="checkbox" name="requires_confirmation"> <span>De bediening bevestigt elke QR-bestelling (aangeraden)</span></label>
                <label class="check"><input type="checkbox" name="only_when_open"> <span>Alleen zolang er een kassa open is (kassalade geopend)</span></label>
                <label>Maximumbedrag per QR-bestelling (€) <input name="max_amount" inputmode="decimal" maxlength="7"></label>
                <div><button type="submit" class="btn">Bewaren</button></div>
            </form>
            <h3 class="small-title">Tafels</h3>
            <div class="toolbar">
                <a class="btn btn-secondary" data-bind="qr-print" target="_blank" rel="noopener" href="qr-kaarten">QR-kaartjes afdrukken</a>
                <button type="button" class="btn btn-secondary" data-action="qr-new-codes">Nieuwe codes voor alle tafels</button>
            </div>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Tafel</th><th>Zone</th><th>QR</th><th></th></tr></thead>
                <tbody data-bind="qr-tables"></tbody>
            </table></div>
            <h3 class="small-title">QR-punten zonder tafel</h3>
            <p class="muted small">Eén QR-code voor een plek: de toog, een feesttent, een evenement. Gasten geven hun voornaam, krijgen een bestelnummer en halen af aan de toog.</p>
            <form class="toolbar" data-form="qr-point">
                <label class="inline">Naam <input name="name" maxlength="40" required placeholder="bv. Feesttent"></label>
                <label class="inline">Alleen tijdens <select name="event_id" data-bind="qr-point-events"></select></label>
                <button type="submit" class="btn btn-secondary">+ QR-punt</button>
            </form>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>QR-punt</th><th>Wanneer</th><th>QR</th><th></th></tr></thead>
                <tbody data-bind="qr-points"></tbody>
            </table></div>
        </section>

        <section class="panel" data-panel="locations" hidden>
            <h2>Vestigingen</h2>
            <p class="muted small">Meerdere zaken onder één vereniging: elk met eigen kassa's, zaalplan, printers, kassalade en Z-rapporten. De catalogus, de leden en de drankkaarten zijn gedeeld.</p>
            <div data-locations-body></div>
        </section>

        <section class="panel" data-panel="billing" hidden>
            <h2>Abonnement</h2>
            <div data-bind="bi-body"></div>
        </section>

        <section class="panel" data-panel="club" hidden>
            <h2>Vereniging</h2>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="cl-location"></select></label>
            </div>
            <div class="club-sub" data-bind="cl-views">
                <button type="button" class="tab btn-small active" data-cl-view="events">Evenementen</button>
                <button type="button" class="tab btn-small" data-cl-view="cashbook">Kasboek</button>
                <button type="button" class="tab btn-small" data-cl-view="presence">Aanwezigheden</button>
                <button type="button" class="tab btn-small" data-cl-view="members">Leden</button>
                <button type="button" class="tab btn-small" data-cl-view="settings">Drankkaart en ledenprijzen</button>
            </div>
            <div data-bind="cl-body"></div>
        </section>

        <section class="panel" data-panel="users" hidden>
            <h2>Personeel</h2>
            <label class="inline small"><input type="checkbox" data-bind="users-archived"> Toon verwijderd</label>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Naam</th><th>E-mail</th><th>Rol</th><th>PIN</th><th>Status</th><th></th></tr></thead>
                <tbody data-bind="users"></tbody>
            </table></div>
            <h3>Nieuwe medewerker</h3>
            <form data-form="user-create" class="form grid-form">
                <label>Naam op de kassa <input name="display_name" maxlength="50" required></label>
                <label>Volledige naam (optioneel) <input name="full_name" maxlength="150"></label>
                <label>Vestiging <select name="location_id" data-bind="location-options" required></select></label>
                <label>Rol <select name="role_id" data-bind="role-options" required></select></label>
                <label>Kassa-PIN (4-6 cijfers; eigenaar en manager: 6; optioneel) <input name="pin" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off"></label>
                <label>E-mail (alleen voor beheer) <input type="email" name="email"></label>
                <label>Wachtwoord beheer (min. 12 tekens) <input type="password" name="password" minlength="12" autocomplete="new-password"></label>
                <button type="submit" class="btn">Toevoegen</button>
            </form>
        </section>

        <section class="panel" data-panel="catalog" hidden>
            <h2>Catalogus</h2>
            <nav class="tabs subtabs" aria-label="Catalogus">
                <button type="button" class="tab" data-cat-tab="products">Producten</button>
                <button type="button" class="tab" data-cat-tab="categories">Categorieën</button>
                <button type="button" class="tab" data-cat-tab="areas">Afdelingen</button>
                <button type="button" class="tab" data-cat-tab="modifiers">Extra's</button>
                <button type="button" class="tab" data-cat-tab="menus">Menu's</button>
                <button type="button" class="tab" data-cat-tab="translations">Vertalingen</button>
                <button type="button" class="tab" data-cat-tab="import">Importeren</button>
            </nav>
            <div data-cat-body></div>
        </section>

        <section class="panel" data-panel="floor" hidden>
            <h2>Zaalplan</h2>
            <div data-floor-body></div>
        </section>

        <section class="panel" data-panel="devices" hidden>
            <h2>Toestellen</h2>
            <label class="inline small"><input type="checkbox" data-bind="devices-archived"> Toon verwijderd</label>
            <p class="code-box" hidden data-bind="pairing"></p>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Naam</th><th>Type</th><th>Status</th><th>Laatst gezien (UTC)</th><th></th></tr></thead>
                <tbody data-bind="devices"></tbody>
            </table></div>
            <h3>Toestel toevoegen</h3>
            <form data-form="device-create" class="form grid-form">
                <label>Naam <input name="name" maxlength="64" placeholder="Kassa toog" required></label>
                <label>Vestiging <select name="location_id" data-bind="location-options" required></select></label>
                <label>Type
                    <select name="type" required>
                        <option value="pos">Vaste kassa</option>
                        <option value="tablet">Tablet</option>
                        <option value="handheld">Handheld</option>
                        <option value="kds">Keuken-/barscherm</option>
                        <option value="print_bridge">Print-bridge</option>
                        <option value="kiosk">Kiosk (zelf bestellen en betalen)</option>
                    </select>
                </label>
                <button type="submit" class="btn">Koppelcode maken</button>
                <p class="muted small" data-bind="kiosk-price" hidden></p>
            </form>
        </section>

        <section class="panel" data-panel="roles" hidden>
            <h2>Rollen en rechten</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Rol</th><th>Rechten</th></tr></thead>
                <tbody data-bind="roles"></tbody>
            </table></div>
        </section>

        <section class="panel" data-panel="reports" hidden>
            <h2>Dagafsluiting (X/Z)</h2>
            <p class="muted small" data-bind="report-vat-note" hidden>Tickets zijn <strong>geen geldige btw-kastickets</strong> zolang HorecaPOS niet GKS 2.0-gecertificeerd is.</p>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="report-location"></select></label>
                <button type="button" class="btn btn-small" data-action="report-x">X-rapport (nu)</button>
                <button type="button" class="btn btn-small btn-secondary" data-action="journal-verify">Journaal controleren</button>
                <span data-bind="journal-result"></span>
            </div>
            <div class="grid">
                <div>
                    <h3 class="small-title">Z-rapporten</h3>
                    <div class="list-buttons" data-bind="z-list"></div>
                    <h3 class="small-title">Tickets</h3>
                    <div class="toolbar">
                        <label class="inline">Bedrijfsdag <input type="date" data-bind="ticket-date"></label>
                        <button type="button" class="btn btn-small btn-secondary" data-action="ticket-load">Tonen</button>
                    </div>
                    <div class="list-buttons" data-bind="bo-ticket-list"></div>
                </div>
                <div>
                    <div class="toolbar" hidden data-bind="bo-receipt-actions">
                        <button type="button" class="btn btn-small" data-action="bo-print">Afdrukken</button>
                        <a class="btn btn-small btn-secondary" hidden data-bind="z-csv" href="#">CSV (Excel)</a>
                    </div>
                    <div class="receipt-wrap" data-bind="bo-receipt"><p class="muted">Kies een rapport of ticket.</p></div>
                </div>
            </div>
        </section>

        <section class="panel annual-panel" data-panel="annual" hidden>
            <h2>Jaaroverzicht</h2>
            <p class="muted small no-print">Voor de algemene vergadering en de boekhouder: alles wat door de kassa en het kasboek ging in één boekjaar,
                volgens het minimumschema voor kleine vzw's. Afdrukken bewaart als PDF via je browser.</p>
            <div class="toolbar period-bar no-print">
                <label class="inline">Boekjaar <select data-bind="ar-year"></select></label>
                <label class="inline">Vestiging <select data-bind="ar-location"></select></label>
                <button type="button" class="btn btn-small" data-action="ar-print">Afdrukken / PDF</button>
                <button type="button" class="btn btn-small btn-secondary" data-action="ar-xlsx">Excel</button>
                <button type="button" class="btn btn-small btn-secondary" data-action="ar-csv">CSV</button>
            </div>
            <div data-bind="ar-body" class="annual-report"></div>
            <details class="no-print annual-settings">
                <summary>Boekjaar en rubrieken instellen</summary>
                <div data-bind="ar-settings"></div>
            </details>
        </section>

        <section class="panel" data-panel="analytics" hidden>
            <h2>Rapporten</h2>
            <div class="alert printer-alert" hidden data-bind="archive-reminder"></div>
            <div class="toolbar period-bar">
                <label class="inline">Vestiging <select data-bind="an-location"></select></label>
                <label class="inline">Periode <select data-bind="an-preset">
                    <option value="today">Vandaag</option><option value="yesterday">Gisteren</option>
                    <option value="this-week">Deze week</option><option value="last-week">Vorige week</option>
                    <option value="this-month" selected>Deze maand</option><option value="last-month">Vorige maand</option>
                    <option value="custom">Van–tot…</option>
                </select></label>
                <label class="inline">Van <input type="date" data-bind="an-from"></label>
                <label class="inline">Tot <input type="date" data-bind="an-to"></label>
            </div>
            <nav class="tabs subtabs" data-bind="an-kinds">
                <button type="button" class="tab active" data-kind="overview">Overzicht</button>
                <button type="button" class="tab" data-kind="products">Producten</button>
                <button type="button" class="tab" data-kind="time">Tijd</button>
                <button type="button" class="tab" data-kind="staff">Personeel</button>
                <button type="button" class="tab" data-kind="payments">Betalingen</button>
                <button type="button" class="tab" data-kind="vat">Btw</button>
                <button type="button" class="tab" data-kind="export">Boekhouding &amp; archief</button>
            </nav>
            <div data-bind="an-body"><p class="muted">Bezig met laden…</p></div>
        </section>

        <section class="panel" data-panel="activity" hidden>
            <h2>Activiteit: wie deed wat</h2>
            <div class="toolbar period-bar">
                <label class="inline">Vestiging <select data-bind="ac-location"></select></label>
                <label class="inline">Van <input type="date" data-bind="ac-from"></label>
                <label class="inline">Tot <input type="date" data-bind="ac-to"></label>
                <label class="inline">Medewerker <select data-bind="ac-user"><option value="">Iedereen</option></select></label>
                <label class="inline">Tafel <input type="text" maxlength="20" placeholder="bv. 4" data-bind="ac-table"></label>
                <label class="inline">Soort <select data-bind="ac-group">
                    <option value="">Alles</option><option value="orders">Bestellen</option><option value="voids">Annuleringen</option>
                    <option value="payments">Afrekenen, korting, terugbetaling</option><option value="cash">Lade en Z-rapport</option><option value="staff">Aanmelden, uitverkocht</option>
                </select></label>
                <button type="button" class="btn btn-small" data-action="ac-search">Zoeken</button>
            </div>
            <nav class="tabs subtabs">
                <button type="button" class="tab active" data-ac-view="served">Wie bediende welke tafel</button>
                <button type="button" class="tab" data-ac-view="events">Alle handelingen</button>
            </nav>
            <div data-bind="ac-body"></div>
        </section>

        <section class="panel" data-panel="offline" hidden>
            <h2>Offline verkopen</h2>
            <p class="muted small">Wat een kassa zonder internet verkocht en bij het doorsturen een opmerking kreeg (bv. prijs gewijzigd, tafel bezet,
                mogelijk dubbel betaald) of niet geboekt kon worden. Kijk het na, betaal zo nodig terug of boek manueel, en vink het af.</p>
            <div class="toolbar period-bar">
                <label class="inline">Vestiging <select data-bind="oi-location"></select></label>
                <label class="inline">Tonen <select data-bind="oi-status"><option value="open">Na te kijken</option><option value="all">Alles (ook nagekeken)</option></select></label>
                <strong data-bind="oi-count"></strong>
            </div>
            <div data-bind="oi-body" class="offline-issues"></div>
        </section>

        <section class="panel" data-panel="deposits" hidden>
            <h2>Waarborgen en leeggoed</h2>
            <p class="muted small">Waarborgen (bv. bekers) zijn geen omzet: de gast krijgt ze terug aan de kassa (☰ → Leeggoed terug), cash of als vakjes op de drankkaart.
                Het leeggoed bij je drankenhandel (bakken, vaten) houd je hier bij.</p>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="dp-location"></select></label>
            </div>
            <div data-bind="dp-section">
                <h3 class="small-title">Waarborgen bij gasten</h3>
                <div data-bind="dp-body"></div>
            </div>
            <div data-bind="em-section">
                <h3 class="small-title">Leeggoed bij leveranciers</h3>
                <div data-bind="em-body"></div>
            </div>
        </section>

        <section class="panel" data-panel="stock" hidden>
            <h2>Voorraad</h2>
            <p class="muted small">Elk product wordt gevolgd. Verkoop gaat eraf bij het <strong>versturen</strong>, een annulering zet terug.
                Geef leveringen en tellingen hier in. Een negatieve stand betekent: nog niet geteld.</p>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="st-location"></select></label>
                <label class="inline">Zoek <input type="search" data-bind="st-search" placeholder="product"></label>
                <label class="inline"><input type="checkbox" data-bind="st-low"> Alleen onder minimum</label>
                <a class="btn btn-small btn-secondary" data-bind="st-csv" href="#">CSV (Excel)</a>
            </div>
            <div class="alert printer-alert" hidden data-bind="st-alert"></div>
            <div data-bind="st-body"></div>
            <h3 class="small-title">Laatste bewegingen</h3>
            <div data-bind="st-moves"></div>
        </section>

        <section class="panel" data-panel="printers" hidden>
            <h2>Printers</h2>
            <p class="muted small">Twee manieren: <strong>via een pc of Raspberry Pi</strong> (print-bridge, voor elke netwerkbonprinter) of
                <strong>zonder pc</strong> met een Epson die Server Direct Print kent (bv. TM-m30III): die haalt de bonnen zelf op via internet.
                Meer uitleg in de help (Printer).</p>
            <div class="toolbar"><label class="inline">Vestiging <select data-bind="printer-location"></select></label></div>
            <div data-printers-body></div>
        </section>

        <section class="panel" data-panel="terminals" hidden>
            <h2>Betaalterminal</h2>
            <p class="muted small">De kassa stuurt het bedrag zelf naar de terminal (Mollie of SumUp Solo). Het ticket wordt pas gemaakt als de terminal
                "betaald" meldt. Zie <code>docs/UPDATE-SPRINT-7.md</code>.</p>
            <div class="toolbar"><label class="inline">Vestiging <select data-bind="terminal-location"></select></label></div>
            <div data-terminals-body></div>
        </section>

        <section class="panel" data-panel="hardware" hidden>
            <h2>Hardware</h2>
            <p class="muted small">Welke toestellen passen bij HorecaPOS, wat ontbreekt er bij jullie, en (als dat aan staat) kopen of huren voor een evenement.</p>
            <div data-hardware-body></div>
        </section>

        <section class="panel" data-panel="audit" hidden>
            <h2>Audit-log</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Tijd (UTC)</th><th>Actie</th><th>Door</th><th>Onderwerp</th></tr></thead>
                <tbody data-bind="audit"></tbody>
            </table></div>
        </section>

        <section class="panel" data-panel="account" hidden>
            <h2>Mijn account</h2>
            <div class="form narrow">
                <h3>Tweestapsverificatie</h3>
                <p>Actief. Nog <strong data-bind="mfa-left"></strong> ongebruikte herstelcodes.</p>
                <form data-form="mfa-regenerate" class="form">
                    <label>Nieuwe herstelcodes maken (huidige code uit je app) <input name="code" inputmode="numeric" maxlength="6" autocomplete="one-time-code" required></label>
                    <button type="submit" class="btn btn-secondary">Nieuwe herstelcodes</button>
                </form>
            </div>
            <form data-form="own-pin" class="form narrow">
                <h3>Kassa-PIN</h3>
                <label>Nieuwe PIN (4-6 cijfers; eigenaar en manager: 6) <input name="pin" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off" required></label>
                <button type="submit" class="btn">PIN opslaan</button>
            </form>
            <form data-form="own-password" class="form narrow">
                <h3>Wachtwoord</h3>
                <label>Huidig wachtwoord <input type="password" name="current_password" autocomplete="current-password" required></label>
                <label>Nieuw wachtwoord (min. 12 tekens) <input type="password" name="new_password" minlength="12" autocomplete="new-password" required></label>
                <button type="submit" class="btn">Wachtwoord wijzigen</button>
            </form>
        </section>
    </div>
</main>
    </div>
</div>
