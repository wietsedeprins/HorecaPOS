<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar"><span class="brand"><?= $e($appName) ?> · Platformbeheer instellen</span></header>
<main class="container">
    <section class="panel narrow">
        <h1>Eerste platformbeheerder</h1>
        <p>Maak het account aan waarmee jij alle verenigingen beheert. Deze pagina werkt maar <strong>één keer</strong>:
            zodra er een platformbeheerder is, is ze definitief uitgeschakeld.</p>
        <p class="alert" role="alert" hidden data-bind="message"></p>
        <p class="alert" hidden data-bind="insecure">Deze pagina is niet via HTTPS geopend. Gebruik https://… voordat je een wachtwoord invoert.</p>

        <form data-form="platform-setup" class="form">
            <label>Token (PLATFORM_SETUP_TOKEN uit .env)
                <input type="password" name="setup_token" autocomplete="off" required></label>
            <label>Jouw naam <input name="display_name" maxlength="100" required autocomplete="name"></label>
            <label>E-mailadres <input type="email" name="email" autocomplete="username" required></label>
            <label>Wachtwoord (min. 12 tekens, niet hetzelfde als in Beheer) <input type="password" name="password" minlength="12" autocomplete="new-password" required></label>
            <label>Herhaal wachtwoord <input type="password" name="password_repeat" minlength="12" autocomplete="new-password" required></label>
            <button type="submit" class="btn">Platformbeheerder aanmaken</button>
        </form>

        <div data-bind="done" hidden>
            <p class="alert alert-ok">Je account als platformbeheerder is aangemaakt.</p>
            <ol>
                <li><strong>Verwijder nu de regel <code>PLATFORM_SETUP_TOKEN=…</code> uit <code>.env</code></strong> op de server (via Cyberduck).</li>
                <li>Meld je aan op <a data-link="platform" href="#">Platformbeheer</a> en stel de tweestapsverificatie in (QR-code scannen).</li>
            </ol>
        </div>
    </section>
</main>
