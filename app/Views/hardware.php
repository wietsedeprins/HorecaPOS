<?php
/** @var callable $e */
/** @var string $appName */
/** @var string $basePath */
/** @var string $lang */
/** @var array<string, mixed> $t */
/** @var array{products: list<array<string, mixed>>, bundles: list<array<string, mixed>>, sales: bool, rental: bool} $catalog */
/** @var list<string> $categories */
$home = $basePath . ($lang === 'nl' ? '/' : '/' . $lang);
$eur = static fn (int $c): string => '€ ' . number_format($c / 100, 2, ',', '.');
$byCat = [];
foreach ($catalog['products'] as $p) {
    $byCat[$p['category']][] = $p;
}
$sale = array_values(array_filter($catalog['bundles'], static fn (array $b): bool => $b['kind'] === 'sale'));
$rental = array_values(array_filter($catalog['bundles'], static fn (array $b): bool => $b['kind'] === 'rental'));
$hasLinks = array_filter($catalog['products'], static fn (array $p): bool => ($p['link_url'] ?? null) !== null) !== [];
?>
<header class="s-top">
    <div class="s-wrap s-top-in">
        <a class="s-logo" href="<?= $e($home) ?>" aria-label="<?= $e($appName) ?>">
            <svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="9" class="s-logo-bg"/><path d="M9 10h14M9 16h14M9 22h8" class="s-logo-line"/><circle cx="23" cy="22" r="3" class="s-logo-dot"/></svg>
            <span><?= $e($appName) ?></span>
        </a>
        <nav class="s-nav" aria-label="Hardware">
            <a href="#advies"><?= $e($t['quiz_title']) ?></a>
            <a href="#aanvraag"><?= $e($t['form_title']) ?></a>
        </nav>
        <nav class="s-lang" aria-label="Taal · Langue · Language">
            <?php foreach (['nl' => 'NL', 'fr' => 'FR', 'en' => 'EN'] as $code => $label): ?>
            <a href="<?= $e($basePath . ($code === 'nl' ? '' : '/' . $code) . '/hardware') ?>" hreflang="<?= $e($code) ?>"<?= $code === $lang ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <a class="s-btn s-btn-ghost" href="<?= $e($home) ?>"><?= $e($t['back']) ?></a>
    </div>
</header>

