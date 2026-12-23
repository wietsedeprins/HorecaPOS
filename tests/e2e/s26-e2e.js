// Sprint 26 e2e: kiosk B (draait na s23-e2e.js en s25-e2e.js, op dezelfde lokale testdatabase).
// Beheer: menu via het formulier, vertaling, taal en betaalwijze per kiosk. Kiosk: Frans, "maak er een menu van?",
// betalen met de oefen-QR. Kassa: menutegel, onderdelen kiezen, menu annuleren als geheel.
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const { execSync } = require('child_process');

const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8080';
const LAUNCH = process.env.E2E_RESOLVE ? { args: ['--host-resolver-rules=MAP ' + process.env.E2E_RESOLVE] } : {};
const SHOTS = process.env.E2E_SHOTS || '/tmp/horecapos-e2e-shots';
const sql = (q) => execSync(process.env.E2E_SQL || 'mariadb -uroot -N horecapos_e2e', { input: q }).toString().trim();
const assert = (cond, text) => { if (!cond) { throw new Error('MISLUKT: ' + text); } console.log('OK  ' + text); };
function base32(s) {
    const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const c of s.replace(/[\s=]+/g, '').toUpperCase()) { bits += a.indexOf(c).toString(2).padStart(5, '0'); }
    const out = [];
    for (let i = 0; i + 8 <= bits.length; i += 8) { out.push(parseInt(bits.slice(i, i + 8), 2)); }
    return Buffer.from(out);
}
function totp(secret, step) {
    const b = Buffer.alloc(8);
    b.writeBigUInt64BE(BigInt(step));
    const h = crypto.createHmac('sha1', base32(secret)).update(b).digest();
    const o = h[h.length - 1] & 0xf;
    return String(((h.readUInt32BE(o) & 0x7fffffff) % 1000000)).padStart(6, '0');
}

