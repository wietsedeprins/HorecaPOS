// Sprint 20: schermafdrukken voor de handleiding (beheer, kassa, bediening, keukenscherm).
//
// Alleen voor een LOKALE demo-installatie met een lege organisatie (zie tools/handleiding/LEES-MIJ.md).
// Het script vult de demo zelf via de gewone schermen en API (catalogus, zaalplan, personeel,
// toestellen) en speelt dan een avond na. Nooit tegen productie gebruiken: het maakt een Z-rapport.
//
//   BASE=http://127.0.0.1:8098 OWNER_EMAIL=... OWNER_PASSWORD=... node tools/handleiding/schermafdrukken.js resources/help/img
//
// Uitvoer: JPEG's (kwaliteit 80) met vaste namen; de helpartikels verwijzen ernaar.
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const OUT = process.argv[2] || 'resources/help/img';
const ONLY = process.argv[3] || 'all'; // all | beheer | kassa | gsm | kds
const BASE = process.env.BASE || 'http://127.0.0.1:8098';
const OWNER_EMAIL = process.env.OWNER_EMAIL;
const OWNER_PASSWORD = process.env.OWNER_PASSWORD;
if (!OWNER_EMAIL || !OWNER_PASSWORD) { console.error('OWNER_EMAIL en OWNER_PASSWORD van de DEMO-eigenaar zijn nodig.'); process.exit(2); }
fs.mkdirSync(OUT, { recursive: true });
const state = {}; // alleen in het geheugen: elke run begint op een verse demo
const errors = [];

function b32(s) { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; for (const c of s.replace(/\s/g, '').toUpperCase()) bits += a.indexOf(c).toString(2).padStart(5, '0'); const out = []; for (let i = 0; i + 8 <= bits.length; i += 8) out.push(parseInt(bits.slice(i, i + 8), 2)); return Buffer.from(out); }
function totp(secret) { const step = Math.floor(Date.now() / 30000); const buf = Buffer.alloc(8); buf.writeUInt32BE(step, 4); const h = crypto.createHmac('sha1', secret).update(buf).digest(); const o = h[19] & 15; return String(((h.readUInt32BE(o) & 0x7fffffff) % 1000000)).padStart(6, '0'); }
async function shot(p, name, opts = {}) {
  await p.waitForTimeout(opts.wait || 450);
  await p.screenshot({ path: path.join(OUT, name + '.jpg'), type: 'jpeg', quality: 80, fullPage: !!opts.full, clip: opts.clip });
  console.log('  ' + name);
}
function watch(p, label) {
  p.on('pageerror', e => errors.push(label + ': ' + e.message));
  p.on('console', m => { if (m.type() === 'error' && !/favicon|401|403|404/.test(m.text())) errors.push(label + ': ' + m.text()); });
}
async function pin(t, digits) { for (const x of [...digits, 'OK']) await t.click(`[data-bind="pinpad"] .pin-key:text-is("${x}")`); }

const CSV = `categorie;product;variant;prijs;prijs_meenemen;btw_ter_plaatse;btw_meenemen;afdeling
Frisdrank;Spa plat;;2,60;;21;6;Bar
Frisdrank;Spa bruis;;2,60;;21;6;Bar
Frisdrank;Coca-Cola;;2,80;;21;6;Bar
Frisdrank;Fanta;;2,80;;21;6;Bar
Frisdrank;Ice Tea;;3,00;;21;6;Bar
Bier;Pils;25 cl;2,70;;21;21;Bar
Bier;Pils;50 cl;5,20;;21;21;Bar
Bier;Duvel;;4,80;;21;21;Bar
Bier;Westmalle Tripel;;5,20;;21;21;Bar
Bier;Kriek;;3,90;;21;21;Bar
Bier;Alcoholvrij bier;;3,20;;21;21;Bar
Warme dranken;Koffie;;2,80;;21;6;Bar
Warme dranken;Cappuccino;;3,50;;21;6;Bar
Warme dranken;Thee;;2,80;;21;6;Bar
Warme dranken;Warme chocomelk;;3,60;;21;6;Bar
Wijn;Huiswijn rood;glas;4,50;;21;21;Bar
Wijn;Huiswijn rood;fles;22,00;;21;21;Bar
Wijn;Huiswijn wit;glas;4,50;;21;21;Bar
Wijn;Huiswijn wit;fles;22,00;;21;21;Bar
Wijn;Cava;glas;6,00;;21;21;Bar
Snacks;Chips;;2,00;;12;6;Bar
Snacks;Portie kaas;;7,50;;12;6;Keuken
Snacks;Bitterballen;;8,50;;12;6;Keuken
Eten;Croque monsieur;;9,50;;12;6;Keuken
Eten;Spaghetti bolognese;;14,50;;12;6;Keuken
Eten;Vol-au-vent met frietjes;;18,00;;12;6;Keuken
Eten;Pannenkoeken;;7,00;;12;6;Keuken`;

