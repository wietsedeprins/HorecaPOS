<?php /** @var callable $e */ /** @var string $appName */ ?>
<main class="admin-main">
    <div class="auth-logo"><span class="side-mark" aria-hidden="true"><?= $e(mb_substr($appName, 0, 1)) ?></span><span><b><?= $e($appName) ?></b><small>Vereniging aanmelden</small></span></div>
    <section class="panel narrow">
        <p class="alert" role="alert" hidden data-bind="message"></p>

        <div data-when="closed" hidden>
            <h1>Aanmelden</h1>
            <p>Nieuwe verenigingen kunnen zich binnenkort zelf aanmelden. Heb je al een account? Ga naar <a href="beheer">Beheer</a>.</p>
        </div>

        <div data-when="form" hidden>
            <h1>Je vereniging aanmelden</h1>
            <p class="muted" data-bind="offer"></p>
            <form data-form="signup" class="form" novalidate>
                <label>Naam van de vereniging <input name="organization_name" maxlength="150" required autocomplete="organization"></label>
                <label>Jouw naam <input name="display_name" maxlength="100" required autocomplete="name"></label>
                <label>E-mailadres <input name="email" type="email" maxlength="190" required autocomplete="email"></label>
                <label>Wachtwoord (minstens 12 tekens) <input name="password" type="password" minlength="12" maxlength="200" required autocomplete="new-password"></label>
                <label class="hp" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
                <label class="check"><input type="checkbox" name="sample_catalog" checked> <span>Start met een voorbeeldcatalogus (dranken, snacks, drankkaart)</span></label>
                <label class="check"><input type="checkbox" name="accept_terms"> <span>Ik ga akkoord met de <a href="juridisch/voorwaarden" target="_blank" rel="noopener">voorwaarden</a> en de <a href="juridisch/privacy" target="_blank" rel="noopener">privacyverklaring</a></span></label>
                <button type="submit" class="btn">Aanmelden</button>
            </form>
            <p class="muted small">Je krijgt een e-mail met een bevestigingslink. Een ondernemingsnummer is niet nodig.</p>
        </div>

        <div data-when="sent" hidden>
            <h1>Kijk in je mailbox</h1>
            <p data-bind="sent-text"></p>
        </div>

        <div data-when="confirm" hidden>
            <h1>Aanmelding bevestigen</h1>
            <p>Tik op de knop om je vereniging aan te maken.</p>
            <button type="button" class="btn" data-action="confirm">Vereniging aanmaken</button>
        </div>

        <div data-when="done" hidden>
            <h1>Welkom bij HorecaPOS</h1>
            <p data-bind="done-text"></p>
            <p><a class="btn" href="beheer">Naar Beheer</a></p>
        </div>
    </section>
</main>
