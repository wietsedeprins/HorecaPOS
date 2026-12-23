<?php
/** @var callable $e */
/** @var string $appName */
/** @var string $basePath */
/** @var string $lang */
/** @var array<string, mixed> $t */
/** @var bool $signup */
/** @var int $priceCents */
/** @var int $trialDays */
/** @var int $moduleCents */
/** @var int $kioskCents */
/** @var ?string $demoLink */
/** @var ?string $demoQr */
/** @var ?array<string, string> $quote */
/** @var ?string $season */
$fill = static fn (string $s): string => strtr($s, ['{days}' => (string) $trialDays, '{price}' => number_format($priceCents / 100, 0, ',', '.'), '{module}' => number_format($moduleCents / 100, 0, ',', '.'), '{kiosk}' => number_format($kioskCents / 100, 0, ',', '.')]);
$img = static fn (string $f): string => $basePath . '/assets/img/' . $f;
$home = $basePath . ($lang === 'nl' ? '/' : '/' . $lang);
$eur = static fn (int $c): string => '€ ' . number_format($c / 100, 2, ',', '.');
?>
<header class="s-top">
    <div class="s-wrap s-top-in">
        <a class="s-logo" href="<?= $e($home) ?>" aria-label="<?= $e($appName) ?>">
            <svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="9" class="s-logo-bg"/><path d="M9 10h14M9 16h14M9 22h8" class="s-logo-line"/><circle cx="23" cy="22" r="3" class="s-logo-dot"/></svg>
            <span><?= $e($appName) ?></span>
        </a>
        <nav class="s-nav" aria-label="<?= $e($t['nav']['features']) ?>">
            <a href="#functies"><?= $e($t['nav']['features']) ?></a>
            <a href="#stappen"><?= $e($t['nav']['steps']) ?></a>
            <a href="#prijs"><?= $e($t['nav']['price']) ?></a>
            <a href="#vragen"><?= $e($t['nav']['faq']) ?></a>
            <a href="<?= $e($basePath . ($lang === 'nl' ? '' : '/' . $lang) . '/hardware') ?>">Hardware</a>
        </nav>
        <nav class="s-lang" aria-label="Taal · Langue · Language">
            <?php foreach (['nl' => 'NL', 'fr' => 'FR', 'en' => 'EN'] as $code => $label): ?>
            <a href="<?= $e($basePath . ($code === 'nl' ? '/' : '/' . $code)) ?>" hreflang="<?= $e($code) ?>"<?= $code === $lang ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <a class="s-btn s-btn-ghost" href="<?= $e($basePath) ?>/beheer"><?= $e($t['nav']['login']) ?></a>
    </div>
</header>

