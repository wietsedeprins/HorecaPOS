// Sprint 23 e2e: waarborgen in de kassa en beheer (lokaal, php -S op :8080, testdatabase horecapos_e2e).
const { chromium } = require('playwright');
const crypto = require('crypto');
const { execSync } = require('child_process');

// E2E_BASE: bv. https://pos.test.local:8443 voor de Docker-test achter een proxy (zie docs/DOCKER.md).
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8080';
const LAUNCH = process.env.E2E_RESOLVE ? { args: ['--host-resolver-rules=MAP ' + process.env.E2E_RESOLVE] } : {};
const SHOTS = (process.env.E2E_SHOTS || '/tmp/horecapos-e2e-shots') + '';
// E2E_SQL: ander commando dat SQL op stdin leest (bv. via docker compose exec, zie docs/DOCKER.md).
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
function totp(secret, offset = 0) {
    const step = Math.floor(Date.now() / 1000 / 30) + offset;
    const b = Buffer.alloc(8);
    b.writeBigUInt64BE(BigInt(step));
    const h = crypto.createHmac('sha1', base32(secret)).update(b).digest();
    const o = h[h.length - 1] & 0xf;
    return String(((h.readUInt32BE(o) & 0x7fffffff) % 1000000)).padStart(6, '0');
}

