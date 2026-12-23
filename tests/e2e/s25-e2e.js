// Sprint 25 e2e: kiosk (draait na s23-e2e.js, op dezelfde lokale testdatabase).
// Beheer: kioskproducten met foto en een product met alcohol, kiosk aanmaken met oefenterminal.
// Kiosk (staand scherm): meenemen, product met keuze, mandje, betalen, nummer.
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const zlib = require('zlib');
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
/** Kleine effen PNG (geen externe bestanden nodig). */
function png(w, h, rgb) {
    const crc = (buf) => { let c = ~0; for (const x of buf) { c ^= x; for (let k = 0; k < 8; k++) { c = (c >>> 1) ^ (0xEDB88320 & -(c & 1)); } } return ~c >>> 0; };
    const chunk = (type, data) => { const l = Buffer.alloc(4); l.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([l, td, c]); };
    const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
    const raw = Buffer.alloc((w * 3 + 1) * h);
    for (let y = 0; y < h; y++) { for (let x = 0; x < w; x++) { const o = y * (w * 3 + 1) + 1 + x * 3; raw[o] = rgb[0]; raw[o + 1] = rgb[1]; raw[o + 2] = rgb[2]; } }
    return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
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
    // Een code die nog niet gebruikt werd (s23/s24 kunnen dezelfde stap al gebruikt hebben).
    let mfa = null;
    for (const d of [0, 1, -1]) {
        mfa = await api('POST', '/api/v1/auth/mfa/verify', { code: totp(secret, Math.floor(Date.now() / 30000) + d) });
        if (mfa.ok) { break; }
    }
    assert(mfa.ok, 'eigenaar: tweestapsverificatie');
    await a.evaluate(() => window.HorecaApi.resetCsrf());
    const me = await must('GET', '/api/v1/auth/me');
    const loc = me.locations[0].id;

    // Catalogus: kioskproducten (één met verplichte keuze), een product met alcohol.
    const cat = await must('POST', '/api/v1/catalog/categories', { name: 'Snacks' });
    const keuken = Number(sql("SELECT id FROM POS_production_areas WHERE name = 'Keuken' LIMIT 1"));
    const group = await must('POST', '/api/v1/catalog/modifier-groups', { name: 'Saus', min_select: 1, max_select: 1, modifiers: [{ name: 'Mayo', price_delta_cents: 0 }, { name: 'Ketchup', price_delta_cents: 50 }] });
    const friet = await must('POST', '/api/v1/catalog/products', { category_id: cat.id, production_area_id: keuken, name: 'Frieten', tax_label_eat_in: 'B', tax_label_take_away: 'C',
        variants: [{ name: 'Klein', price_cents: 350 }, { name: 'Groot', price_cents: 450 }], modifier_group_ids: [group.id], on_kiosk: true });
    await must('POST', '/api/v1/catalog/products', { category_id: cat.id, production_area_id: keuken, name: 'Croque', tax_label_eat_in: 'B', tax_label_take_away: 'C', variants: [{ price_cents: 650 }], on_kiosk: true });
    const r = await api('POST', '/api/v1/catalog/products', { category_id: cat.id, name: 'Kiosk-pils', tax_label_eat_in: 'A', tax_label_take_away: 'A', variants: [{ price_cents: 350 }], on_kiosk: true, contains_alcohol: true });
    assert(!r.ok && r.e.status === 422, 'alcohol + "op de kiosk" geweigerd');

    // Foto via het formulier in Beheer.
    fs.writeFileSync(SHOTS + '/frieten.png', png(64, 48, [230, 180, 40]));
    await a.goto(BASE + '/beheer');
    await a.click('[data-tab="catalog"]');
    await a.locator('tr', { hasText: 'Frieten' }).getByRole('button', { name: 'Bewerken' }).click();
    await a.locator('input[name="photo"]').setInputFiles(SHOTS + '/frieten.png');
    await a.waitForSelector('text=Foto bewaard.');
    assert(sql("SELECT COUNT(*) FROM POS_product_images WHERE product_id = " + friet.id) === '1', 'foto bewaard via het formulier');
    await a.check('input[name="contains_alcohol"]');
    assert(await a.locator('input[name="on_kiosk"]').isDisabled(), '"Bevat alcohol" schakelt "Op de kiosk" uit');
    await a.uncheck('input[name="contains_alcohol"]');
    await a.screenshot({ path: SHOTS + '/8-product-kiosk.png' });
    await a.getByRole('button', { name: 'Annuleren' }).click();

    // Kiosk met oefenterminal.
    const dev = await must('POST', '/api/v1/devices', { location_id: loc, name: 'Inkom', type: 'kiosk' });
    await must('PUT', '/api/v1/terminals/provider', { type: 'simulator' });
    const term = await must('POST', '/api/v1/terminals', { location_id: loc, name: 'Oefenterminal kiosk' });
    await must('PUT', '/api/v1/terminals/assign', { device_id: dev.device_id, terminal_id: term.id });
    const dl = await must('GET', '/api/v1/devices');
    assert(dl.kiosk.count >= 1, 'kiosk telt mee in de aanrekening (' + dl.kiosk.count + ')');

    const kctx = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 540, height: 960 }, deviceScaleFactor: 2, hasTouch: true });
    const k = await kctx.newPage();
    k.on('pageerror', (e) => console.log('PAGEERROR kiosk: ' + e.message));
    await k.goto(BASE + '/koppelen');
    await k.fill('.code-input', dev.pairing_code);
    await k.click('[data-form="pair"] button[type="submit"]');
    await k.waitForURL(/\/kiosk$/);
    await k.waitForSelector('[data-when="welcome"]:not([hidden])');
    assert(true, 'gekoppeld; /kassa stuurt door naar /kiosk; wachtscherm');
    await k.screenshot({ path: SHOTS + '/9-kiosk-welkom.png' });

    await k.click('[data-mode="take_away"]');
    await k.click('.kiosk-cat:text-is("Snacks")');
    const names = await k.$$eval('.kiosk-product-name', (n) => n.map((x) => x.textContent));
    assert(names.includes('Frieten') && names.includes('Croque') && !names.includes('Pils') && !names.includes('Kiosk-pils'), 'kaart: ' + names.join(', '));
    assert(await k.locator('.kiosk-product', { hasText: 'Frieten' }).locator('img').count() === 1, 'foto op de kiosk');
    await k.screenshot({ path: SHOTS + '/10-kiosk-kaart.png' });

    await k.locator('.kiosk-product', { hasText: 'Frieten' }).click();
    await k.click('[data-action="detail-add"]');
    assert(await k.isVisible('text=Maak nog een keuze bij "Saus".'), 'verplichte keuze afgedwongen');
    await k.click('.kiosk-choice:has-text("Groot")');
    await k.click('.kiosk-choice:has-text("Ketchup")');
    await k.click('[data-action="qty-plus"]');
    assert((await k.textContent('[data-bind="detail-price"]')).includes('10,00'), 'prijs in het venster: 2 × (4,50 + 0,50)');
    await k.screenshot({ path: SHOTS + '/11-kiosk-keuze.png' });
    await k.click('[data-action="detail-add"]');
    await k.locator('.kiosk-product', { hasText: 'Croque' }).click();
    await k.click('[data-action="detail-add"]');
    await k.click('[data-action="cart"]');
    assert((await k.textContent('[data-bind="total"]')).includes('16,50'), 'mandje: € 16,50');
    await k.screenshot({ path: SHOTS + '/12-kiosk-mandje.png' });

    const ordersBefore = sql('SELECT COUNT(*) FROM POS_orders');
    await k.click('[data-action="pay"]');
    await k.waitForSelector('[data-when="paying"]:not([hidden])');
    assert(sql('SELECT COUNT(*) FROM POS_orders') === ordersBefore, 'tijdens het betalen nog niets naar de keuken');
    await k.screenshot({ path: SHOTS + '/13-kiosk-betalen.png' });
    await k.waitForSelector('[data-when="done"]:not([hidden])', { timeout: 20000 });
    const number = (await k.textContent('[data-bind="number"]')).trim();
    assert(/^\d+$/.test(number), 'bestelnummer op het scherm: ' + number);
    await k.screenshot({ path: SHOTS + '/14-kiosk-nummer.png' });
    const row = sql("SELECT CONCAT(o.order_type, '/', o.label, '/', o.status, '/', t.total_cents) FROM POS_kiosk_orders k JOIN POS_orders o ON o.id = k.order_id JOIN POS_tickets t ON t.id = k.ticket_id ORDER BY k.id DESC LIMIT 1");
    assert(row === 'take_away/Kiosk/closed/1650', 'bestelling meenemen, afgesloten, ticket € 16,50 (' + row + ')');
    assert(sql("SELECT COUNT(*) FROM POS_order_sends s JOIN POS_kiosk_orders k ON k.order_id = s.order_id") !== '0', 'naar de keuken verstuurd');

    // Kiosk sluiten in Beheer: kiosk toont "Tijdelijk gesloten" na het terugkeren.
    await must('PUT', '/api/v1/devices/' + dev.device_id + '/kiosk', { closed: true });
    await k.reload();
    await k.waitForSelector('[data-when="closed"]:not([hidden])');
    assert(true, 'gesloten kiosk toont "Tijdelijk gesloten"');
    await k.screenshot({ path: SHOTS + '/15-kiosk-gesloten.png' });
    await browser.close();
    console.log('KLAAR');
})().catch((e) => { console.error(e); process.exit(1); });