<main>
    <section class="s-hero">
        <div class="s-wrap s-hero-in">
            <div class="s-hero-text">
                <?php if ($season !== null): ?>
                <p class="s-season"><span class="s-season-dot" aria-hidden="true"></span><?= $e($t['season'][$season]) ?></p>
                <?php endif; ?>
                <h1><?= $e($t['h1']) ?></h1>
                <p class="s-lead"><?= $e($t['lead']) ?></p>
                <div class="s-cta">
                    <?php if ($signup): ?>
                    <a class="s-btn" href="<?= $e($basePath) ?>/aanmelden"><?= $e($fill($t['try'])) ?></a>
                    <?php endif; ?>
                    <a class="s-btn <?= $signup ? 's-btn-ghost' : '' ?>" href="#prijs"><?= $e($eur($priceCents)) ?> <?= $e($t['per_month']) ?></a>
                </div>
                <p class="s-trust"><?= $e($signup ? $t['trust'] : $t['soon']) ?></p>
            </div>

            <div class="s-demo" data-bind="demo" data-empty="<?= $e($t['demo_empty']) ?>" data-pay="<?= $e($t['demo_pay']) ?>" data-paid="<?= $e($t['demo_paid']) ?>">
                <p class="s-demo-label"><?= $e($t['demo_label']) ?></p>
                <div class="s-demo-screen">
                    <div class="s-tiles">
                        <?php foreach ($t['demo_products'] as [$name, $price, $kind]): ?>
                        <button type="button" class="s-tile s-tile-<?= $e($kind) ?>" data-name="<?= $e($name) ?>" data-price="<?= (int) $price ?>"><?= $e($name) ?><small><?= $e($eur((int) $price)) ?></small></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="s-ticket" aria-live="polite">
                        <strong><?= $e($t['demo_table']) ?></strong>
                        <ul data-bind="demo-lines"><li class="s-muted"><?= $e($t['demo_empty']) ?></li></ul>
                        <p class="s-ticket-total"><span><?= $e($t['demo_total']) ?></span> <span data-bind="demo-total">€ 0,00</span></p>
                        <button type="button" class="s-btn s-btn-coral" data-action="demo-pay"><?= $e($t['demo_pay']) ?></button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <?php if ($demoLink !== null && $demoQr !== null): ?>
    <section class="s-band s-scan" data-bind="demo-qr">
        <div class="s-wrap s-scan-in">
            <img class="s-scan-qr" src="<?= $e($demoQr) ?>" width="200" height="200" alt="QR-code demo">
            <div>
                <h2><?= $e($t['scan_title']) ?></h2>
                <p><?= $e($t['scan_text']) ?></p>
                <p><a href="<?= $e($demoLink) ?>" target="_blank" rel="noopener"><?= $e($t['scan_link']) ?> →</a></p>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <section class="s-band" id="functies">
        <div class="s-wrap">
            <h2 class="s-h2"><?= $e($t['features_title']) ?></h2>
            <div class="s-features">
                <?php foreach ($t['features'] as $i => [$title, $text]): ?>
                <article class="s-feature">
                    <svg viewBox="0 0 40 40" class="s-icon" aria-hidden="true"><?= [
                        '<rect x="7" y="9" width="26" height="22" rx="4"/><path d="M12 16h16M12 21h10M12 26h6"/>',
                        '<rect x="9" y="9" width="9" height="9" rx="1"/><rect x="22" y="9" width="9" height="9" rx="1"/><rect x="9" y="22" width="9" height="9" rx="1"/><path d="M23 23h3v3h-3zM28 28h3v3h-3z"/>',
                        '<rect x="8" y="8" width="24" height="24" rx="3"/><path d="M13 13l4 4M17 13l-4 4M23 13l4 4M27 13l-4 4M13 23l4 4M17 23l-4 4"/>',
                        '<path d="M10 30l6-18 6 18M12 24h8M26 12v18M22 16h8"/>',
                        '<circle cx="20" cy="14" r="5"/><path d="M10 32c0-6 4-10 10-10s10 4 10 10"/>',
                        '<path d="M9 31V19M17 31V12M25 31V22M33 31V9"/>',
                        '<rect x="12" y="5" width="16" height="24" rx="2"/><path d="M16 24h8M20 29v6M14 35h12"/>',
                        '<path d="M8 22h24M10 22c0 6 4 10 10 10s10-4 10-10M14 17c0-3 2-3 2-6M20 17c0-3 2-3 2-6M26 17c0-3 2-3 2-6"/>',
                        '<path d="M12 9h16l-2 23H14zM13 16h14"/><path d="M30 30l3 3 4-5"/>',
                    ][$i] ?? '' ?></svg>
                    <h3><?= $e($title) ?></h3>
                    <p><?= $e($text) ?></p>
                </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="s-band s-steps-band" id="stappen">
        <div class="s-wrap">
            <h2 class="s-h2"><?= $e($t['steps_title']) ?></h2>
            <ol class="s-steps">
                <?php foreach ($t['steps'] as $i => [$title, $text]): ?>
                <li class="s-step">
                    <svg viewBox="0 0 160 110" class="s-step-pic" aria-hidden="true"><?= [
                        '<rect x="20" y="10" width="120" height="86" rx="10" class="p-dev"/><rect x="30" y="20" width="100" height="66" rx="4" class="p-scr"/><text x="80" y="60" text-anchor="middle" class="p-code">K7Q 4PX</text>',
                        '<rect x="45" y="6" width="70" height="98" rx="10" class="p-dev"/>' . implode('', array_map(static fn (int $k): string => '<circle cx="' . (62 + ($k % 3) * 18) . '" cy="' . (32 + intdiv($k, 3) * 18) . '" r="6" class="p-key"/>', range(0, 8))) . '<rect x="62" y="16" width="36" height="6" rx="3" class="p-scr"/>',
                        '<rect x="12" y="20" width="62" height="78" rx="8" class="p-dev"/><rect x="20" y="28" width="22" height="18" rx="3" class="p-key"/><rect x="45" y="28" width="22" height="18" rx="3" class="p-key"/><rect x="20" y="50" width="22" height="18" rx="3" class="p-key"/><path d="M80 58h26" class="p-arrow"/><path d="M100 50l8 8-8 8" class="p-arrow"/><rect x="112" y="24" width="38" height="66" rx="3" class="p-bon"/><path d="M118 38h26M118 48h20M118 58h24" class="p-line"/>',
                    ][$i] ?? '' ?></svg>
                    <span class="s-step-nr"><?= $i + 1 ?></span>
                    <h3><?= $e($title) ?></h3>
                    <p><?= $e($text) ?></p>
                </li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>

    <section class="s-band">
        <div class="s-wrap s-shots">
            <img class="s-shot s-shot-phone" src="<?= $e($img('drankkaart-gsm.jpg')) ?>" width="520" height="885" alt="HorecaPOS op een gsm" loading="lazy">
            <div>
                <h2 class="s-h2"><?= $e($t['shots_title']) ?></h2>
                <p><?= $e($t['shots_text']) ?></p>
                <h3><?= $e($t['vat_title']) ?></h3>
                <p><?= $e($t['vat_text']) ?></p>
            </div>
            <img class="s-shot s-shot-wide" src="<?= $e($img('kassa-tablet.jpg')) ?>" width="1080" height="810" alt="HorecaPOS op een tablet" loading="lazy">
        </div>
    </section>

    <?php if ($quote !== null): ?>
    <section class="s-band s-quote-band">
        <div class="s-wrap">
            <h2 class="s-h2"><?= $e($t['quote_title']) ?></h2>
            <blockquote class="s-quote">
                <p><?= $e($quote['quote']) ?></p>
                <footer><?= $e(trim(($quote['name'] ?? '') . (($quote['org'] ?? '') !== '' ? ', ' . $quote['org'] : ''), ', ')) ?></footer>
            </blockquote>
        </div>
    </section>
    <?php endif; ?>

    <section class="s-band" id="prijs">
        <div class="s-wrap s-price">
            <div>
                <h2 class="s-h2"><?= $e($t['price_title']) ?></h2>
                <p class="s-amount"><?= $e($eur($priceCents)) ?> <span><?= $e($t['per_month']) ?></span></p>
                <?php if ($signup): ?>
                <a class="s-btn" href="<?= $e($basePath) ?>/aanmelden"><?= $e($fill($t['try'])) ?></a>
                <?php else: ?>
                <p class="s-muted"><?= $e($t['soon']) ?></p>
                <?php endif; ?>
            </div>
            <ul class="s-checks">
                <?php foreach ($t['price_items'] as $item): ?>
                <li><?= $e($fill($item)) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section class="s-band" id="vragen">
        <div class="s-wrap s-faq">
            <h2 class="s-h2"><?= $e($t['faq_title']) ?></h2>
            <div>
                <?php foreach ($t['faq'] as [$q, $a]): ?>
                <details class="s-qa">
                    <summary><?= $e($q) ?></summary>
                    <p><?= $e($a) ?></p>
                </details>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <section class="s-final">
        <div class="s-wrap s-final-in">
            <div>
                <h2><?= $e($t['final_title']) ?></h2>
                <p><?= $e($fill($t['final_text'])) ?></p>
            </div>
            <?php if ($signup): ?>
            <a class="s-btn s-btn-light" href="<?= $e($basePath) ?>/aanmelden"><?= $e($fill($t['try'])) ?></a>
            <?php else: ?>
            <a class="s-btn s-btn-light" href="<?= $e($basePath) ?>/beheer"><?= $e($t['nav']['login']) ?></a>
            <?php endif; ?>
        </div>
    </section>
</main>

<footer class="s-footer">
    <div class="s-wrap s-footer-in">
        <span>&copy; <?= $e(date('Y')) ?> <?= $e($appName) ?></span>
        <nav aria-label="Footer">
            <a href="<?= $e($basePath) ?>/help"><?= $e($t['footer']['help']) ?></a>
            <a href="<?= $e($basePath . ($lang === 'nl' ? '' : '/' . $lang) . '/hardware') ?>">Hardware</a>
            <a href="<?= $e($basePath) ?>/juridisch/voorwaarden"><?= $e($t['footer']['terms']) ?></a>
            <a href="<?= $e($basePath) ?>/juridisch/privacy"><?= $e($t['footer']['privacy']) ?></a>
            <a href="<?= $e($basePath) ?>/juridisch/subverwerkers"><?= $e($t['footer']['sub']) ?></a>
            <a href="<?= $e($basePath) ?>/kassa">Kassa</a>
        </nav>
        <?php if ($lang !== 'nl'): ?><small><?= $e($t['footer']['note']) ?></small><?php endif; ?>
    </div>
</footer>
