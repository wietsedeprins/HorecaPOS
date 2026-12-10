# Sprint 18: snelheid en verharding — voorstel

Status: **uitgevoerd (2026-12-03)**; zie CHANGELOG en TEST_PLAN. Goedgekeurd met deze antwoorden:
1. **alles in één sprint**;
2. QR-limiet: **10 per uur per tafel + IP-adres, 60 per uur per IP-adres**;
3. PIN-blokkade **5 min → 30 min → 4 uur**, e-mail aan de eigenaar vanaf de 3e blokkade;
   managers en eigenaars krijgen een **PIN van 6 cijfers** (een kortere PIN moet bij de
   volgende aanmelding veranderen);
4. dagelijkse melding naar **de eigenaar én de platformbeheerder**;
5. optioneel erbij: **(b)** de meest gebruikte wachtwoorden weigeren en **(c)** de
   beheerscripts samenvoegen tot één bestand;
6. zaalplan blijft elke **5 s** verversen.

Gebaseerd op de twee audits van december 2026:
- `docs/audit/2026-12-prestaties.md` (P1–P9);
- `docs/audit/2026-12-beveiliging.md` (B1–B9).

Doel:
- de kassa en het keukenscherm blijven snel, ook na jaren gebruik;
- de site is moeilijker plat te leggen of te misbruiken;
- er komen geen nieuwe functies bij en aan de kassa verandert niets zichtbaars.

---

## Wat er in zit (en wat niet)

| Deel | Punten | Waarom nu |
|---|---|---|
| **A. Kassa en keuken sneller** | P1, P2, P4, P9 | Raakt de kassa; wordt elke dag erger |
| **B. Hosting** | P6, B1, B6 | Een paar regels in `.htaccess`, groot effect |
| **C. Minder aanvragen van toestellen** | P7 | Meer marge onder de limiet van one.com |
| **D. Beheer** | P3 (archief-ZIP), P4 (voorraad, ledenrapport) | Jaararchief loopt nu vast op one.com |
| **E. Beveiliging** | B2, B3, B4, B5, B9 | De middelgrote en kleine punten uit de audit |
| **F. Meten** | — | Dezelfde meting met een jaar testdata, voor en na |

**Niet in deze sprint** (later, als er meer verenigingen of vestigingen zijn):
- P5: een dagtabel voor rapporten over lange periodes;
- P8: minder queries per bestelling.

**Optioneel**, alleen als jij het wilt (zie de vragen onderaan):
- B7: IP-beperking voor platformbeheer;
- B8: een lijst met gelekte wachtwoorden;
- de beheerscripts samenvoegen tot één bestand.

---

## A. Kassa en keuken sneller

### A1. Afrekenen: altijd de juiste index (P1)

Het probleem: bij afrekenen kan MariaDB een verkeerd plan kiezen en dan alle ticketregels ooit
doorzoeken. Dat kost 140 ms per afrekening na een jaar en groeit.

Wat er verandert:
- `TicketRepository::unpaidLineIds` wordt herschreven tot een `LEFT JOIN ... GROUP BY`, met de
  index vastgelegd.
- Dezelfde aanpak voor de twee andere queries met hetzelfde patroon:
  - het zaalplan: het open bedrag per tafel, opgevraagd elke 5 s per kassa;
  - de activiteit: wie welke tafel bediende.
- Nieuwe test: op een tabel met veel ticketregels controleert de test het uitvoeringsplan
  (`EXPLAIN`). De test faalt als de query alle regels zou doorzoeken.

### A2. Keukenscherm: alleen open bestellingen (P2)

Het probleem: rondes die nooit op een keukenscherm zijn afgevinkt, blijven voor altijd "nieuw".
Na een jaar overloopt elke verversing 58 000 oude rondes: 255 ms.

Wat er verandert:
- De lijst vertrekt van de **open bestellingen**. Dat zijn er altijd maar een handvol, en er is
  al een index op.