<main>
    <section class="s-hero s-hero-small">
        <div class="s-wrap">
            <h1><?= $e($t['h1']) ?></h1>
            <p class="s-lead"><?= $e($t['lead']) ?></p>
        </div>
    </section>

    <section class="s-band" id="advies">
        <div class="s-wrap">
            <h2 class="s-h2"><?= $e($t['quiz_title']) ?></h2>
            <p class="s-muted"><?= $e($t['quiz_intro']) ?></p>
            <form class="hw-quiz" data-bind="quiz">
                <?php foreach ($t['quiz'] as $q): ?>
                <fieldset>
                    <legend><?= $e($q['q']) ?></legend>
                    <?php $first = true; foreach ($q['a'] as $value => $label): ?>
                    <label><input type="radio" name="<?= $e($q['name']) ?>" value="<?= $e((string) $value) ?>"<?= $first ? ' checked' : '' ?>> <?= $e($label) ?></label>
                    <?php $first = false; endforeach; ?>
                </fieldset>
                <?php endforeach; ?>
                <button class="s-btn" type="submit"><?= $e($t['quiz_show']) ?></button>
            </form>
            <div class="hw-result" data-bind="quiz-result" hidden>
                <h3><?= $e($t['quiz_result']) ?></h3>
                <ul data-bind="quiz-list"></ul>
                <?php foreach ($t['advice'] as $code => $text): ?>
                <template data-advice="<?= $e($code) ?>"><?= $e($text) ?></template>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="s-band" id="catalogus">
        <div class="s-wrap">
            <?php if ($catalog['products'] === []): ?>
            <p class="s-muted"><?= $e($t['empty']) ?></p>
            <?php endif; ?>
            <?php foreach ($categories as $cat): if (!isset($byCat[$cat])) { continue; } ?>
            <h2 class="s-h2 hw-cat" id="cat-<?= $e($cat) ?>" data-category="<?= $e($cat) ?>"><?= $e($t['cat'][$cat]) ?></h2>
            <div class="hw-grid">
                <?php foreach ($byCat[$cat] as $p): ?>
                <article class="hw-card hw-<?= $e($p['label']) ?>" data-category="<?= $e($p['category']) ?>"<?= $p['direct_print'] ? ' data-direct="1"' : '' ?>>
                    <?php if ($p['image'] !== null): ?>
                    <img src="<?= $e($basePath . $p['image']) ?>" alt="" loading="lazy" width="240" height="160">
                    <?php endif; ?>
                    <h3><?= $e($p['name']) ?></h3>
                    <p class="hw-badges">
                        <span class="hw-badge hw-badge-<?= $e($p['label']) ?>"><?= $e($t['label'][$p['label']]) ?><?= $p['label'] === 'tested' && $p['tested_on'] !== null ? ' · ' . $e($t['tested_on']) . ' ' . $e(date('d/m/Y', (int) strtotime((string) $p['tested_on']))) : '' ?></span>
                        <?php if ($p['direct_print']): ?><span class="hw-badge hw-badge-direct"><?= $e($t['direct_print']) ?></span><?php endif; ?>
                    </p>
                    <?php if ($p['text'] !== null && $p['text'] !== ''): ?><p><?= $e($p['text']) ?></p><?php endif; ?>
                    <?php if ($p['link_url'] !== null && $p['label'] !== 'unsupported'): ?>
                    <a class="hw-link" href="<?= $e($p['link_url']) ?>" rel="sponsored noopener" target="_blank"><?= $e($p['link_shop'] !== null ? $t['view_at'] . ' ' . $p['link_shop'] : $t['view']) ?></a>
                    <?php endif; ?>
                </article>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
            <?php if ($hasLinks): ?>
            <p class="s-muted hw-disclosure"><?= $e($t['disclosure']) ?></p>
            <?php endif; ?>
        </div>
    </section>

    <?php foreach ([['sale', $sale, $t['bundles_sale']], ['rental', $rental, $t['bundles_rental']]] as [$kind, $list, $title]): if ($list === []) { continue; } ?>
    <section class="s-band" id="<?= $kind === 'sale' ? 'kopen' : 'huren' ?>">
        <div class="s-wrap">
            <h2 class="s-h2"><?= $e($title) ?></h2>
            <?php if ($kind === 'rental'): ?><p class="s-muted"><?= $e($t['rental_note']) ?></p><?php endif; ?>
            <div class="hw-grid">
                <?php foreach ($list as $b): ?>
                <article class="hw-card hw-bundle">
                    <h3><?= $e($b['name']) ?></h3>
                    <?php if ($b['text'] !== null && $b['text'] !== ''): ?><p><?= $e($b['text']) ?></p><?php endif; ?>
                    <p class="hw-contains"><?= $e($t['contains']) ?>: <?= $e(implode(', ', array_map(static fn (array $i): string => $i['quantity'] . ' × ' . $i['name'], $b['items']))) ?></p>
                    <p class="hw-price"><?= $e($eur($b['price_cents'])) ?> <small><?= $e($kind === 'rental' ? $t['per_period'] . ', ' : '') ?><?= $e($t['incl_vat']) ?></small></p>
                    <p class="s-muted">
                        <?php if ($b['deposit_cents'] > 0): ?><?= $e($t['deposit']) ?> <?= $e($eur($b['deposit_cents'])) ?><?php endif; ?>
                        <?php if ($b['can_ship'] && $b['shipping_cents'] > 0): ?> · <?= $e($t['shipping']) ?> <?= $e($eur($b['shipping_cents'])) ?><?php endif; ?>
                    </p>
                    <a class="s-btn s-btn-ghost" href="#aanvraag" data-action="ask" data-kind="<?= $e($kind === 'sale' ? 'order' : 'rental') ?>" data-bundle="<?= $e((string) $b['id']) ?>"><?= $e($t['ask']) ?></a>
                </article>
                <?php endforeach; ?>
            </div>
            <p class="s-muted"><?= $e($t['customers']) ?></p>
        </div>
    </section>
    <?php endforeach; ?>

    <section class="s-band" id="aanvraag">
        <div class="s-wrap hw-form-wrap">
            <h2 class="s-h2"><?= $e($t['form_title']) ?></h2>
            <p class="s-muted"><?= $e($t['form_intro']) ?></p>
            <form class="hw-form" data-bind="request" data-lang="<?= $e($lang) ?>" data-sent="<?= $e($t['f_sent']) ?>" data-error="<?= $e($t['f_error']) ?>" novalidate>
                <label><?= $e($t['f_kind']) ?>
                    <select name="kind">
                        <?php foreach ($t['f_kinds'] as $k => $label): if ($k === 'order' && $sale === [] || $k === 'rental' && $rental === []) { continue; } ?>
                        <option value="<?= $e($k) ?>"><?= $e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if ($catalog['bundles'] !== []): ?>
                <label><?= $e($t['f_bundle']) ?>
                    <select name="bundle_id">
                        <option value=""><?= $e($t['f_none']) ?></option>
                        <?php foreach ($catalog['bundles'] as $b): ?>
                        <option value="<?= $e((string) $b['id']) ?>" data-kind="<?= $e($b['kind'] === 'sale' ? 'order' : 'rental') ?>"><?= $e($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <label><?= $e($t['f_name']) ?> <input name="name" required maxlength="80" autocomplete="name"></label>
                <label><?= $e($t['f_email']) ?> <input name="email" type="email" required maxlength="190" autocomplete="email"></label>
                <label><?= $e($t['f_org']) ?> <input name="organization" maxlength="120" autocomplete="organization"></label>
                <label><?= $e($t['f_phone']) ?> <input name="phone" type="tel" maxlength="30" autocomplete="tel"></label>
                <label data-bind="date-field"><?= $e($t['f_date']) ?> <input name="wanted_date" type="date"></label>
                <label><?= $e($t['f_message']) ?> <textarea name="message" rows="4" maxlength="1000"></textarea></label>
                <label class="hw-hp" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
                <p class="s-muted"><?= $e($t['f_privacy']) ?></p>
                <button class="s-btn" type="submit"><?= $e($t['f_send']) ?></button>
                <p class="hw-status" data-bind="request-status" role="status"></p>
            </form>
        </div>
    </section>
</main>

<footer class="s-footer">
    <div class="s-wrap s-footer-in">
        <span>&copy; <?= $e(date('Y')) ?> <?= $e($appName) ?></span>
        <nav aria-label="Footer">
            <a href="<?= $e($home) ?>"><?= $e($appName) ?></a>
            <a href="<?= $e($basePath) ?>/help">Help</a>
            <a href="<?= $e($basePath) ?>/juridisch/privacy">Privacy</a>
        </nav>
    </div>
</footer>
