// Sprint 24 e2e: jaaroverzicht (draait na s23-e2e.js, op dezelfde lokale testdatabase).
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const { execSync } = require('child_process');

// E2E_BASE: bv. https://pos.test.local:8443 voor de Docker-test achter een proxy (zie docs/DOCKER.md).
const BASE = process.env.E2E_BASE || 'http://127.0.0.1:8080';
const LAUNCH = process.env.E2E_RESOLVE ? { args: ['--host-resolver-rules=MAP ' + process.env.E2E_RESOLVE] } : {};
const SHOTS = process.env.E2E_SHOTS || '/tmp/horecapos-e2e-shots';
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
    const ctx = await browser.newContext({ ignoreHTTPSErrors: !!process.env.E2E_BASE, viewport: { width: 1280, height: 900 }, acceptDownloads: true });
    const a = await ctx.newPage();
    a.on('pageerror', (e) => console.log('PAGEERROR: ' + e.message));
    await a.goto(BASE + '/aanmelden');
    // Tweede aanmelding: nieuwe eigenaar-sessie met een code uit het geheim (in de testdatabase versleuteld,
    // dus via een nieuwe beheerder: Penningmeester met MFA-inschrijving).
    const call = (m, p, b) => a.evaluate(([m, p, b]) => (m === 'GET' ? window.HorecaApi.get(p) : (m === 'PUT' ? window.HorecaApi.put(p, b) : window.HorecaApi.post(p, b))).then((d) => ({ ok: true, d }), (e) => ({ ok: false, e: e.message })), [m, p, b]);
    const pw = process.env.E2E_PASSWORD;
    let r = await call('POST', '/api/v1/auth/login', { email: 'eigenaar@example.test', password: pw });
    assert(r.ok, 'eigenaar: wachtwoord');
    // Eigenaar is al ingeschreven in s23: code uit het bewaarde geheim van die run.
    const secret = fs.readFileSync(SHOTS + '/owner-secret.txt', 'utf8').trim();
    r = await call('POST', '/api/v1/auth/mfa/verify', { code: totp(secret, Math.floor(Date.now() / 30000) + 1) });
    assert(r.ok, 'eigenaar: tweestapsverificatie ' + (r.e || ''));
    await a.evaluate(() => window.HorecaApi.resetCsrf());

    await a.goto(BASE + '/beheer');
    await a.click('[data-tab="annual"]');
    await a.waitForSelector('.annual-cards');
    const year = new Date().getFullYear();
    const body = await a.textContent('[data-bind="ar-body"]');
    assert(body.includes('jaaroverzicht ' + year), 'kop met boekjaar ' + year);
    assert(body.includes('Staat van ontvangsten en uitgaven'), 'minimumschema aanwezig');
    assert(body.includes('Andere ontvangsten') && body.includes('Waarborgen niet teruggebracht (afgeboekt)'), 'afgeboekte waarborg als andere ontvangst');
    assert(body.includes('Verkoop Dranken'), 'verkoop per categorie');
    const income = await a.locator('.annual-card').first().textContent();
    console.log('    kaart: ' + income);
    await a.screenshot({ path: SHOTS + '/6-jaaroverzicht.png', fullPage: true });

    // Rubriek wijzigen: Dranken = Subsidies (alleen om het effect te zien) en boekjaar juli.
    await a.click('.annual-settings summary');
    await a.locator('.annual-settings label', { hasText: 'Dranken' }).locator('select').selectOption('subsidies');
    await a.locator('.annual-settings label', { hasText: 'Het boekjaar begint in' }).locator('select').selectOption('7');
    await a.locator('.annual-settings').getByRole('button', { name: 'Opslaan' }).click();
    await a.waitForSelector('text=Opgeslagen.');
    assert(sql("SELECT fiscal_year_start_month FROM POS_organizations LIMIT 1") === '7', 'boekjaar begint in juli');
    await a.waitForFunction(() => document.querySelector('[data-bind="ar-body"]').textContent.includes('jaaroverzicht ' + (new Date().getMonth() >= 6 ? new Date().getFullYear() : new Date().getFullYear() - 1) + '-'));
    const label = await a.$eval('[data-bind="ar-year"]', (s) => s.options[s.selectedIndex].textContent);
    assert(/^\d{4}-\d{4}$/.test(label), 'keuzelijst toont boekjaar ' + label);
    const sub = await a.locator('.annual-report tr', { hasText: 'Subsidies' }).first().textContent();
    assert(!sub.endsWith('€ 0,00'), 'Dranken telt nu bij Subsidies: ' + sub);

    // Excel en CSV downloaden.
    const [x] = await Promise.all([a.waitForEvent('download'), a.click('[data-action="ar-xlsx"]')]);
    const xp = SHOTS + '/' + x.suggestedFilename();
    await x.saveAs(xp);
    const head = fs.readFileSync(xp).slice(0, 2).toString();
    assert(head === 'PK' && x.suggestedFilename().endsWith('.xlsx'), 'Excel gedownload: ' + x.suggestedFilename());
    const [c] = await Promise.all([a.waitForEvent('download'), a.click('[data-action="ar-csv"]')]);
    const cp = SHOTS + '/' + c.suggestedFilename();
    await c.saveAs(cp);
    assert(fs.readFileSync(cp, 'utf8').includes('## Minimumschema'), 'CSV gedownload');

    // Afdrukken: PDF via de printweergave (zonder menu en knoppen).
    await a.evaluate(() => window.dispatchEvent(new Event('beforeprint'))); // zoals de browser bij Afdrukken
    await a.emulateMedia({ media: 'print' });
    assert(await a.isHidden('.side-nav') && await a.isHidden('[data-action="ar-print"]'), 'afdrukweergave zonder menu en knoppen');
    await a.pdf({ path: SHOTS + '/jaaroverzicht.pdf', format: 'A4' });
    assert(fs.statSync(SHOTS + '/jaaroverzicht.pdf').size > 5000, 'PDF gemaakt');
    await a.emulateMedia({ media: 'screen' });

    // Gsm: geen horizontale scroll buiten de tabellen.
    await a.setViewportSize({ width: 390, height: 844 });
    await a.waitForTimeout(300);
    assert(!(await a.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)), 'gsm: geen horizontale scroll');
    await a.screenshot({ path: SHOTS + '/7-jaaroverzicht-gsm.png', fullPage: true });
    await browser.close();
    console.log('KLAAR');
})().catch((e) => { console.error(e); process.exit(1); });