- Het tellen van tafeldelen ("Tafel 4a / 4b") gebruikt de kolom `open_table_id`. Die geldt
  alleen voor open bestellingen en heeft al een index. Hetzelfde geldt voor de keukenbon op de
  printer.
- **Geen migratie nodig, en de oude gegevens blijven ongewijzigd.** Ze worden gewoon niet meer
  doorzocht.

Wat de keuken ziet, blijft hetzelfde: open bestellingen en hun rondes.

### A3. Favorieten en X-rapport (P4)

| Scherm | Nu | Wat er verandert |
|---|---|---|
| Favorieten (bij elke PIN-aanmelding) | 186 ms | Filter op bedrijfsdag (heeft al een index) in plaats van op aanmaaktijd |
| X-rapport | 123 ms | Geannuleerde regels zoeken via de bestellingen van de kassalade, niet over alle regels |

### A4. Statistieken van de databank vernieuwen (P9)

- Nieuwe achtergrondtaak in `TaskRunner`, **één keer per week**: `ANALYZE TABLE` op de 7 grote
  tabellen.
- Dat duurt enkele seconden. Het gebeurt tussen 4 en 6 uur 's nachts (Belgische tijd), zodra er
  een aanvraag binnenkomt. Is het die nacht stil, dan de eerstvolgende nacht.
- Komt in de lijst van taken op het tabblad Start van platformbeheer.

---

## B. Hosting (`public/.htaccess`)

| Punt | Regel | Effect |
|---|---|---|
| P6 | `Cache-Control: public, max-age=31536000, immutable` voor JS, CSS, lettertypes en afbeeldingen | Beheer: geen ± 22 controles meer bij elk bezoek. Na een update laadt iedereen toch meteen de nieuwe versie: het versienummer in de URL verandert. |
| P6 | `mod_deflate` voor HTML, CSS, JS, JSON, SVG en CSV | `kassa.js` 124 → 30 kB; de catalogus 61 → ± 8 kB |
| B1 | `LimitRequestBody 12582912` (12 MB) | Grote aanvragen worden geweigerd vóór PHP start |
| B1 | Dezelfde limiet in `Request::fromGlobals` (413 zonder de inhoud te lezen) | Ook op servers zonder deze Apache-instelling |
| B6 | CSP en HSTS ook op statische bestanden | Verdediging voor later (SVG) |

Alles staat binnen `<IfModule>`. Ondersteunt one.com een module niet, dan wordt die regel
genegeerd en werkt de site gewoon verder.

**Te controleren na de update** (staat in het stappenplan):
```bash
curl -sI https://pos.omewiet.be/assets/js/kassa.js -H 'Accept-Encoding: gzip'
```
Verwacht: `cache-control: public, max-age=31536000, immutable` en `content-encoding: gzip`.

---

## C. Minder aanvragen van toestellen (P7)

| Wat | Nu | Na Sprint 18 |
|---|---|---|
| Scherm verborgen of tablet in slaapstand | Blijft elke 5–30 s vragen | Stopt; ververst meteen bij terugkeer |
| Printers, betaalterminal, lage voorraad | 3 aparte aanvragen om de 20 s | 1 aanvraag `GET /api/v1/pos/status`, met ETag |
| Zaalplan | elke 5 s | elke 5 s (of 8 s, zie vraag 6) |
| **Totaal per kassa** | **± 0,38 per seconde** | **± 0,15–0,25 per seconde** |

Het keukenscherm stopt ook als het verborgen is. In de keuken staat dat scherm normaal altijd
open, dus daar verandert weinig.

---

## D. Beheer

| Punt | Nu | Wat er verandert |
|---|---|---|
| Archief-ZIP (P3) | 1 maand: 12 453 queries, 3–4 s; jaar loopt vast op one.com | Tickets, regels, btw en betalingen per blok van 500 tickets: ± 30 queries per maand. **De inhoud van de ZIP blijft exact dezelfde**, controleerbaar met de bestaande test (checksums). |
| Voorraad (P4) | 192 ms | "Laatste beweging" per product in één `GROUP BY` |
| Ledenrapport (P4) | 263 ms | Omzet van leden begrensd op de gekozen periode |

