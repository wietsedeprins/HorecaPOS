<?php /** @var callable $e */ /** @var string $appName */ ?>
<?php require __DIR__ . '/../partials/admin-icons.php'; ?>
<div class="admin-shell">
    <!-- Sprint 19: zijbalk zoals in Beheer; de onderdelen zijn ankers naar de kaarten op deze pagina. -->
    <aside class="sidebar" id="platform-nav" data-when="auth" hidden>
        <div class="side-logo">
            <span class="side-mark" aria-hidden="true"><?= $e(mb_substr($appName, 0, 1)) ?></span>
            <span class="side-logo-text"><b><?= $e($appName) ?></b><small>Platformbeheer</small></span>
        </div>
        <nav class="side-nav" aria-label="Platformbeheer">
            <div class="side-label">Klanten</div>
            <a class="side-item" href="#verenigingen"><svg class="ico" aria-hidden="true"><use href="#i-building"/></svg><span>Verenigingen</span></a>
            <a class="side-item" href="#demo"><svg class="ico" aria-hidden="true"><use href="#i-play"/></svg><span>Demo en ondersteuning</span></a>
            <div class="side-label">Facturatie</div>
            <a class="side-item" href="#facturen"><svg class="ico" aria-hidden="true"><use href="#i-file"/></svg><span>Facturen</span></a>
            <a class="side-item" href="#hardware"><svg class="ico" aria-hidden="true"><use href="#i-cpu"/></svg><span>Hardware</span></a>
            <div class="side-label">Platform</div>
            <a class="side-item" href="#lancering"><svg class="ico" aria-hidden="true"><use href="#i-rocket"/></svg><span>Lancering</span></a>
            <a class="side-item" href="#bewaking"><svg class="ico" aria-hidden="true"><use href="#i-pulse"/></svg><span>Bewaking en back-ups</span></a>
            <a class="side-item" href="#audit"><svg class="ico" aria-hidden="true"><use href="#i-list"/></svg><span>Audit-log</span></a>
        </nav>
        <div class="side-user">
            <span class="side-me">
                <span class="avatar" aria-hidden="true" data-bind="user-initials"></span>
                <span class="side-me-text"><b data-bind="user-name"></b><small data-bind="user-sub"></small></span>
            </span>
            <button type="button" class="icon-btn" data-action="logout" title="Afmelden" aria-label="Afmelden"><svg class="ico" aria-hidden="true"><use href="#i-out"/></svg></button>
        </div>
    </aside>
    <button type="button" class="nav-backdrop" data-action="nav-close" aria-label="Menu sluiten" tabindex="-1"></button>

    <div class="admin-body">
        <header class="admin-topbar" data-when="auth" hidden>
            <button type="button" class="icon-btn" data-action="nav-toggle" aria-controls="platform-nav" aria-expanded="false" aria-label="Menu"><svg class="ico" aria-hidden="true"><use href="#i-menu"/></svg></button>
            <span class="side-mark small-mark" aria-hidden="true"><?= $e(mb_substr($appName, 0, 1)) ?></span>
            <b class="admin-topbar-title">Platformbeheer</b>
        </header>
<main class="admin-main">
    <div class="auth-logo"><span class="side-mark" aria-hidden="true"><?= $e(mb_substr($appName, 0, 1)) ?></span><span><b><?= $e($appName) ?></b><small>Platformbeheer</small></span></div>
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

    <div data-when="auth" hidden>
        <header class="page-head">
            <p class="page-crumb">Platform</p>
            <h1 class="page-title">Platformbeheer</h1>
        </header>
        <section class="panel platform-section" id="verenigingen">
            <h2>Verenigingen</h2>
            <p class="muted small">Je ziet geen kassagegevens. Voor ondersteuning moet een vereniging je eerst tijdelijk toegang geven (Beheer → Instellingen → Abonnement).</p>
            <div data-bind="orgs"></div>
        </section>
        <section class="panel platform-section" id="demo">
            <h2>Demo en ondersteuning</h2>
            <h3 class="small-title">Demo voor de startpagina</h3>
            <p class="muted small">Een demovereniging zonder gebruikers en zonder echte bestellingen. De startpagina toont dan een QR-code ("Scan mij") naar de bestelpagina van de demotafel. Elke dag worden de demobestellingen gewist.</p>
            <p><button type="button" class="btn btn-secondary" data-action="demo">Demovereniging aanmaken</button></p>
            <div data-bind="support"></div>
        </section>
        <section class="panel platform-section" id="facturen">
            <h2>Facturen</h2>
            <div data-bind="invoices"></div>
        </section>
        <section class="panel platform-section" id="hardware">
            <h2>Hardware</h2>
            <div data-bind="hardware"></div>
        </section>
        <section class="panel platform-section" id="lancering">
            <h2>Klaar voor de lancering?</h2>
            <div data-bind="launch"></div>
        </section>
        <section class="panel platform-section" id="bewaking">
            <h2>Bewaking en back-ups</h2>
            <div data-bind="backups"></div>
            <div data-bind="monitor"></div>
        </section>
        <section class="panel platform-section" id="audit">
            <h2>Audit-log platform</h2>
            <div data-bind="audit"></div>
        </section>
    </div>
</main>
    </div>
</div>
