<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar"><span class="brand"><?= $e($appName) ?> · Eerste installatie</span></header>
<main class="container">
    <section class="panel narrow">
        <h1>Eerste installatie</h1>
        <p>Maak de eerste zaak en het eigenaarsaccount aan. Deze pagina werkt maar <strong>één keer</strong>:
            daarna is ze definitief uitgeschakeld.</p>
        <p class="alert" role="alert" hidden data-bind="message"></p>
        <p class="alert" hidden data-bind="insecure">Deze pagina is niet via HTTPS geopend. Gebruik https://… voordat je een wachtwoord invoert.</p>

        <form data-form="setup" class="form">
            <label>Installatietoken (SETUP_TOKEN uit .env)
                <input type="password" name="setup_token" autocomplete="off" required></label>
            <label>Handelsnaam van de zaak <input name="organization_name" maxlength="150" required></label>
            <label>Naam van de vestiging <input name="location_name" maxlength="150" required></label>
            <label>Jouw naam op de kassategel <input name="display_name" maxlength="50" required></label>
            <label>E-mailadres (login beheer) <input type="email" name="email" autocomplete="username" required></label>
            <label>Wachtwoord (min. 12 tekens) <input type="password" name="password" minlength="12" autocomplete="new-password" required></label>
            <label>Herhaal wachtwoord <input type="password" name="password_repeat" minlength="12" autocomplete="new-password" required></label>
            <button type="submit" class="btn">Zaak aanmaken</button>
        </form>

        <div data-bind="done" hidden>
            <p class="alert alert-ok">De zaak en je eigenaarsaccount zijn aangemaakt.</p>
            <ol>
                <li><strong>Verwijder nu de regel <code>SETUP_TOKEN=…</code> uit <code>.env</code></strong> op de server (via SFTP).</li>
                <li>Meld je aan in <a data-link="beheer" href="#">Beheer</a> en stel onder <em>Mijn account</em> je kassa-PIN in.</li>
            </ol>
        </div>
    </section>
</main>
