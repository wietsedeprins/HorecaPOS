// Sprint 20: de drie handleidingen als één PDF (A4), rechtstreeks uit /help van een draaiende installatie.
//
//   BASE=http://127.0.0.1:8098 node tools/handleiding/pdf.js HorecaPOS-handleiding.pdf
//
// Leest alleen openbare hulppagina's; meldt zich nergens aan.
const { chromium } = require('playwright');

const OUT = process.argv[2] || 'HorecaPOS-handleiding.pdf';
const BASE = (process.env.BASE || 'http://127.0.0.1:8098').replace(/\/$/, '');
const ARTICLES = ['handleiding-bediening', 'handleiding-kassa', 'handleiding-beheer'];

(async () => {
  const b = await chromium.launch();
  const p = await b.newPage();
  const parts = [];
  for (const slug of ARTICLES) {
    const r = await p.goto(`${BASE}/help/${slug}`);
    if (!r || r.status() !== 200) throw new Error(`/help/${slug}: HTTP ${r && r.status()}`);
    // Afbeeldingen ingebed (data:-URI): de server weigert ze aan een andere oorsprong (CORP same-origin).
    let html = await p.$eval('article.legal', el => {
      el.querySelectorAll('img').forEach(i => { i.removeAttribute('loading'); i.setAttribute('src', i.src); });
      return el.innerHTML;
    });
    for (const src of [...new Set([...html.matchAll(/src="([^"]+)"/g)].map(m => m[1]))]) {
      const res = await p.request.get(src);
      if (!res.ok()) throw new Error(`${src}: HTTP ${res.status()}`);
      const uri = `data:${res.headers()['content-type'] || 'image/jpeg'};base64,${(await res.body()).toString('base64')}`;
      html = html.split(`src="${src}"`).join(`src="${uri}"`);
    }
    parts.push(html);
  }
  const css = await p.$$eval('link[rel=stylesheet]', ls => ls.map(l => l.href));
  const date = new Date().toLocaleDateString('nl-BE', { day: 'numeric', month: 'long', year: 'numeric' });
  const html = `<!doctype html><html lang="nl"><head><meta charset="utf-8"><base href="${BASE}/">
${css.map(h => `<link rel="stylesheet" href="${h}">`).join('\n')}
<style>
  @page { size: A4; margin: 16mm 15mm 18mm; }
  html, body { background: #fff !important; color: #111 !important; }
  body { font-size: 10.5pt; }
  .cover { height: 250mm; break-after: page; display: flex; flex-direction: column; justify-content: center; }
  .cover h1 { font-size: 30pt; margin: 0 0 6mm; }
  .cover p { font-size: 13pt; color: #444; margin: 1mm 0; }
  .toc { margin-top: 12mm; font-size: 12pt; }
  article.legal { break-before: page !important; max-width: none; display: block; }
  article h1 { font-size: 20pt; }
  article h2 { break-after: avoid; }
  .help-shot { break-inside: avoid; }
  .help-shot img { box-shadow: none; max-height: 115mm; width: auto; max-width: 100%; }
  .help-shot-phone img { max-height: 105mm; }
  table { font-size: 9.5pt; }
</style></head><body><div class="print-area">
<section class="cover"><h1>HorecaPOS<br>Handleiding</h1>
<p>Bediening (gsm) · Kassa (toog) · Beheer</p><p>Versie van ${date}</p>
<ol class="toc"><li>Handleiding bediening</li><li>Handleiding kassa</li><li>Handleiding beheer</li></ol>
<p class="small">Altijd de nieuwste versie: in Beheer onderaan op ? (hulp), of op /help van je HorecaPOS.</p></section>
${parts.map(h => `<article class="legal">${h}</article>`).join('\n')}
</div></body></html>`;
  await p.goto('about:blank'); // weg van de CSP van /help, anders telt de eigen opmaak niet
  await p.setContent(html, { waitUntil: 'networkidle' });
  const broken = await p.$$eval('img', is => is.filter(i => !i.complete || i.naturalWidth === 0).map(i => i.src));
  if (broken.length) throw new Error('Afbeeldingen niet geladen: ' + broken.join(', '));
  await p.pdf({ path: OUT, format: 'A4', printBackground: true, displayHeaderFooter: true, headerTemplate: '<span></span>',
    footerTemplate: '<div style="font-size:8pt;width:100%;text-align:center;color:#777">HorecaPOS · handleiding · <span class="pageNumber"></span>/<span class="totalPages"></span></div>' });
  await b.close();
  console.log('PDF: ' + OUT);
})().catch(e => { console.error(e); process.exit(1); });
