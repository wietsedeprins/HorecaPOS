<?php
/** @var callable $e */
/** @var string $appName */
/** @var string $basePath */
/** @var bool $signup */
/** @var int $priceCents */
/** @var int $trialDays */
$price = number_format($priceCents / 100, 2, ',', '.');
$img = static fn (string $f): string => $basePath . '/assets/img/' . $f;
?>
<header class="topbar site-top">
    <a class="brand" href="<?= $e($basePath) ?>/"><?= $e($appName) ?></a>
    <nav class="site-nav" aria-label="Aanmelden">
        <a href="<?= $e($basePath) ?>/help">Hulp</a>
        <a class="btn btn-light btn-small" href="<?= $e($basePath) ?>/beheer">Beheer</a>
        <a class="btn btn-light btn-small" href="<?= $e($basePath) ?>/kassa">Kassa</a>
    </nav>
</header>

<main class="site">
    <section class="site-hero">
        <div>
            <h1>De kassa voor je vereniging</h1>
            <p class="lead">Bestellen, afrekenen en de drankkaart op gsm en tablet. Evenementen, kasboek en rapporten in één overzicht. Gemaakt voor clubs en verenigingen in België.</p>
            <div class="site-cta">
                <?php if ($signup): ?>
                <a class="btn" href="<?= $e($basePath) ?>/aanmelden">Gratis proberen (<?= (int) $trialDays ?> dagen)</a>
                <?php endif; ?>
                <a class="btn btn-secondary" href="<?= $e($basePath) ?>/beheer">Aanmelden</a>
            </div>
            <p class="muted small">Al een account? Ga naar <a href="<?= $e($basePath) ?>/beheer">Beheer</a> of open de <a href="<?= $e($basePath) ?>/kassa">Kassa</a> op een gekoppeld toestel.</p>
        </div>
        <img class="site-shot" src="<?= $e($img('kassa-tablet.jpg')) ?>" width="1080" height="810" alt="De kassa op een tablet: producten per categorie en de bestelling van tafel 10">
    </section>

    <section class="site-features" aria-label="Wat HorecaPOS doet">
        <article class="card"><h2>Bestellen en afrekenen</h2><p>Tafels, toog en afhaal. Bestellingen gaan naar bar en keuken (scherm of bonprinter). Splitsen, cash, kaart of betaalterminal.</p></article>
        <article class="card"><h2>Drankkaart</h2><p>Vakjes afstrepen aan de kassa. De kassa rekent zelf uit hoeveel vakjes, en telt de verkoop van kaarten niet dubbel als omzet.</p></article>
        <article class="card"><h2>Evenementen</h2><p>Een eigen prijslijst voor de fuif, het eetfestijn of de kwis, met kosten en een rapport met het resultaat.</p></article>
        <article class="card"><h2>Vrijwilligers</h2><p>Snel een vrijwilliger toevoegen met een PIN, geldig tot het einde van de avond. Je ziet wie wanneer aan de kassa stond.</p></article>
        <article class="card"><h2>Kasboek en rapporten</h2><p>Kasladen met telling, Z-rapport, kasboek per categorie, export voor de penningmeester en een maandarchief.</p></article>
        <article class="card"><h2>Veilig</h2><p>Tweestapsverificatie voor beheer, gegevens in de EU, alles in een audit-log. Je kunt altijd al je gegevens exporteren.</p></article>
    </section>

    <section class="site-split">
        <img class="site-shot site-shot-phone" src="<?= $e($img('drankkaart-gsm.jpg')) ?>" width="520" height="885" alt="Afrekenen op de gsm met de drankkaart">
        <div>
            <h2>Werkt op het toestel dat je al hebt</h2>
            <p>HorecaPOS draait in de browser van een gsm, tablet of pc. Niets te installeren; zet het op het beginscherm en het werkt als een app.</p>
            <h2>Voor verenigingen die niet btw-plichtig zijn</h2>
            <p>Tickets zonder btw, met de vermelding dat je vereniging niet btw-plichtig is. HorecaPOS is <strong>geen geregistreerd kassasysteem (GKS)</strong>; voor btw-plichtige horecazaken is het daarom niet bedoeld.</p>
        </div>
    </section>

    <section class="site-price" id="prijs">
        <h2>Eén prijs, alles inbegrepen</h2>
        <p class="site-amount">€ <?= $e($price) ?> <span>per maand</span></p>
        <ul>
            <li><?= (int) $trialDays ?> dagen gratis proberen, zonder betaalgegevens</li>
            <li>Onbeperkt toestellen, gebruikers en evenementen</li>
            <li>Maandelijks opzegbaar; je gegevens blijven daarna nog 90 dagen beschikbaar om te exporteren</li>
            <li>Betalen via Mollie (Bancontact, kaart, domiciliëring)</li>
        </ul>
        <?php if ($signup): ?>
        <a class="btn" href="<?= $e($basePath) ?>/aanmelden">Gratis proberen</a>
        <?php else: ?>
        <p class="muted">Nieuwe verenigingen kunnen zich binnenkort aanmelden.</p>
        <?php endif; ?>
    </section>

    <section class="site-split">
        <div>
            <h2>Alle cijfers voor de penningmeester</h2>
            <p>Omzet per dag, product en betaalwijze, het kasboek per maand, het resultaat per evenement en een export voor de boekhouding.</p>
            <p><a href="<?= $e($basePath) ?>/help">Bekijk de handleiding</a></p>
        </div>
        <img class="site-shot" src="<?= $e($img('rapporten.jpg')) ?>" width="1080" height="759" alt="Rapporten in Beheer: omzet en betaalwijzen">
    </section>
</main>

<footer class="footer site-footer">
    <small>&copy; <?= $e(date('Y')) ?> <?= $e($appName) ?> ·
        <a href="<?= $e($basePath) ?>/help">Hulp</a> ·
        <a href="<?= $e($basePath) ?>/juridisch/voorwaarden">Voorwaarden</a> ·
        <a href="<?= $e($basePath) ?>/juridisch/privacy">Privacy</a> ·
        <a href="<?= $e($basePath) ?>/juridisch/subverwerkers">Subverwerkers</a></small>
</footer>
