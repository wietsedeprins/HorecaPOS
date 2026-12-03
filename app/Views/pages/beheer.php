<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar">
    <span class="brand"><?= $e($appName) ?> · Beheer</span>
    <span class="topbar-actions" hidden data-when="auth">
        <a class="btn btn-light" href="help" target="_blank" rel="noopener" data-bind="help-link" title="Hulp bij dit tabblad">? Hulp</a>
        <button type="button" class="btn btn-light" data-bind="user-name" data-action="my-account" title="Mijn account: wachtwoord, PIN, tweestapsverificatie"></button>
        <button type="button" class="btn btn-light" data-action="logout">Afmelden</button>
    </span>
</header>

<main class="container">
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
        <nav class="tabs" aria-label="Beheer">
            <button type="button" class="tab" data-main="start">Start</button>
            <button type="button" class="tab" data-main="verkoop">Verkoop</button>
            <button type="button" class="tab" data-main="cijfers">Cijfers</button>
            <button type="button" class="tab" data-main="vereniging">Vereniging</button>
            <button type="button" class="tab" data-main="team">Team</button>
            <button type="button" class="tab" data-main="toestellen">Toestellen</button>
            <button type="button" class="tab" data-main="instellingen">Instellingen</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Onderdelen" data-group="start" hidden>
            <button type="button" class="tab" data-tab="start">Start</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Verkoop" data-group="verkoop" hidden>
            <button type="button" class="tab" data-tab="catalog">Catalogus</button>
            <button type="button" class="tab" data-tab="floor">Zaalplan</button>
            <button type="button" class="tab" data-tab="stock">Voorraad</button>
            <button type="button" class="tab" data-tab="qr">QR-bestellen</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Cijfers" data-group="cijfers" hidden>
            <button type="button" class="tab" data-tab="reports">Dagafsluiting (X/Z)</button>
            <button type="button" class="tab" data-tab="analytics">Rapporten</button>
            <button type="button" class="tab" data-tab="activity">Activiteit</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Vereniging" data-group="vereniging" hidden>
            <button type="button" class="tab" data-tab="club">Vereniging</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Team" data-group="team" hidden>
            <button type="button" class="tab" data-tab="users">Personeel</button>
            <button type="button" class="tab" data-tab="roles">Rollen</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Toestellen" data-group="toestellen" hidden>
            <button type="button" class="tab" data-tab="devices">Kassa's en schermen</button>
            <button type="button" class="tab" data-tab="printers">Printers</button>
            <button type="button" class="tab" data-tab="terminals">Betaalterminal</button>
            <button type="button" class="tab" data-tab="hardware">Hardware</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Instellingen" data-group="instellingen" hidden>
            <button type="button" class="tab" data-tab="settings">Organisatie en functies</button>
            <button type="button" class="tab" data-tab="locations">Vestigingen</button>
            <button type="button" class="tab" data-tab="billing">Abonnement</button>
            <button type="button" class="tab" data-tab="audit">Audit-log</button>
        </nav>
        <nav class="tabs subtabs" aria-label="Mijn account" data-group="account" hidden>
            <button type="button" class="tab" data-tab="account">Mijn account</button>
        </nav>

        <section class="panel" data-panel="start" hidden>
            <h2>Start</h2>
            <p class="muted small">Een overzicht om te zien of alles klaar is om de kassa te gebruiken. Deze lijst wijzigt niets; tik op een punt om het op te lossen.</p>
            <div class="toolbar">
                <label class="inline">Vestiging <select data-bind="sc-location"></select></label>
                <button type="button" class="btn btn-small btn-secondary" data-action="sc-refresh">Opnieuw controleren</button>
            </div>
            <ul class="check-list" data-bind="sc-items"></ul>
        </section>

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
                    </select>
                </label>
                <button type="submit" class="btn">Koppelcode maken</button>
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