---

## E. Beveiliging

### E1. Grootte van aanvragen (B1)

Zie deel B.

### E2. QR-bestellen op café-wifi (B2)

Het probleem: na 10 QR-bestellingen per uur vanaf één IP-adres is dat adres een uur
geblokkeerd. Alle gasten op dezelfde wifi delen één IP-adres.

**Voorstel**: de limiet geldt per **tafel + IP-adres**: 10 per uur. Daarnaast een ruime limiet
per IP-adres alleen: 60 per uur.

Een drukke wifi met veel tafels wordt zo niet meer geblokkeerd. Wie expres vanaf één tafel veel
bestellingen plaatst, wordt wel nog tegengehouden. De bestaande limieten blijven:
- één bestelling per 30 s per tafel;
- een maximumbedrag per bestelling;
- een fout token telt mee voor een blokkade.

### E3. PIN raden (B3)

Nu: na 5 foute pogingen 5 minuten blokkade, zonder einde. Dat zijn ± 1 440 pogingen per dag.

**Voorstel**:

| Blokkade op dezelfde dag (per persoon, per toestel) | Duur |
|---|---|
| 1e | 5 minuten (zoals nu) |
| 2e | 30 minuten |
| 3e en volgende | 4 uur, en **e-mail aan de eigenaar** |

- De teller gaat terug op nul na 24 uur zonder fouten, of meteen zodra de juiste PIN gebruikt
  wordt.
- Dat geeft hoogstens ± 40 pogingen per dag. Een PIN van 4 cijfers raden duurt dan gemiddeld
  maanden in plaats van 3,5 dagen, en de eigenaar weet het meteen.
- Een manager of eigenaar kan een geblokkeerde collega vrijgeven: Beheer → Personeel →
  **Blokkade opheffen**, met audit-log.

### E4. Aanmelding van de eigenaar (B4)

Nu: 5 foute wachtwoorden blokkeren dat e-mailadres 15 minuten, van overal.

**Voorstel**:
- De blokkade van 5 pogingen geldt per **e-mailadres + IP-adres**. Een ander IP-adres kan het
  account van de eigenaar dan niet meer blokkeren.
- Daarnaast een limiet per e-mailadres alleen: 50 pogingen per uur, daarna 1 uur blokkade.
  Dat beschermt tegen raden vanaf veel adressen.
- De limiet per IP-adres (30 per kwartier) blijft.

### E5. Eén CSV-functie (B5)

De vier verschillende CSV-functies worden één (`Analytics\Csv`). Daarmee:
- geen formules in Excel;
- regeleinden binnen een veld correct tussen aanhalingstekens.

Geldt voor Z-rapport, ledenexport, facturen en het rapport "alle vestigingen". De kolommen en
de opmaak blijven hetzelfde.

### E6. Melding bij verdachte activiteit (B9)

- Elke ochtend een korte e-mail naar de eigenaar, **alleen als er de vorige dag blokkades
  waren**: wachtwoord, PIN, koppelcode.
- Met het aantal per soort en het tijdstip, zonder IP-adressen.
- Daarnaast een regel op het tabblad Start in Beheer.

---

## F. Meten

- Hetzelfde meetscript als in de audit: een jaar testdata via de echte API, 49 verzoeken, en
  het aantal queries per verzoek.
- Voor en na in `TEST_PLAN.md`.
- Verwachte resultaten, op dezelfde machine:

| Verzoek | Audit | Doel |
|---|---:|---:|
| Afrekenen (de trage query) | 0,1 of 140 ms | < 1 ms, altijd |
| Keukenscherm bij een wijziging | 255 ms | < 10 ms |
| Favorieten | 186 ms | < 10 ms |
| X-rapport | 123 ms | < 15 ms |
| Archief-ZIP, 1 maand | 3 352 ms, 12 453 queries | < 500 ms, < 50 queries |
| Voorraad | 192 ms | < 20 ms |
| Ledenrapport | 263 ms | < 50 ms |