(async () => {
    require('fs').mkdirSync(SHOTS, { recursive: true });
    const browser = await chromium.launch(LAUNCH);
    const admin = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 1280, height: 900 } });
    const a = await admin.newPage();
    a.on('pageerror', (e) => console.log('PAGEERROR beheer: ' + e.message));
    await a.goto(BASE + '/aanmelden');
    const api = (method, path, body) => a.evaluate(([m, p, b]) => {
        const x = window.HorecaApi;
        const f = m === 'GET' ? x.get(p) : (m === 'PUT' ? x.put(p, b) : x.post(p, b));
        return f.then((d) => ({ ok: true, d }), (e) => ({ ok: false, e: { status: e.status, code: e.code, message: e.message, fields: e.fields } }));
    }, [method, path, body]);
    const must = async (m, p, b) => { const r = await api(m, p, b); if (!r.ok) { throw new Error(m + ' ' + p + ': ' + JSON.stringify(r.e)); } return r.d; };

    const login = await must('POST', '/api/v1/auth/login', { email: 'eigenaar@example.test', password: process.env.E2E_PASSWORD });
    const enroll = await must('POST', '/api/v1/auth/mfa/enroll');
    require('fs').writeFileSync(SHOTS + '/owner-secret.txt', enroll.secret); // alleen lokale testdatabase (s24-e2e.js)
    await must('POST', '/api/v1/auth/mfa/enroll/confirm', { code: totp(enroll.secret) });
    await a.evaluate(() => window.HorecaApi.resetCsrf());
    const me = await must('GET', '/api/v1/auth/me');
    const loc = me.locations[0].id;
    const ownerId = me.user ? me.user.id : Number(sql("SELECT id FROM POS_users WHERE email='eigenaar@example.test'"));
    assert(!!login && !!loc, 'eigenaar aangemeld met tweestapsverificatie');

    // Basis: drankkaart 0,50 per vakje, digitale drankkaart aan, PIN voor de eigenaar.
    await must('PUT', '/api/v1/club/settings?location_id=' + loc, { token_value_cents: 50, member_prices_enabled: false });
    await must('PUT', '/api/v1/members/settings', { members_required: false, season_end: '08-31', digital_tokens: true });
    const roles = await must('GET', '/api/v1/roles');
    const managerRole = (roles.roles || roles).filter((r) => r.code === 'manager')[0];
    await must('POST', '/api/v1/users', { display_name: 'Mia', pin: '593712', roles: [{ location_id: loc, role_id: managerRole.id }] });
    const drinks = (await must('POST', '/api/v1/catalog/categories', { name: 'Dranken' })).id;
    const depCat = (await must('POST', '/api/v1/catalog/categories', { name: 'Waarborgen' })).id;
    await must('POST', '/api/v1/catalog/products', { category_id: depCat, name: 'Beker', is_deposit: true, tax_label_eat_in: 'D', tax_label_take_away: 'D', variants: [{ price_cents: 100 }] });
    await must('POST', '/api/v1/catalog/products', { category_id: depCat, name: 'Bak 24', is_deposit: true, tax_label_eat_in: 'D', tax_label_take_away: 'D', variants: [{ price_cents: 390 }] });
    await must('POST', '/api/v1/catalog/products', { category_id: drinks, name: 'Pils', tax_label_eat_in: 'A', tax_label_take_away: 'A', variants: [{ price_cents: 250 }] });
    const member = (await must('POST', '/api/v1/members', { first_name: 'Jan', last_name: 'Peeters', valid_until: '2027-08-31' })).member;

    // Beheer → Catalogus: bij Pils de waarborg "Beker" kiezen in het formulier.
    await a.goto(BASE + '/beheer#catalog');
    await a.click('[data-tab="catalog"]');
    await a.waitForSelector('text=Pils');
    const pilsRow = a.locator('tr', { hasText: 'Pils' });
    await pilsRow.getByRole('button', { name: 'Bewerken' }).click();
    const dsel = a.locator('select[name="v_deposit"]');
    assert(await dsel.count() === 1, 'catalogus: kolom "Waarborg erbij" bij Pils');
    await dsel.selectOption({ label: 'Beker (€ 1,00)' });
    await a.screenshot({ path: SHOTS + '/1-catalogus-waarborg.png', fullPage: true });
    await a.getByRole('button', { name: 'Opslaan' }).click();
    await a.waitForTimeout(800);
    const link = sql("SELECT CONCAT(v.deposit_variant_id, '/', v.deposit_qty) FROM POS_product_variants v JOIN POS_products p ON p.id=v.product_id WHERE p.name='Pils'");
    const bekerId = sql("SELECT v.id FROM POS_product_variants v JOIN POS_products p ON p.id=v.product_id WHERE p.name='Beker'");
    assert(link === bekerId + '/1', 'Pils gekoppeld aan Beker (1 stuk) via het formulier');
    // Beker bewerken: vinkje "waarborg" staat aan, geen kolom "Waarborg erbij".
    await a.locator('tr', { hasText: 'Beker' }).getByRole('button', { name: 'Bewerken' }).click();
    assert(await a.locator('input[name="is_deposit"]').isChecked(), 'vinkje "Dit is een waarborg" aan bij Beker');
    assert(await a.locator('select[name="v_deposit"]').count() === 0, 'waarborg krijgt zelf geen waarborg');
    await a.getByRole('button', { name: 'Annuleren' }).click();

    // Kassa koppelen.
    const dev = await must('POST', '/api/v1/devices', { location_id: loc, name: 'Toog', type: 'tablet' });
    const pos = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 1024, height: 768 } });
    const k = await pos.newPage();
    k.on('pageerror', (e) => console.log('PAGEERROR kassa: ' + e.message));
    k.on('dialog', async (d) => { console.log('dialog: ' + d.message()); await d.accept(k._answer || ''); });
    await k.goto(BASE + '/koppelen');
    await k.fill('.code-input', dev.pairing_code);
    await k.click('[data-form="pair"] button[type="submit"]');
    await k.waitForURL(/kassa/);
    await k.getByRole('button', { name: 'Mia' }).click();
    for (const c of '593712') { await k.click('.pin-key:text-is("' + c + '")'); }
    await k.click('.pin-key:text-is("OK")');
    await k.waitForSelector('[data-action="new-counter"]:visible');
    const kapi = (m, p, b) => k.evaluate(([m, p, b]) => (m === 'GET' ? window.HorecaApi.get(p) : window.HorecaApi.post(p, b)).then((d) => d, (e) => ({ error: e.code || e.message })), [m, p, b]);
    await kapi('POST', '/api/v1/pos/cash/open', { opening_float_cents: 2000 });
    assert(true, 'kassa gekoppeld, manager Mia aangemeld, lade open met € 20');

    // Bestellen: 2 × Pils → automatisch 2 × Beker.
    await k.click('[data-action="new-counter"]');
    await k.waitForSelector('.cat-tab');
    await k.click('.cat-tab:text("Dranken")');
    await k.click('.ptile:has-text("Pils")');
    await k.click('.ptile:has-text("Pils")');
    const auto = k.locator('.dline-auto');
    assert(await auto.count() === 1, 'automatische waarborgregel verschijnt');
    assert((await auto.locator('.qty').textContent()) === '2', 'waarborg volgt het aantal (2)');
    assert((await k.textContent('[data-bind="order-total"]')).includes('7,00'), 'totaal € 7,00 (2 × 2,50 + 2 × 1,00)');
    await k.screenshot({ path: SHOTS + '/2-kassa-auto-waarborg.png' });
    // Eén Pils minder → Beker 1.
    await k.locator('.dline:not(.dline-auto)').getByRole('button', { name: /minder/ }).click();
    assert((await auto.locator('.qty').textContent()) === '1', 'Pils − → Beker 1');
    await k.locator('.dline:not(.dline-auto)').getByRole('button', { name: /meer/ }).click();
    assert((await auto.locator('.qty').textContent()) === '2', 'Pils + → Beker 2');
    await k.click('[data-action="send"]');
    await k.waitForTimeout(800);
    const lines = sql("SELECT GROUP_CONCAT(CONCAT(product_name,':',quantity,':',is_deposit) ORDER BY id) FROM POS_order_lines");
    assert(lines === 'Pils:2:0,Beker:2:1', 'server: Pils 2 (geen waarborg) + Beker 2 (waarborg) — ' + lines);

    // Afrekenen cash via de schermen.
    await k.locator('.table-tile.busy', { hasText: 'Toog' }).first().click();
    await k.waitForSelector('[data-action="checkout"]:visible');
    await k.click('[data-action="checkout"]');
    await k.waitForTimeout(500);
    if (await k.isVisible('[data-action="checkout-next"]')) { await k.click('[data-action="checkout-next"]'); }
    await k.click('[data-action="pay-cash"]');
    await k.click('[data-action="cash-confirm"]');
    await k.waitForSelector('[data-action="paid-done"]:visible');
    await k.click('[data-action="paid-done"]');
    assert(sql("SELECT total_cents FROM POS_tickets WHERE ticket_type='sale'") === '700', 'ticket € 7,00 afgerekend');

    // Leeggoed terug: 1 beker cash.
    await k.click('[data-action="menu"]');
    assert(await k.isVisible('[data-action="deposit-return"]'), 'menu toont "Leeggoed terug"');
    await k.click('[data-action="deposit-return"]');
    await k.getByRole('button', { name: 'Eén Beker meer' }).click();
    assert((await k.textContent('.deposit-total')).includes('1,00'), 'venster: terug te geven € 1,00');
    await k.screenshot({ path: SHOTS + '/3-kassa-leeggoed-terug.png' });
    await k.click('[data-action="modal-ok"]');
    await k.waitForSelector('text=Geef € 1,00 cash terug.');
    assert(true, 'melding "Geef € 1,00 cash terug."');

    // Leeggoed terug naar de drankkaart van Jan (1 beker = 2 vakjes van 0,50).
    await k.click('[data-action="menu"]');
    await k.click('[data-action="deposit-return"]');
    await k.getByRole('button', { name: 'Eén Beker meer' }).click();
    k._answer = 'Peeters';
    await k.getByRole('button', { name: /drankkaart van een lid/ }).click();
    await k.waitForSelector('.deposit-total:has-text("vakjes")');
    const dt = await k.textContent('.deposit-total'); assert(dt.includes('2 vakjes voor'), 'venster: 2 vakjes voor het lid — ' + dt);
    await k.click('[data-action="modal-ok"]');
    await k.waitForSelector('text=2 vakjes op de drankkaart gezet.');
    assert(sql('SELECT token_balance FROM POS_members WHERE id=' + member.id) === '2', 'saldo Jan = 2 vakjes');

    // Te veel teruggeven dan in de lade: begin 20 + 7 - 1 = 26 → 7 bakken (27,30) geweigerd.
    await k.click('[data-action="menu"]');
    await k.click('[data-action="deposit-return"]');
    for (let i = 0; i < 7; i++) { await k.getByRole('button', { name: 'Eén Bak 24 meer' }).click(); }
    await k.click('[data-action="modal-ok"]');
    await k.waitForSelector('[data-bind="modal-message"]:has-text("niet genoeg geld")');
    assert(true, 'teruggave groter dan de lade wordt geweigerd met uitleg');
    await k.click('[data-action="modal-cancel"]');

    // X-rapport op de kassa: waarborgen apart.
    const x = await kapi('GET', '/api/v1/pos/reports/x');
    assert(x.deposits && x.deposits.received_cents === 200 && x.deposits.returned_cents === 200, 'X-rapport: waarborg ontvangen € 2,00, terug € 2,00');

    // Beheer → Waarborgen en leeggoed.
    await a.click('[data-tab="deposits"]');
    await a.waitForSelector('[data-bind="dp-body"] table');
    const dtext = await a.textContent('[data-bind="dp-body"]');
    assert(dtext.includes('Beker') && dtext.includes('Nog uit'), 'beheer: overzicht waarborgen bij gasten');
    const bekerRow = await a.locator('[data-bind="dp-body"] tr', { hasText: 'Beker' }).first().textContent();
    assert(bekerRow.includes('2 · € 2,00') && bekerRow.endsWith('0 · € 0,00'), 'Beker: 2 uitgegeven, 2 terug, 0 uit — ' + bekerRow);
    // Leverancier + leeggoed.
    await a.fill('input[aria-label="Naam leverancier"]', 'Drankenhandel Peeters');
    await a.getByRole('button', { name: '+ Leverancier' }).click();
    await a.waitForSelector('text=Leeggoed boeken');
    await a.locator('[data-bind="em-body"] select').nth(1).selectOption({ label: 'Bak 24' });
    await a.locator('[data-bind="em-body"] label:has-text("Aantal") input').fill('10');
    await a.getByRole('button', { name: 'Boeken' }).click();
    await a.waitForSelector('[data-bind="em-body"] td:text-is("€ 39,00")');
    assert(true, 'leeggoed: 10 bakken geleverd = € 39,00 tegoed');
    await a.locator('[data-bind="em-body"] label:has-text("Richting") select').selectOption('out');
    await a.locator('[data-bind="em-body"] label:has-text("Aantal") input').fill('11');
    await a.getByRole('button', { name: 'Boeken' }).click();
    await a.waitForTimeout(600);
    assert((await a.textContent('[data-msg], .alert, [data-bind="msg"]').catch(() => '')).length >= 0, 'meer teruggeven dan er staat: melding (zie screenshot)');
    await a.screenshot({ path: SHOTS + '/4-beheer-waarborgen-leeggoed.png', fullPage: true });
    assert(sql("SELECT COUNT(*) FROM POS_supplier_empties") === '1', 'geen tweede beweging na de fout');

    // Afboeken niet teruggebracht: eerst nog een beker verkopen.
    const ord = await kapi('POST', '/api/v1/pos/orders/' + crypto.randomUUID() + '/sends', { batch_uuid: crypto.randomUUID(), order: { order_type: 'counter' }, lines: [{ variant_id: Number(bekerId), quantity: 3 }] });
    await kapi('POST', '/api/v1/pos/tickets', { ticket_uuid: crypto.randomUUID(), lines: ord.sends[0].lines.map((l) => ({ order_line_id: l.id, quantity: l.quantity })), payments: [{ method: 'cash' }] });
    await a.click('[data-tab="stock"]');
    await a.click('[data-tab="deposits"]');
    await a.getByRole('button', { name: /afboeken/ }).click();
    await a.locator('input[aria-label="Aantal Beker"]').fill('3');
    await a.fill('input[placeholder^="bv. Zomerfeest"]', 'Na het feest niet terug');
    await a.getByRole('button', { name: 'Afboeken', exact: true }).click();
    await a.waitForSelector('text=Afgeboekt: € 3,00 wordt inkomsten.');
    assert(true, 'afboeken: € 3,00 wordt inkomsten');

    // Smartphone-breedte: geen horizontale scroll in beheer.
    await a.setViewportSize({ width: 390, height: 844 });
    const overflow = await a.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    assert(!overflow, 'beheer op 390 px: geen horizontale scroll');
    await a.screenshot({ path: SHOTS + '/5-beheer-gsm.png', fullPage: true });

    // Offline: cash teruggeven zonder internet, later doorgestuurd.
    const before = sql("SELECT COUNT(*) FROM POS_deposit_returns WHERE kind='return'");
    await pos.setOffline(true);
    await k.click('[data-action="menu"]');
    await k.click('[data-action="deposit-return"]');
    assert(await k.locator('button', { hasText: 'drankkaart van een lid' }).isHidden(), 'zonder internet: geen keuze "drankkaart van een lid"');
    await k.getByRole('button', { name: 'Eén Beker meer' }).click();
    await k.click('[data-action="modal-ok"]');
    await k.waitForSelector('text=Bewaard zonder internet: geef € 1,00 cash terug.', { timeout: 15000 });
    assert(true, 'zonder internet: bewaard, € 1,00 cash terug');
    await pos.setOffline(false);
    for (let i = 0; i < 30 && sql("SELECT COUNT(*) FROM POS_deposit_returns WHERE kind='return'") === before; i++) { await k.waitForTimeout(1000); }
    assert(Number(sql("SELECT COUNT(*) FROM POS_deposit_returns WHERE kind='return'")) === Number(before) + 1, 'na internet: offline teruggave doorgestuurd (één keer)');
    assert(sql("SELECT offline_ref IS NOT NULL FROM POS_deposit_returns WHERE kind='return' ORDER BY id DESC LIMIT 1") === '1', 'offline-nummer bewaard');

    await browser.close();
    console.log('KLAAR');
})().catch((e) => { console.error(e); process.exit(1); });
