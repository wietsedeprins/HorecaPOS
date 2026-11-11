<?php /** @var callable $e */ /** @var string $appName */ ?>
<header class="topbar"><span class="brand"><?= $e($appName) ?> · Toestel koppelen</span></header>
<main class="container">
    <section class="panel narrow">
        <h1>Toestel koppelen</h1>
        <p>Vraag een beheerder om in <strong>Beheer → Toestellen</strong> een koppelcode te maken. De code is 10 minuten geldig.</p>
        <p class="alert" role="alert" hidden data-bind="message"></p>
        <form data-form="pair" class="form">
            <label>Koppelcode <input name="code" class="code-input" autocomplete="off" autocapitalize="characters" maxlength="9" placeholder="ABCD-EFGH" required></label>
            <button type="submit" class="btn">Koppelen</button>
        </form>
    </section>
</main>