Ook een **belastingstest op pos.omewiet.be** na de update, met het bestaande script (profiel
`stappen`). Die bepaalt vanaf welk tempo one.com weigert. Ik kan die niet zelf op je server
draaien; jij stuurt mij het resultaat.

---

## Datamodel

**Geen nieuwe tabellen.** Eén kleine migratie, misschien:
- **een index** `POS_order_lines (organization_id, created_at)`, alleen als de favorieten via de
  bedrijfsdag niet snel genoeg worden. Eerst zonder index proberen. Op een tabel met 110 000
  regels duurt dit minder dan een seconde;
- **de nieuwe taak** in `POS_task_runs`: die wordt vanzelf aangemaakt, er is geen migratie
  nodig;
- **de PIN-blokkades** (E3) gebruiken de bestaande `POS_auth_throttle`, met een extra sleutel
  per dag.

---

## Testplan

- **PHPUnit**:
  - de bestaande 281 tests blijven slagen (PHP 8.3 en 8.5);
  - nieuwe tests:
    - queryplan van afrekenen en zaalplan op een grote tabel;
    - keukenscherm toont alleen open bestellingen, ook met oude rondes op "nieuw";
    - archief-ZIP: identieke inhoud en weinig queries;
    - aanvraag te groot geeft 413;
    - QR-limiet per tafel + IP;
    - oplopende PIN-blokkade, e-mail en vrijgeven;
    - blokkade van de eigenaar per IP;
    - CSV met formules en regeleinden;
    - dagelijkse melding;
    - `ANALYZE`-taak;
    - `/api/v1/pos/status` met ETag.
- **Playwright e2e**:
  - kassa: bestellen, afrekenen, keukenscherm;
  - stoppen met vragen in de achtergrond (het aantal aanvragen tellen);
  - blokkade opheffen in Beheer;
  - headers van statische bestanden (met Apache, zoals one.com).
- **Meting**: deel F.
- **Upgrade**: alle kit-SQL na elkaar, zoals elke sprint.

**Niet te testen in deze werkomgeving**:
- of one.com `mod_deflate` en `LimitRequestBody` echt toepast. Dat controleer je zelf met het
  `curl`-commando in deel B;
- de belastingstest op productie.

## Werk

Ongeveer **2 dagen**:

| Delen | Duur |
|---|---|
| A + B | ± 1 dag |
| C + D | ± ½ dag |
| E + F | ± ½ dag |

Kan ook in twee stappen: **18A** (A, B, C) en **18B** (D, E, F). Dan staat de winst voor de
kassa sneller online.

---

## Vragen aan jou

1. **Alles in één sprint**, of eerst 18A (kassa, keuken, hosting) en daarna 18B (beheer,
   beveiliging)?
2. **QR-limiet (E2)**: 10 per uur per tafel + IP, en 60 per uur per IP. Akkoord, of andere
   getallen?
3. **PIN-blokkade (E3)**: 5 min → 30 min → 4 uur, met een e-mail aan de eigenaar vanaf de 3e
   blokkade. Akkoord? En moeten managers en eigenaars een PIN van **6 cijfers** krijgen?
   Bestaande PIN's van 4 cijfers moeten dan bij de volgende aanmelding veranderen.
4. **Dagelijkse melding (E6)**: naar de eigenaar, naar jou als platformbeheerder, of naar
   beiden?
5. **Optioneel**: welke wil je erbij?
   - (a) platformbeheer alleen vanaf vaste IP-adressen;
   - (b) de 10 000 meest gebruikte wachtwoorden weigeren;
   - (c) de beheerscripts samenvoegen tot één bestand;
   - (d) geen van drie.
6. **Zaalplan**: blijft het elke **5 s** verversen, of **8 s**? 8 s geeft minder aanvragen,
   maar een collega's bestelling verschijnt tot 3 s later.