(async () => {
  const b = await chromium.launch();
  // ---------------- Beheer (pc, 1440 × 900) ----------------
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'nl-BE' });
  const a = await ctx.newPage(); watch(a, 'beheer');
  await a.goto(BASE + '/beheer');
  await a.waitForSelector('[data-form=login]');
  await shot(a, 'beheer-aanmelden');
  await a.fill('[data-form=login] [name=email]', OWNER_EMAIL);
  await a.fill('[data-form=login] [name=password]', OWNER_PASSWORD);
  await a.click('[data-form=login] button');
  await a.waitForSelector('[data-form="mfa-verify"]:visible, [data-bind="mfa-secret"]:not(:empty)');
  if (await a.isVisible('[data-form="mfa-verify"]')) {
    throw new Error('De demo-eigenaar heeft al tweestapsverificatie: begin op een verse demo (zie LEES-MIJ.md).');
  } else {
    state.mfa = await a.textContent('[data-bind="mfa-secret"]');
    await shot(a, 'beheer-tweestaps');
    await a.fill('[data-form="mfa-enroll"] [name=code]', totp(b32(state.mfa)));
    await a.click('[data-form="mfa-enroll"] button');
    await a.waitForSelector('[data-action="codes-saved"]');
    await shot(a, 'beheer-herstelcodes');
    await a.click('[data-action="codes-saved"]');
  }
  await a.waitForSelector('.sidebar:visible');
  const api = (method, url, body) => a.evaluate(async ([method, url, body]) => {
    const csrf = (await (await fetch('api/v1/auth/csrf')).json()).data.csrf_token;
    const r = await fetch(url.replace(/^\//, ''), { method, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' }, body: body ? JSON.stringify(body) : undefined });
    return { status: r.status, body: await r.json().catch(() => null) };
  }, [method, url, body]);
  const tab = async (main, t) => { await a.click(`[data-main="${main}"]`).catch(() => {}); await a.click(`[data-tab="${t}"]`); await a.waitForTimeout(700); };

  {
    console.log('Demo vullen…');
    const existing = (await api('GET', '/api/v1/catalog/admin')).body.data;
    if ((existing.products || []).length) throw new Error('De demo is niet leeg: begin op een verse demo.');
    await shot(a, 'beheer-start-leeg');
    const me = (await api('GET', '/api/v1/auth/me')).body.data;
    const loc = me.locations[0].id;
    const imp = await api('POST', '/api/v1/catalog/import', { csv: CSV, dry_run: false });
    if (imp.status !== 200 || (imp.body.data.errors || []).length) throw new Error('import: ' + JSON.stringify(imp.body));
    const floor = (await api('GET', '/api/v1/floor?location_id=' + loc)).body.data;
    const zaal = floor.areas[0].id;
    await api('POST', '/api/v1/floor/tables/bulk', { floor_area_id: zaal, from: 1, to: 10 });
    const terras = (await api('POST', '/api/v1/floor/areas', { location_id: loc, name: 'Terras', sort_order: 2 })).body.data.id;
    await api('POST', '/api/v1/floor/tables/bulk', { floor_area_id: terras, from: 1, to: 6, prefix: 'T' });
    // Personeel via het gewone formulier.
    await tab('team', 'users');
    for (const [name, role, p] of [['Mia', 'Bediening', '2580'], ['Tom', 'Bar', '1470'], ['Lotte', 'Manager', '369258']]) {
      await a.fill('[data-form="user-create"] [name=display_name]', name);
      await a.selectOption('[data-form="user-create"] [name=role_id]', { label: role });
      await a.fill('[data-form="user-create"] [name=pin]', p);
      if (role === 'Manager') {
        await a.fill('[data-form="user-create"] [name=email]', 'lotte@example.test');
        await a.fill('[data-form="user-create"] [name=password]', 'Demo-Lotte-Wachtwoord-1');
      }
      await a.click('[data-form="user-create"] button[type=submit]');
      await a.waitForSelector(`.person > span:text-is("${name}")`);
      if (role === 'Manager') { await a.fill('[data-form="user-create"] [name=email]', ''); await a.fill('[data-form="user-create"] [name=password]', ''); }
    }
    state.devices = {};
    for (const [key, name, type] of [['toog', 'Toog', 'pos'], ['gsm', 'Gsm bediening', 'pos'], ['keuken', 'Keukenscherm', 'kds']]) {
      const d = await api('POST', '/api/v1/devices', { location_id: loc, name, type });
      state.devices[key] = d.body.data.pairing_code;
    }
  }

  // ---------------- Kassa aan de toog (tablet, 1180 × 820) ----------------
  async function pair(context, key, label) {
    const t = await context.newPage(); watch(t, label);
    await t.goto(BASE + '/koppelen');
    await t.waitForSelector('.code-input');
    if (key === 'toog') await shot(t, 'kassa-koppelen');
    await t.fill('.code-input', state.devices[key]);
    await t.click('[data-form=pair] button');
    await t.waitForTimeout(1500);
    return t;
  }
  async function login(t, name, digits, shots) {
    await t.waitForSelector(`.tile:has-text("${name}")`);
    if (shots) await shot(t, shots + '-wie-ben-je');
    await t.click(`.tile:has-text("${name}")`);
    if (shots) {
      for (const x of digits.slice(0, 2)) await t.click(`[data-bind="pinpad"] .pin-key:text-is("${x}")`);
      await shot(t, shots + '-pin');
      for (const x of [...digits.slice(2), 'OK']) await t.click(`[data-bind="pinpad"] .pin-key:text-is("${x}")`);
    } else {
      await pin(t, digits);
    }
    await t.waitForSelector('[data-when="floor"]:not([hidden])');
  }
  async function add(t, cat, product, variant) {
    await t.click(`.cat-tab:text-is("${cat}")`);
    await t.click(`.ptile:has-text("${product}")`);
    if (variant) { await t.click(`[data-bind="modal-body"] .tile:has-text("${variant}")`); }
    await t.waitForTimeout(150);
  }
  const table = (t, name) => t.click(`[data-bind="tables"] .table-tile >> text="${name}"`);
  async function modalOk(t) { if (await t.isVisible('[data-bind="modal"]')) await t.click('[data-action="modal-ok"]'); }

  if (ONLY === 'all' || ONLY === 'kassa') {
    console.log('Kassa…');
    const kc = await b.newContext({ viewport: { width: 1180, height: 820 }, hasTouch: true, locale: 'nl-BE' });
    const t = await pair(kc, 'toog', 'kassa');
    await login(t, 'Tom', '1470', 'kassa');
    await shot(t, 'kassa-tafels-leeg');
    // Lade openen met wisselgeld.
    await t.click('.head-staff [data-action="menu"]');
    await shot(t, 'kassa-menu');
    await t.click('.pos-menu [data-action="drawer"]');
    await t.waitForSelector('[data-when="drawer"]:not([hidden])');
    await shot(t, 'kassa-lade-dicht');
    await t.fill('[data-bind="drawer-body"] input', '150,00');
    await shot(t, 'kassa-lade-openen');
    await t.click('[data-bind="drawer-body"] button:has-text("Lade openen")');
    await t.waitForTimeout(600);
    await shot(t, 'kassa-lade-open');
    await t.click('[data-action="drawer-back"]');
    // Tafel 1: drank en eten.
    await table(t, '1');
    await t.waitForSelector('[data-when="order"]:not([hidden])');
    await add(t, 'Bier', 'Duvel'); await add(t, 'Bier', 'Duvel');
    await t.click('.cat-tab:text-is("Bier")'); await t.click('.ptile:has-text("Pils")');
    await t.waitForSelector('[data-bind="modal"]:not([hidden])');
    await shot(t, 'kassa-variant');
    await t.click('[data-bind="modal-body"] .tile:has-text("50 cl")');
    await add(t, 'Frisdrank', 'Coca-Cola');
    await add(t, 'Eten', 'Croque monsieur'); await add(t, 'Eten', 'Spaghetti bolognese');
    await shot(t, 'kassa-bestellen');
    await t.click('.op-foot [data-action="send"]');
    await t.waitForTimeout(800);
    await shot(t, 'kassa-verstuurd');
    // Tafel 4 en de toog.
    if (await t.isVisible('[data-action="head-back"]')) await t.click('[data-action="head-back"]');
    await t.waitForSelector('[data-when="floor"]:not([hidden])');
    await table(t, '4');
    await add(t, 'Warme dranken', 'Koffie'); await add(t, 'Warme dranken', 'Cappuccino'); await add(t, 'Snacks', 'Bitterballen');
    await t.click('.op-foot [data-action="send"]'); await t.waitForTimeout(800);
    if (await t.isVisible('[data-action="head-back"]')) await t.click('[data-action="head-back"]');
    await t.click('[data-action="new-counter"]');
    await t.waitForSelector('[data-when="order"]:not([hidden])');
    await add(t, 'Bier', 'Kriek'); await add(t, 'Frisdrank', 'Spa bruis');
    await t.click('.op-foot [data-action="send"]'); await t.waitForTimeout(800);
    if (await t.isVisible('[data-action="head-back"]')) await t.click('[data-action="head-back"]');
    await t.waitForSelector('[data-when="floor"]:not([hidden])');
    await shot(t, 'kassa-tafels');

    // Keukenscherm zien voor we afrekenen.
    if (ONLY === 'all') {
      const kd = await b.newContext({ viewport: { width: 1280, height: 800 }, locale: 'nl-BE' });
      const k = await pair(kd, 'keuken', 'kds');
      await k.waitForTimeout(2500);
      await shot(k, 'kds');
      await kd.close();
    }

    // Tafel 1 afrekenen, cash.
    await table(t, '1');
    await t.waitForSelector('[data-when="order"]:not([hidden])');
    await t.click('.op-foot [data-action="checkout"]');
    await t.waitForSelector('[data-when="checkout"]:not([hidden])');
    await shot(t, 'kassa-afrekenen');
    if (await t.isVisible('[data-action="checkout-next"]')) await t.click('[data-action="checkout-next"]');
    await t.click('[data-action="pay-cash"]');
    await t.waitForSelector('[data-bind="cash-panel"]:not([hidden])');
    await t.click('[data-bind="cash-quick"] .btn >> nth=2');
    await shot(t, 'kassa-cash');
    await t.click('[data-action="cash-confirm"]');
    await t.waitForTimeout(400);
    if (await t.isVisible('[data-action="confirm-pay"]')) await t.click('[data-action="confirm-pay"]');
    await t.waitForSelector('[data-bind="paid"]:not([hidden])');
    await shot(t, 'kassa-betaald');
    await t.click('[data-action="paid-ticket"]');
    await t.waitForSelector('[data-when="ticket"]:not([hidden])');
    await shot(t, 'kassa-ticket');
    await t.click('[data-action="ticket-done"]');
    // Tafel 4 splitsen: deel met kaart (manueel, geen terminal in de demo).
    await table(t, '4');
    await t.waitForSelector('[data-when="order"]:not([hidden])');
    await t.click('.op-foot [data-action="checkout"]');
    await t.waitForSelector('[data-when="checkout"]:not([hidden])');
    await t.click('[data-action="select-none"]');
    await t.click('[data-bind="checkout-lines"] >> text=Bitterballen');
    await shot(t, 'kassa-afrekenen-deel');
    if (await t.isVisible('[data-action="checkout-next"]')) await t.click('[data-action="checkout-next"]');
    await t.click('[data-action="pay-card"]');
    await t.waitForTimeout(500);
    await shot(t, 'kassa-kaart');
    if (await t.isVisible('[data-bind="term-panel"] [data-action="card-manual"]')) await t.click('[data-bind="term-panel"] [data-action="card-manual"] >> nth=0');
    await t.waitForTimeout(400);
    await modalOk(t);
    await t.waitForSelector('[data-bind="paid"]:not([hidden])');
    await t.click('[data-action="paid-done"]');
    await t.waitForSelector('[data-when="floor"]:not([hidden])');
    await shot(t, 'kassa-tafels-na');
    // Einde van de avond: alles afrekenen (gepast cash).
    for (const open of ['4', null]) {
      if (open) await table(t, open); else await t.click('[data-bind="counter-orders"] .table-tile >> nth=0');
      await t.waitForSelector('[data-when="order"]:not([hidden])');
      await t.click('.op-foot [data-action="checkout"]');
      await t.waitForSelector('[data-when="checkout"]:not([hidden])');
      if (await t.isVisible('[data-action="checkout-next"]')) await t.click('[data-action="checkout-next"]');
      await t.click('[data-action="pay-cash"]');
      await t.click('[data-bind="cash-quick"] .btn >> nth=0');
      await t.click('[data-action="cash-confirm"]');
      await t.waitForSelector('[data-bind="paid"]:not([hidden])');
      await t.click('[data-action="paid-done"]');
      await t.waitForSelector('[data-when="floor"]:not([hidden])');
    }
    // Tickets, X en Z.
    await t.click('.head-staff [data-action="menu"]'); await t.click('.pos-menu [data-action="tickets"]');
    await t.waitForSelector('[data-when="tickets"]:not([hidden])'); await t.waitForTimeout(600);
    await shot(t, 'kassa-tickets');
    await t.click('[data-bind="ticket-list"] button >> nth=0');
    await t.waitForSelector('[data-when="ticket"]:not([hidden])');
    await shot(t, 'kassa-ticket-terugbetalen');
    await t.click('[data-action="ticket-done"]');
    // Lade sluiten: de kas tellen (150,00 wisselgeld + 54,40 cash = 204,40).
    await t.click('.head-staff [data-action="menu"]'); await t.click('.pos-menu [data-action="drawer"]');
    await t.waitForSelector('[data-when="drawer"]:not([hidden])'); await t.waitForTimeout(500);
    await t.click('[data-bind="drawer-body"] button:has-text("Lade sluiten")');
    await t.waitForSelector('[data-bind="modal"] .denoms');
    for (const [i, n] of [[2, '2'], [7, '2'], [10, '2']]) await t.fill(`[data-bind="modal"] .denoms input >> nth=${i}`, n);
    await shot(t, 'kassa-lade-tellen');
    await t.click('[data-action="modal-ok"]');
    await t.waitForTimeout(900);
    await shot(t, 'kassa-lade-gesloten');
    if (await t.isVisible('[data-action="drawer-back"]')) await t.click('[data-action="drawer-back"]');
    // Wisselen van persoon: vergrendelen en Lotte (manager) meldt zich aan.
    await t.click('.head-staff [data-action="lock"]');
    await t.waitForTimeout(500);
    await shot(t, 'kassa-vergrendeld');
    await login(t, 'Lotte', '369258');
    await t.click('.head-staff [data-action="menu"]');
    await shot(t, 'kassa-menu-manager');
    await t.click('.pos-menu [data-action="report"]');
    await t.waitForSelector('[data-when="report"]:not([hidden])'); await t.waitForTimeout(700);
    await shot(t, 'kassa-x-rapport');
    if (await t.isVisible('[data-action="close-day"]')) {
      t.once('dialog', d => { console.log('    bevestiging: ' + d.message().replace(/\s+/g, ' ')); d.accept(); });
      await t.click('[data-action="close-day"]');
      await t.waitForTimeout(1200);
      if (await t.isVisible('[data-bind="modal"]')) { await shot(t, 'kassa-z-vraag'); await t.click('[data-action="modal-ok"]'); await t.waitForTimeout(1200); }
      await shot(t, 'kassa-z-rapport');
    }
    if (await t.isVisible('[data-action="report-back"]')) await t.click('[data-action="report-back"]');
    await t.click('.head-staff [data-action="menu"]'); await t.click('.pos-menu [data-action="availability"]');
    await t.waitForSelector('[data-when="availability"]:not([hidden])'); await t.waitForTimeout(500);
    await shot(t, 'kassa-uitverkocht');
    await t.click('[data-action="availability-close"]');
    await kc.close();
  }

  // ---------------- Bediening met de gsm (390 × 844) ----------------
  if (ONLY === 'all' || ONLY === 'gsm') {
    console.log('Bediening (gsm)…');
    const gc = await b.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, locale: 'nl-BE' });
    const t = await pair(gc, 'gsm', 'gsm');
    await login(t, 'Mia', '2580', 'gsm');
    await shot(t, 'gsm-tafels');
    await t.click('.zone-tabs button:has-text("Terras")').catch(() => {});
    await t.waitForTimeout(400);
    await shot(t, 'gsm-terras');
    await table(t, 'T2');
    await t.waitForSelector('[data-when="order"]:not([hidden])');
    await shot(t, 'gsm-producten');
    await add(t, 'Bier', 'Westmalle Tripel'); await add(t, 'Bier', 'Westmalle Tripel');
    await add(t, 'Frisdrank', 'Ice Tea'); await add(t, 'Snacks', 'Portie kaas');
    await shot(t, 'gsm-bestellen');
    await t.click('[data-action="sheet-open"]');
    await t.waitForTimeout(500);
    await shot(t, 'gsm-bestelling');
    await t.click('.op-foot [data-action="send"]');
    await t.waitForTimeout(900);
    await shot(t, 'gsm-verstuurd');
    await gc.close();
  }

  // ---------------- Beheer na de avond: met cijfers ----------------
  if (ONLY === 'all' || ONLY === 'beheer') {
    console.log('Beheer…');
    for (const [main, t, name, full] of [
      ['verkoop', 'catalog', 'beheer-catalogus'], ['verkoop', 'floor', 'beheer-zaalplan'], ['verkoop', 'stock', 'beheer-voorraad'], ['verkoop', 'qr', 'beheer-qr'],
      ['cijfers', 'reports', 'beheer-dagafsluiting'], ['cijfers', 'analytics', 'beheer-rapporten'], ['cijfers', 'activity', 'beheer-activiteit'],
      ['vereniging', 'club', 'beheer-vereniging'],
      ['team', 'users', 'beheer-personeel'], ['team', 'roles', 'beheer-rollen'],
      ['toestellen', 'devices', 'beheer-toestellen'], ['toestellen', 'printers', 'beheer-printers'], ['toestellen', 'terminals', 'beheer-betaalterminal'],
      ['instellingen', 'settings', 'beheer-instellingen'], ['instellingen', 'locations', 'beheer-vestigingen'], ['instellingen', 'billing', 'beheer-abonnement'], ['instellingen', 'audit', 'beheer-auditlog'],
    ]) {
      await tab(main, t);
      await shot(a, name, { full });
    }
    await a.click('[data-tab="start"]'); await a.waitForTimeout(900);
    await shot(a, 'beheer-start');
    await a.click('[data-action="my-account"]'); await a.waitForTimeout(500);
    await shot(a, 'beheer-mijn-account');
    // gsm
    const m = await b.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, storageState: await ctx.storageState() });
    const g = await m.newPage(); watch(g, 'beheer-gsm');
    await g.goto(BASE + '/beheer'); await g.waitForSelector('.admin-topbar:visible'); await g.waitForTimeout(800);
    await g.click('[data-action="nav-toggle"]'); await g.waitForTimeout(400);
    await shot(g, 'beheer-gsm-menu');
    await m.close();
  }

  await b.close();
  console.log(errors.length ? 'JS-FOUTEN:\n' + errors.join('\n') : 'Geen JS-fouten.');
})().catch(e => { console.error(e); process.exit(1); });
