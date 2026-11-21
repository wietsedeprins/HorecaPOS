<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar">
    <span class="brand"><?= $e($appName) ?> · Beheer</span>
    <span class="topbar-actions" hidden data-when="auth">
        <span data-bind="user-name"></span>
        <button type="button" class="btn btn-light" data-action="logout">Afmelden</button>
    </span>
</header>

<main class="container">
    <p class="alert" role="alert" hidden data-bind="message"></p>

    <section class="panel narrow" data-when="guest" hidden>
        <h1>Aanmelden</h1>
        <form data-form="login" class="form">
            <label>E-mailadres <input type="email" name="email" autocomplete="username" required></label>
            <label>Wachtwoord <input type="password" name="password" autocomplete="current-password" required></label>
            <button type="submit" class="btn">Aanmelden</button>
        </form>
    </section>

    <div data-when="auth" hidden>
        <nav class="tabs" aria-label="Beheer">
            <button type="button" class="tab" data-tab="users">Personeel</button>
            <button type="button" class="tab" data-tab="catalog">Catalogus</button>
            <button type="button" class="tab" data-tab="devices">Toestellen</button>
            <button type="button" class="tab" data-tab="roles">Rollen</button>
            <button type="button" class="tab" data-tab="audit">Audit-log</button>
            <button type="button" class="tab" data-tab="account">Mijn account</button>
        </nav>

        <section class="panel" data-panel="users" hidden>
            <h2>Personeel</h2>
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
                <label>Kassa-PIN (4-6 cijfers, optioneel) <input name="pin" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off"></label>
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

        <section class="panel" data-panel="devices" hidden>
            <h2>Toestellen</h2>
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

        <section class="panel" data-panel="audit" hidden>
            <h2>Audit-log</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Tijd (UTC)</th><th>Actie</th><th>Door</th><th>Onderwerp</th></tr></thead>
                <tbody data-bind="audit"></tbody>
            </table></div>
        </section>

        <section class="panel" data-panel="account" hidden>
            <h2>Mijn account</h2>
            <form data-form="own-pin" class="form narrow">
                <h3>Kassa-PIN</h3>
                <label>Nieuwe PIN (4-6 cijfers) <input name="pin" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off" required></label>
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
