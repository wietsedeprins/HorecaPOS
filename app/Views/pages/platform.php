<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar">
    <span class="brand"><?= $e($appName) ?> · Platformbeheer</span>
    <span class="topbar-actions" hidden data-when="auth">
        <span data-bind="user-name"></span>
        <button type="button" class="btn btn-light" data-action="logout">Afmelden</button>
    </span>
</header>
<main class="container">
    <p class="alert" role="alert" hidden data-bind="message"></p>

    <section class="panel narrow" data-when="guest" hidden>
        <h1>Platformbeheer</h1>
        <p class="muted">Alleen voor de beheerder van HorecaPOS. Verenigingen melden zich aan op <a href="beheer">Beheer</a>.</p>
        <form data-form="login" class="form">
            <label>E-mailadres <input type="email" name="email" autocomplete="username" required></label>
            <label>Wachtwoord <input type="password" name="password" autocomplete="current-password" required></label>
            <button type="submit" class="btn">Aanmelden</button>
        </form>
    </section>

    <section class="panel narrow" data-when="enroll" hidden>
        <h1>Tweestapsverificatie instellen</h1>
        <p>Verplicht. Scan de QR-code met je authenticator-app en geef de code in.</p>
        <p class="center"><img data-bind="qr" alt="QR-code voor je authenticator-app" class="qr"></p>
        <p class="muted">Of geef deze sleutel in: <code data-bind="secret"></code></p>
        <form data-form="verify-enroll" class="form">
            <label>Code <input name="code" class="code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
            <button type="submit" class="btn">Instellen</button>
        </form>
    </section>

    <section class="panel narrow" data-when="mfa" hidden>
        <h1>Code</h1>
        <form data-form="verify" class="form">
            <label>Code uit je authenticator-app <input name="code" class="code-input" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></label>
            <button type="submit" class="btn">Bevestigen</button>
        </form>
    </section>

    <section class="panel" data-when="auth" hidden>
        <h2>Verenigingen</h2>
        <p class="muted small">Je ziet geen kassagegevens. Voor ondersteuning moet een vereniging je eerst tijdelijk toegang geven (Beheer → Instellingen → Abonnement).</p>
        <div data-bind="orgs"></div>
        <h3 class="small-title">Demo voor de startpagina</h3>
        <p class="muted small">Een demovereniging zonder gebruikers en zonder echte bestellingen. De startpagina toont dan een QR-code ("Scan mij") naar de bestelpagina van de demotafel. Elke dag worden de demobestellingen gewist.</p>
        <p><button type="button" class="btn btn-secondary" data-action="demo">Demovereniging aanmaken</button></p>
        <div data-bind="support"></div>
        <h3 class="small-title">Hardware</h3>
        <div data-bind="hardware"></div>
        <h3 class="small-title">Klaar voor de lancering?</h3>
        <div data-bind="launch"></div>
        <h3 class="small-title">Facturen</h3>
        <div data-bind="invoices"></div>
        <h3 class="small-title">Audit-log platform</h3>
        <div data-bind="audit"></div>
    </section>
</main>