(async () => {
    fs.mkdirSync(SHOTS, { recursive: true });
    const browser = await chromium.launch(LAUNCH);
    const admin = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 1280, height: 900 } });
    const a = await admin.newPage();
    a.on('pageerror', (e) => console.log('PAGEERROR beheer: ' + e.message));
    a.on('dialog', (d) => d.accept());
    await a.goto(BASE + '/aanmelden');
    const api = (m, p, b) => a.evaluate(([m, p, b]) => {
        const x = window.HorecaApi;
        const f = m === 'GET' ? x.get(p) : (m === 'PUT' ? x.put(p, b) : x.post(p, b));
        return f.then((d) => ({ ok: true, d }), (e) => ({ ok: false, e: { status: e.status, code: e.code, message: e.message, fields: e.fields } }));
    }, [m, p, b]);
    const must = async (m, p, b) => { const r = await api(m, p, b); if (!r.ok) { throw new Error(m + ' ' + p + ': ' + JSON.stringify(r.e)); } return r.d; };
    await must('POST', '/api/v1/auth/login', { email: 'eigenaar@example.test', password: process.env.E2E_PASSWORD });
    const secret = fs.readFileSync(SHOTS + '/owner-secret.txt', 'utf8').trim();
    // Een code die nog niet gebruikt werd (s23/s25 kunnen dezelfde stap al gebruikt hebben): zo nodig de volgende afwachten.
    let mfa = null;
    for (let attempt = 0; attempt < 2 && !(mfa && mfa.ok); attempt++) {
        if (attempt) { await a.waitForTimeout(31000); }
        for (const d of [0, 1, -1]) {
            mfa = await api('POST', '/api/v1/auth/mfa/verify', { code: totp(secret, Math.floor(Date.now() / 30000) + d) });
            if (mfa.ok) { break; }
        }
    }
    assert(mfa.ok, 'eigenaar: tweestapsverificatie');
    await a.evaluate(() => window.HorecaApi.resetCsrf());
    const me = await must('GET', '/api/v1/auth/me');
    const loc = me.locations[0].id;

    // Een drank voor op de kiosk (zonder alcohol), in de categorie Snacks van s25.
    const snacks = Number(sql("SELECT id FROM POS_categories WHERE name = 'Snacks' LIMIT 1"));
    await must('POST', '/api/v1/catalog/products', { category_id: snacks, name: 'Cola', tax_label_eat_in: 'A', tax_label_take_away: 'A', variants: [{ price_cents: 300 }], on_kiosk: true });
    const croque = Number(sql("SELECT v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE p.name = 'Croque' LIMIT 1"));
    const cola = Number(sql("SELECT v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE p.name = 'Cola' LIMIT 1"));

    // ---- Beheer: menu via het formulier (Catalogus → Menu's).
    await a.goto(BASE + '/beheer');
    await a.click('[data-tab="catalog"]');
    await a.click('[data-cat-tab="menus"]');
    await a.getByRole('button', { name: '+ Nieuw menu' }).click();
    const form = a.locator('form', { hasText: 'Nieuw menu' });
    await form.locator('label:has-text("Naam") input').first().fill('Croquemenu');
    await form.locator('label:has-text("Categorie") select').selectOption(String(snacks));
    await form.locator('label:has-text("Menuprijs") input').first().fill('8,50');
    await form.locator('label:has-text("Op de kiosk") input').check();
    const slots = form.locator('.menu-slot');
    await slots.nth(0).locator('input').first().fill('Croque');
    await slots.nth(0).getByRole('button', { name: '+ Product' }).click();
    await slots.nth(0).locator('select').selectOption(String(croque));
    await slots.nth(1).getByRole('button', { name: '+ Product' }).click();
    await slots.nth(1).locator('select').selectOption(String(cola));
    await slots.nth(1).getByRole('button', { name: '+ Product' }).click();
    const milk = await must('POST', '/api/v1/catalog/products', { category_id: snacks, name: 'Milkshake', tax_label_eat_in: 'A', tax_label_take_away: 'A', variants: [{ price_cents: 450 }] });
    // (de nieuwe milkshake staat nog niet in de keuzelijst: tweede keuze leeg laten = genegeerd)
    await a.screenshot({ path: SHOTS + '/16-beheer-menu.png' });
    await form.getByRole('button', { name: 'Opslaan' }).click();
    await a.waitForSelector('text=Menu bewaard.');
    const menuRow = sql("SELECT CONCAT(price_cents, '/', on_kiosk) FROM POS_menus WHERE name = 'Croquemenu'");
    assert(menuRow === '850/1', 'menu bewaard via het formulier: € 8,50, op de kiosk (' + menuRow + ')');
    assert(sql("SELECT COUNT(*) FROM POS_menu_slot_options o JOIN POS_menu_slots s ON s.id = o.slot_id JOIN POS_menus m ON m.id = s.menu_id WHERE m.name = 'Croquemenu'") === '2', 'twee keuzes (lege regel genegeerd)');
    const menuId = Number(sql("SELECT id FROM POS_menus WHERE name = 'Croquemenu'"));
    // Milkshake +1,00 als tweede drank (via de API).
    const def = (await must('GET', '/api/v1/catalog/menus')).menus.filter((m) => m.id === menuId)[0];
    const milkVariant = Number(sql('SELECT id FROM POS_product_variants WHERE product_id = ' + milk.id));
    await must('PUT', '/api/v1/catalog/menus/' + menuId, { name: def.name, category_id: def.category_id, price_cents: 850, on_kiosk: true,
        slots: [{ name: 'Croque', options: [{ variant_id: croque }] }, { name: 'Drank', options: [{ variant_id: cola }, { variant_id: milkVariant, extra_cents: 100 }] }] });

    // ---- Beheer: vertaling (Catalogus → Vertalingen).
    await a.click('[data-cat-tab="translations"]');
    await a.waitForSelector('input[aria-label="Frans: Croque"]');
    await a.fill('input[aria-label="Frans: Croque"]', 'Croque-monsieur');
    await a.fill('input[aria-label="Frans: Croquemenu"]', 'Menu croque');
    await a.screenshot({ path: SHOTS + '/17-beheer-vertalingen.png' });
    await a.getByRole('button', { name: 'Vertalingen opslaan' }).click();
    await a.waitForSelector('text=vertaling(en) bewaard.');
    assert(sql("SELECT text FROM POS_translations WHERE entity = 'product' AND language = 'fr' AND text = 'Croque-monsieur'") === 'Croque-monsieur', 'vertaling bewaard');

    // ---- Beheer: kiosk Inkom weer open, standaardtaal Frans, betalen: alleen QR.
    const kioskId = Number(sql("SELECT id FROM POS_devices WHERE name = 'Inkom' AND type = 'kiosk'"));
    await must('PUT', '/api/v1/devices/' + kioskId + '/kiosk', { closed: false });
    await a.click('[data-tab="devices"]');
    const drow = a.locator('tr', { hasText: 'Inkom' });
    await drow.locator('select[aria-label="Taal van kiosk Inkom"]').selectOption('fr');
    await a.waitForSelector('text=Standaardtaal bewaard: Frans.');
    await a.locator('tr', { hasText: 'Inkom' }).locator('select[aria-label="Betalen aan kiosk Inkom"]').selectOption('qr');
    await a.waitForSelector('text=Betaalwijze bewaard: alleen QR-code.');
    assert(sql('SELECT CONCAT(kiosk_language, "/", kiosk_pay) FROM POS_devices WHERE id = ' + kioskId) === 'fr/qr', 'kiosk: Frans, alleen QR');

    // ---- Kiosk (sessie van s25 bestaat niet meer: opnieuw koppelen met een nieuwe code).
    await must('POST', '/api/v1/devices/' + kioskId + '/revoke');
    const code = await must('POST', '/api/v1/devices/' + kioskId + '/pairing-code');
    const kctx = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 540, height: 960 }, deviceScaleFactor: 2, hasTouch: true });
    const k = await kctx.newPage();
    k.on('pageerror', (e) => console.log('PAGEERROR kiosk: ' + e.message));
    await k.goto(BASE + '/koppelen');
    await k.fill('.code-input', code.pairing_code);
    await k.click('[data-form="pair"] button[type="submit"]');
    await k.waitForURL(/\/kiosk$/);
    await k.waitForSelector('[data-when="welcome"]:not([hidden])');
    assert((await k.textContent('[data-when="welcome"] h1')).includes('Commandez et payez ici'), 'kiosk start in het Frans');
    await k.screenshot({ path: SHOTS + '/18-kiosk-frans.png' });
    await k.click('[data-mode="eat_in"]');
    await k.click('.kiosk-cat:text-is("Snacks")');
    const names = await k.$$eval('.kiosk-product-name', (n) => n.map((x) => x.textContent));
    assert(names.includes('Menu croque') && names.includes('Croque-monsieur') && names.includes('Cola') && !names.includes('Milkshake'), 'kaart in het Frans, menu als tegel, milkshake alleen in het menu: ' + names.join(', '));
    // Croque kiezen → "En faire un menu ?" → ja, met milkshake (+1,00).
    await k.locator('.kiosk-product', { hasText: 'Croque-monsieur' }).click();
    await k.click('[data-action="detail-add"]');
    await k.waitForSelector('[data-bind="suggest"]:not([hidden])');
    assert((await k.textContent('[data-bind="suggest-title"]')).includes('En faire un menu'), 'suggestie: menu voorstellen');
    await k.screenshot({ path: SHOTS + '/19-kiosk-menu-voorstel.png' });
    await k.click('[data-bind="suggest-items"] .kiosk-choice');
    await k.waitForSelector('[data-bind="detail"]:not([hidden])');
    await k.click('[data-bind="detail-variants"] .kiosk-choice:has-text("Milkshake")');
    assert((await k.textContent('[data-bind="detail-price"]')).includes('9,50'), 'menu: € 8,50 + € 1,00 meerprijs');
    await k.screenshot({ path: SHOTS + '/20-kiosk-menu-kiezen.png' });
    await k.click('[data-action="detail-add"]');
    await k.click('[data-action="cart"]');
    assert((await k.textContent('[data-bind="total"]')).includes('9,50'), 'mandje: € 9,50 (de losse croque werd het menu)');
    assert(await k.locator('[data-action="pay"][data-method="card"]').isHidden(), 'alleen QR: geen kaartknop');
    await k.click('[data-action="pay"][data-method="qr"]');
    await k.waitForSelector('[data-bind="pay-qr"]:not([hidden])');
    assert((await k.getAttribute('[data-bind="qr-img"]', 'src')).startsWith('data:image/'), 'QR-code op het scherm');
    await k.screenshot({ path: SHOTS + '/21-kiosk-qr.png' });
    await k.waitForSelector('[data-when="done"]:not([hidden])', { timeout: 20000 });
    await k.screenshot({ path: SHOTS + '/22-kiosk-nummer-frans.png' });
    const lines = sql("SELECT GROUP_CONCAT(CONCAT(l.product_name, ':', l.unit_price_cents, ':', l.price_source) ORDER BY l.id) FROM POS_order_lines l JOIN POS_kiosk_orders k ON k.order_id = l.order_id WHERE k.id = (SELECT MAX(id) FROM POS_kiosk_orders)");
    assert(/^Croque:\d+:menu,Milkshake:\d+:menu$/.test(lines), 'menu verkocht als twee regels: ' + lines);
    assert(sql('SELECT t.total_cents FROM POS_tickets t JOIN POS_kiosk_orders k ON k.ticket_id = t.id ORDER BY k.id DESC LIMIT 1') === '950', 'ticket € 9,50');
    assert(sql("SELECT CONCAT(channel, '/', provider) FROM POS_terminal_payments ORDER BY id DESC LIMIT 1") === 'qr/simulator', 'betaald met de (oefen-)QR');
    // Na de bestelling terug naar de standaardtaal.
    await k.waitForSelector('[data-when="welcome"]:not([hidden])', { timeout: 20000 });
    await k.click('[data-lang="en"]');
    assert((await k.textContent('[data-when="welcome"] h1')).includes('Order and pay here'), 'taal wisselen op het startscherm');

    // ---- Kassa: menutegel, onderdelen kiezen, versturen, menu annuleren.
    const dev = await must('POST', '/api/v1/devices', { location_id: loc, name: 'Toog 2', type: 'tablet' });
    const pos = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 1024, height: 768 } });
    const c = await pos.newPage();
    c.on('pageerror', (e) => console.log('PAGEERROR kassa: ' + e.message));
    c.on('dialog', async (d) => { await d.accept('Verkeerd getikt'); });
    await c.goto(BASE + '/koppelen');
    await c.fill('.code-input', dev.pairing_code);
    await c.click('[data-form="pair"] button[type="submit"]');
    await c.waitForURL(/kassa/);
    await c.getByRole('button', { name: 'Mia' }).click();
    for (const x of '593712') { await c.click('.pin-key:text-is("' + x + '")'); }
    await c.click('.pin-key:text-is("OK")');
    await c.waitForSelector('[data-action="new-counter"]:visible');
    await c.click('[data-action="new-counter"]');
    await c.click('.cat-tab:text("Snacks")');
    await c.click('.ptile-menu:has-text("Croquemenu")');
    await c.check('label:has-text("Cola") input');
    await c.click('[data-action="modal-ok"]');
    await c.waitForSelector('.dline:has-text("Croquemenu")');
    assert((await c.textContent('.dline:has-text("Croquemenu")')).includes('8,50'), 'kassa: menu in de nieuwe bestelling aan € 8,50');
    await c.screenshot({ path: SHOTS + '/23-kassa-menu.png' });
    await c.click('[data-action="send"]');
    await c.waitForTimeout(800);
    const posLines = sql("SELECT GROUP_CONCAT(CONCAT(product_name, ':', price_source) ORDER BY id) FROM POS_order_lines WHERE order_id = (SELECT MAX(o.id) FROM POS_orders o WHERE o.label IS NULL OR o.label <> 'Kiosk')");
    assert(posLines === 'Croque:menu,Cola:menu', 'kassa: menu als onderdelen naar de server: ' + posLines);
    const sum = sql("SELECT SUM(unit_price_cents * quantity) FROM POS_order_lines WHERE order_id = (SELECT MAX(o.id) FROM POS_orders o WHERE o.label IS NULL OR o.label <> 'Kiosk')");
    assert(sum === '850', 'menuprijs verdeeld over de onderdelen (som € 8,50)');
    await c.locator('.table-tile.busy', { hasText: 'Toog' }).first().click();
    await c.waitForSelector('.ticket-line:has-text("[Croquemenu]")');
    await c.locator('.ticket-line', { hasText: 'Cola' }).getByRole('button', { name: /annuleren/i }).click();
    await c.waitForSelector('text=Regel geannuleerd.');
    assert(sql("SELECT COUNT(*) FROM POS_order_lines WHERE price_source = 'menu' AND voided_at IS NOT NULL") === '2', 'één onderdeel annuleren = het hele menu');
    await c.screenshot({ path: SHOTS + '/24-kassa-menu-geannuleerd.png' });
    await browser.close();
    console.log('KLAAR');
})().catch((e) => { console.error(e); process.exit(1); });
