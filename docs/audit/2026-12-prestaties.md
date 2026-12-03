# Prestatie-audit HorecaPOS (december 2026)

Uitgevoerd op 3 december 2026, op de code van Sprint 17 (commit `906ccc6`).
Doel: nagaan hoe snel HorecaPOS werkt, nu en na een jaar gebruik, en wat het meeste
oplevert. Er is **niets gewijzigd** aan de code of aan pos.omewiet.be.

## Samenvatting

**Vandaag is HorecaPOS snel.** PHP zelf heeft 1 à 3 ms nodig per aanvraag. Het grootste deel van
de ± 135 ms die je op pos.omewiet.be ziet, is netwerk en hosting.

**Na een jaar gebruik worden een paar onderdelen duidelijk trager.** Een simulatie met een jaar
verkoop (36 500 tickets, ± 110 000 regels) toont **twee punten die de kassa zelf raken** en elke
dag erger worden:

1. **Afrekenen** kan per ticket 140 ms (of meer) duren in plaats van 0,1 ms. Eén databankvraag
   kiest soms de verkeerde index en doorzoekt dan **alle ticketregels ooit**. Tijdens de
   simulatie zakte de snelheid daardoor van 18 naar 2,5 tickets per seconde.
2. **Het keukenscherm** heeft 255 ms nodig per verversing. Na één jaar doorzoekt het 58 000
   oude bestelrondes, omdat afgerekende bestellingen in de keukenlijst blijven staan als
   "nieuw".

Daarnaast zijn er nog verbeterpunten:
- in Beheer zijn rapporten over 12 maanden traag (0,2 à 0,6 s);
- de archief-ZIP doet 12 453 databankvragen voor één maand (3 à 4 s);
- de hosting kan beter ingesteld worden: cache en compressie van JS/CSS.

| # | Punt | Wie merkt het | Nu (1 jaar data) | Na de oplossing (verwacht) | Werk |
|---|---|---|---|---|---|
| P1 | Afrekenen: query kiest soms de verkeerde index | **Kassa** | 0,1 ms of **140 ms+**, groeit elke dag | altijd < 1 ms | Klein |
| P2 | Keukenscherm: oude bestelrondes blijven "nieuw" | **Keuken** | 255 ms per verversing, groeit | < 10 ms | Klein–middel |
| P3 | Archief-ZIP: 4 queries per ticket | Beheer | 1 maand: 3,1–3,7 s, 12 453 queries; 1 jaar: waarschijnlijk time-out | < 0,5 s, ± 10 queries | Klein |
| P4 | Favorieten, X-rapport, voorraad, ledenrapport zonder passende index | Kassa / Beheer | 100–190 ms | < 10 ms | Klein |
| P5 | Rapporten over lange periodes rekenen alles opnieuw uit | Beheer | 12 maanden: 0,15–0,57 s | < 50 ms | Middel |
| P6 | Geen cache- en compressie-instellingen voor JS/CSS | Iedereen | Beheer: 19+ controles per bezoek; kassa.js 124 kB ongecomprimeerd | 0 controles; 30 kB | **Heel klein** (`.htaccess`) |
| P7 | Toestellen blijven vragen als het scherm uit staat; 3 aparte vragen om de 20 s | Hosting (429-limiet) | ± 0,38 aanvragen/s per kassa | ± 0,15/s | Klein |
| P8 | Veel kleine databankvragen per bestelling (54) | Kassa | ± 22 ms lokaal; op one.com meer | ± 25 queries | Middel |
| P9 | Statistieken van de databank verouderen | Alles | oorzaak van P1 | wekelijks vernieuwd | Klein |

Aanbevolen volgorde:
- **eerst P1, P2, P6 en P9**: samen ± 1 dag werk, en ze lossen de punten op die de kassa raken;
- **daarna P3, P4 en P7**;
- **P5 en P8** pas als de vereniging groeit.

---

## Werkwijze

| Stap | Hoe |
|---|---|
| Testdata van één jaar | Een vereniging gevuld via de **echte API**, dus met dezelfde code als de kassa. Hashketen, Z-rapporten en voorraad kloppen. 365 dagen × 100 tickets (1 tot 5 regels, cash of kaart), 120 producten, 30 tafels, 8 medewerkers, 300 leden. Resultaat: 36 500 tickets, 109 465 ticketregels, 130 741 bestelgebeurtenissen, 37 595 journaalregels, 365 Z-rapporten. |
| Metingen per scherm | 49 verzoeken, elk 5 keer. In de tabellen staat de **mediaan** en het **aantal SQL-queries** per verzoek. Gemeten in het proces zelf: zonder netwerk, zonder TLS en zonder webserver. Dit zijn dus de kosten van de app zelf. |
| Zware queries opsporen | De MariaDB general log per verzoek, daarna elke query opnieuw uitgevoerd en getimed, plus `ANALYZE FORMAT=JSON` (het echte uitvoeringsplan). |
| Opstarttijd | Lokale PHP-server met OPcache, 20 aanvragen per adres. |
| Code nagelezen | Polling in de schermen, cache-headers, `.htaccess`, de achtergrondtaken (`TaskRunner`) en de databankverbinding. |
| Productie | De eerdere belastingstest op pos.omewiet.be (`TEST_PLAN.md`, 21/11/2026). |

Omgeving: PHP 8.3.6, MariaDB 10.11, 4 cpu's.

**Beperkingen** (eerlijk gemeld):
- **Snellere machine dan productie.** Op one.com is de cpu trager en staat de databank op een
  andere server. Elke query kost daar extra wachttijd: met 0,5 ms per query geven 54 queries
  ± 27 ms extra. Vermenigvuldig de cijfers hieronder dus met **2 à 4**.
- **pos.omewiet.be is niet gemeten**: het netwerk van deze werkomgeving blokkeert de site.
- **Eén vestiging.** Met meerdere vestigingen groeien de tabellen sneller. De punten hieronder
  worden dan eerder merkbaar.

---

## Meetresultaten (één jaar data)

Lokale tijden zonder netwerk. Op productie komen daar ± 100–130 ms netwerk en hosting bij.

### Kassa en keuken

| Verzoek | Mediaan | Queries | Opmerking |
|---|---:|---:|---|
| Toestel herkennen (`/device`) | 4 ms | 4 | |
| Catalogus (120 producten, 61 kB) | 9 ms | 19 | Daarna 304 dankzij ETag |
| Zaalplan / tafels | 7 ms | 8 | Elke 5 s; meestal 304 |
| **Favorieten** | **186 ms** | 4 | Bij elke PIN-aanmelding → **P4** |
| Kassalade | 5 ms | 4 | |
| **X-rapport** | **123 ms** | 17 | → **P4** |
| Tickets van vandaag | 5 ms | 4 | |
| Leden zoeken | 5 ms | 5 | |
| Bestelling plaatsen (2 regels) | 22 ms | **54** | → **P8** |
| **Afrekenen** | **0,1 of 140 ms** (één query) | ± 45 | Hangt af van het queryplan → **P1** |
| **Keukenscherm** (bij een wijziging) | **255 ms** | 6 | Elke 3 s; 304 zolang er niets verandert → **P2** |

### Beheer

| Verzoek | 1 dag | 1 maand | 12 maanden |
|---|---:|---:|---:|
| Rapport Overzicht | 8 ms | 101 ms | **538 ms** |
| Rapport Producten | 10 ms | **413 ms** | **503 ms** |
| Rapport Tijd | 4 ms | 15 ms | 138 ms |
| Rapport Personeel | 10 ms | 50 ms | 248 ms |
| Rapport Betaalmiddelen | 5 ms | 15 ms | 176 ms |
| Rapport Btw | 6 ms | 17 ms | 163 ms |
| Alle vestigingen (Sprint 17) | | | **463 ms** |
| Dagboek | | 47 ms | 469 ms (123 kB) |
| Detail-CSV | | 111 ms | |
| Activiteit | 9 ms | 19 ms (200 kB) | |
| Bediend / Aanwezigheid | | 67 / 80 ms | |

| Verzoek | Mediaan | Queries |
|---|---:|---:|
| **Archief-ZIP, 1 maand** | **3 352 ms** | **12 453** |
| Ledenrapport | 263 ms | 20 |
| Voorraad | 192 ms | 7 |
| Z-rapporten, tickets, audit-log, leden, abonnement, vestigingen | 4–10 ms | 4–17 |

### Opstarten van PHP (lokaal, OPcache, zonder databank)

| Adres | Mediaan |
|---|---:|
| `/api/health` | 2,0 ms |
| `/` (startpagina) | 2,4 ms |
| `/kassa`, `/beheer` (lege schermen) | 1,1–1,6 ms |
| Statisch bestand (`kassa.js`) | 0,4 ms |

Het framework kost dus bijna niets. De router, de container en het laden van 22 modules met 282
routes per aanvraag zijn geen probleem.

### Productie (eerdere belastingstest, 21/11/2026)

| Profiel | Resultaat |
|---|---|
| Realistisch: 5 schermen, elke 3 s (± 1,6/s) | 0 fouten; mediaan 135 ms, 95 % 219 ms |
| Zwaar: ± 11 aanvragen/s vanaf één IP-adres | **65 % geweigerd (429) door de hosting**; mediaan 148 ms |

De hosting weigert dus aanvragen boven een zeker tempo **per IP-adres**. Alle toestellen in de
zaak delen één IP-adres. Daarom telt het aantal aanvragen van de toestellen (P7) mee.

---

## Bevindingen en oplossingen

### P1. Afrekenen: één query kiest soms de verkeerde index — Hoog

**Wat**: bij afrekenen zoekt `TicketRepository::unpaidLineIds` welke regels van een bestelling nog
open staan. Daarvoor telt een subquery per regel hoeveel er al betaald is.

MariaDB kan die subquery op twee manieren uitvoeren:

| Plan | Index | Doorzochte regels | Tijd |
|---|---|---|---|
| Goed | `(organization_id, order_line_id)` | 1 per regel | 0,08 ms |
| Fout | `(organization_id, id)` | **alle ticketregels van de vereniging** (89 000) | **140 ms** |

Welk plan gekozen wordt, hangt af van de **statistieken van de databank**. Tijdens de simulatie
koos MariaDB vanaf een bepaald moment het foute plan:
- de snelheid zakte van 18 naar 2,5 tickets per seconde;
- MariaDB stond op 100 % cpu en las 1,3 miljoen indexregels per seconde.

Na een `ANALYZE TABLE` (statistieken vernieuwen) was het meteen weer 0,08 ms.

**Waarom belangrijk**:
- dit gebeurt bij **elke afrekening**, en de tijd groeit met elk ticket;
- na 3 jaar duurt het foute plan ± 0,5 s per afrekening op een snelle machine, op one.com
  allicht meer dan 1 s;
- je merkt niet wanneer het omslaat.

**Bewijs**: `app/Modules/Payments/TicketRepository.php:267-277`; uitvoeringsplan met
`r_rows: 88951` op `uq_pos_ticket_lines_org_id`.

**Oplossing**:
- de query herschrijven als `LEFT JOIN ... GROUP BY ... HAVING` en de juiste index vastleggen
  (`FORCE INDEX (ix_pos_ticket_lines_order_line)`);
- dezelfde aanpak voor de twee andere subqueries met hetzelfde patroon:
  - het zaalplan (`OrderRepository.php:469-473`, open bedrag per tafel, elke 5 s per kassa);
  - `ActivityService::served` (`ActivityService.php:176`).

Met een test die het plan controleert op een tabel met veel rijen.

### P2. Keukenscherm: afgerekende bestellingen blijven "nieuw" — Hoog

**Wat**: het keukenscherm vraagt elke 3 seconden of er iets veranderd is (ETag). Bij elke
verandering wordt de lijst opnieuw opgebouwd: `OrderRepository::kdsSends`.

De query zoekt bestelrondes met status `new`, `in_progress` of `ready`. Maar een ronde die
**nooit op een keukenscherm is afgevinkt**, blijft voor altijd `new`, ook als de bestelling al
lang betaald is. Dat gebeurt bijvoorbeeld:
- met dranken voor de bar zonder scherm;
- in een zaak zonder keukenscherm.

Na een jaar staan er zo 57 736 rondes op `new`. De query overloopt ze allemaal en gooit ze dan
weg (`o.status = 'open'`).

Daarbovenop telt een subquery per ronde de open delen van een tafel, via de index
`(organization_id, table_id)`. Die index doorzoekt **alle bestellingen ooit** van die tafel
(± 1 000 per tafel na een jaar).

**Gemeten**: 255 ms per verversing (uitvoeringsplan: 57 736 + 36 505 rijen). Dat groeit elke dag.
Zolang er niets verandert, antwoordt de server met 304. Maar in de drukte verandert er bijna
elke verversing iets.

**Bewijs**: `app/Modules/Orders/OrderRepository.php:539-560`; `POS_order_sends`: 57 736 rijen
`new` na de simulatie.

**Oplossing**:
- De query laten **vertrekken van de open bestellingen**. Index
  `ix_pos_orders_location_status` bestaat al; dat zijn er altijd maar een handvol.
- Voor het tellen van tafeldelen `open_table_id` gebruiken. Die kolom staat alleen ingevuld bij
  open bestellingen en heeft al een index.
- Eventueel ook: bij het afsluiten van een bestelling de open rondes op `done` zetten. Een
  eenmalige migratie ruimt de oude rondes op.

Dezelfde subquery voor tafeldelen zit ook in de bon voor de keukenprinter
(`kitchenSend`, 2,7 ms per bon na een jaar).

### P3. Archief-ZIP: 4 queries per ticket — Middel

**Wat**: de maandelijkse archief-ZIP haalt elk ticket apart op, met zijn regels, btw en
betalingen. Voor 3 100 tickets geeft dat **12 453 queries** en 3,1–3,7 s lokaal.

Op one.com wordt dat trager:
- elke query kost daar ± 0,5–1 ms wachttijd: **+ 6 à 12 s**;
- een **jaararchief** (± 150 000 queries) haalt de maximale uitvoeringstijd van PHP
  waarschijnlijk niet.

**Bewijs**: general log van het verzoek: `SELECT * FROM POS_tickets WHERE ... id = ?` 3 100 keer,
en net zo voor regels, btw en betalingen.

**Oplossing**:
- per periode vier queries met `WHERE ticket_id IN (...)` in blokken van 500 tickets, of één
  `JOIN` per tabel;
- de bestaande test voor de archief-ZIP (inhoud en checksums) blijft het vangnet.

### P4. Favorieten, X-rapport, voorraad en ledenrapport: geen passende index — Middel

| Verzoek | Trage query | Oorzaak | Oplossing |
|---|---|---|---|
| Favorieten (186 ms, bij elke PIN-aanmelding) | `bestSellers`: verkopen van de laatste 30 dagen | Filter op `POS_order_lines.created_at` zonder index → alle 110 000 regels | Filter op `o.business_date` (heeft een index) of index `(organization_id, created_at)` |
| X-rapport (110 ms) | geannuleerde regels sinds de opening van de kassa | Filter op `l.voided_at` zonder index | Filter op de bestellingen van de huidige bedrijfsdag |
| Voorraad (104 ms) | `MAX(created_at)` per product | Gecorreleerde subquery per product | Eén `GROUP BY product_id` |
| Ledenrapport (182 ms) | omzet per maand via ledenbestellingen | Doorloopt alle ticketregels | Begrenzen op periode en lid |

### P5. Rapporten over lange periodes — Middel (later)

**Wat**: elk rapport telt de tickets en regels opnieuw op, voor de hele gekozen periode:
- 1 maand: 15–100 ms (Producten: 413 ms);
- 12 maanden: 140–540 ms lokaal;
- op one.com en met meerdere vestigingen: 1–2 s.

Dat is aanvaardbaar voor een rapport dat de eigenaar af en toe opent, maar het groeit wel mee
met de vereniging.

**Oplossing (later)**: een dagtabel `POS_daily_sales`, ingevuld bij het Z-rapport. Een
afgesloten dag verandert nooit meer. Dan rekent een jaarrapport met 365 rijen in plaats van
110 000.

Eerst nakijken waarom "Producten, 1 maand" bijna even traag is als 12 maanden. Waarschijnlijk is
dat hetzelfde planprobleem als bij P1: zie P9.

### P6. Cache en compressie voor JS/CSS — Middel, maar bijna gratis

**Wat**: de schermen laden hun bestanden met een versienummer (`app.js?v=<tijd>`). Dat is
goed: na een update laadt iedereen meteen de nieuwe versie. Maar `.htaccess` zegt niet hoe lang
een browser die bestanden mag bewaren.

| Scherm | Gevolg nu |
|---|---|
| Beheer (19 scripts + css + lettertypes) | Bij elk bezoek ± 22 controles bij de server, à ± 130 ms; 6 tegelijk |
| Kassa | `kassa.js` is 124 kB; gecomprimeerd maar 30 kB |

Of one.com zelf comprimeert, kon ik niet nakijken: de site is vanuit deze omgeving geblokkeerd.

| Bestand | Grootte | Gecomprimeerd (gzip) |
|---|---:|---:|
| `kassa.js` | 124 kB | 30 kB |
| `app.css` | 58 kB | 12 kB |
| `beheer.js` | 29 kB | 7 kB |

**Oplossing**: in `public/.htaccess`:

```apache
<IfModule mod_headers.c>
    <FilesMatch "\.(css|js|woff2|png|jpe?g|svg|webp|ico)$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
</IfModule>
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml text/csv
</IfModule>
```

- Het versienummer zorgt ervoor dat een update toch meteen zichtbaar is.
- JSON van de API wordt ook gecomprimeerd: de catalogus gaat van 61 kB naar ± 8 kB.
- Optioneel: de 19 beheerscripts bij het bouwen van de release samenvoegen tot één bestand.

### P7. Toestellen vragen ook als het scherm uit staat — Middel

**Wat**: een kassa met een aangemelde medewerker vraagt de server:
- elke 5 s het zaalplan;
- elke 20 s drie aparte dingen (printers, betaalterminal, lage voorraad);
- elke 30 s de QR-bestellingen.

Samen is dat ± **0,38 aanvragen per seconde**. Een keukenscherm vraagt ± 0,38/s. Ook als het
scherm in de achtergrond staat, blijft het tablet vragen: er is geen `visibilitychange`
in `kassa.js`.

Rekenvoorbeeld: 3 kassa's + 2 keukenschermen geven ± 1,9 aanvragen/s, allemaal van hetzelfde
IP-adres. Bij ± 11/s weigerde one.com al 65 %. De grens ligt ergens tussen 1,6 en 11/s; met de
belastingstest (profiel `stappen`) kan je ze bepalen. Er is nog marge, maar ook pieken tellen:
- afrekenen;
- de catalogus laden na een update;
- een beheerder die ondertussen rapporten opent.

**Oplossing**:
1. Stoppen met vragen als het scherm verborgen is (`document.hidden`), en meteen verversen bij
   terugkeer.
2. De drie vragen om de 20 s samenvoegen tot één `GET /api/v1/pos/status` met ETag.
3. Het zaalplan vraagt nu al alleen elke 5 s zolang het tafeloverzicht open staat. Overweeg 8 à
   10 s: een verandering van een collega komt dan iets later door, maar de server krijgt de
   helft minder aanvragen.

Resultaat: ± 0,15 aanvragen/s per kassa, dus 2 à 3 keer meer marge onder de limiet van de
hosting.

### P8. Veel kleine queries per bestelling — Laag (later)

**Wat**: één bestelling van 2 regels doet **54 queries**: aanmelding en rechten, prijs per regel,
een insert per regel, voorraad, printer en het antwoord. Lokaal is dat 22 ms. Op one.com staat
de databank op een andere server, dus elke query kost daar extra wachttijd.

**Oplossing**:
- prijzen van alle regels in één query ophalen;
- regels met één `INSERT` invoegen;
- organisatie-instellingen één keer per aanvraag lezen. Ze worden nu 3 à 4 keer apart gelezen:
  `feature_stock`, `vat_regime`, `members_required`, ...

Doel: ± 25 queries.

Twee kleinere punten in dezelfde lijn:
- **De databankverbinding** stuurt bij het openen 3 aparte instellingen (`SET NAMES`,
  `time_zone`, `sql_mode`). Dat kan in één opdracht (`Database.php:136-139`).
- **De achtergrondtaken** (`TaskRunner`) doen bij ongeveer 1 op 10 aanvragen 10 schrijfqueries,
  ook als er niets te doen is. Eén `SELECT` vooraf volstaat (`TaskRunner.php:68-77`). De
  gebruiker wacht daar niet op (`fastcgi_finish_request`), maar het houdt wel een van de 4
  PHP-processen bezet.

### P9. Statistieken van de databank vernieuwen — Middel

**Wat**: MariaDB vernieuwt de statistieken van een tabel pas als ± 10 % van de rijen veranderd
is. Bij tabellen die alleen groeien, raken ze dus snel verouderd. P1 toont dat dat een
traag plan kan opleveren.

**Oplossing**:
- een wekelijkse taak in `TaskRunner`: `ANALYZE TABLE` op de grote tabellen
  (`POS_tickets`, `POS_ticket_lines`, `POS_order_lines`, `POS_orders`, `POS_order_sends`,
  `POS_order_events`, `POS_fiscal_journal`). Elke tabel duurt maar enkele seconden;
- tot dan: dezelfde opdracht af en toe in phpMyAdmin (tabblad SQL), buiten de openingsuren.

---

## Wat al goed zit

| Onderwerp | Waarom goed |
|---|---|
| Framework | 1–3 ms per aanvraag: geen zware bibliotheken, `--classmap-authoritative`, OPcache |
| ETag/304 | Catalogus, zaalplan en keukenscherm antwoorden 304 als er niets veranderd is |
| Sessies | Alleen-lezen sessies zonder slot (`read_and_close`): parallelle aanvragen van één toestel wachten niet op elkaar |
| Toestel "laatst gezien" | Hoogstens één keer per minuut geschreven |
| Databank | Lazy verbinding: pagina's zonder databank openen er geen |
| Indexen | De rapporten gebruiken `(organization_id, location_id, business_date)`. Een dag of een week blijft snel, ook na een jaar. |
| Bij 429 | De schermen wachten de gevraagde tijd en vragen dan geleidelijk minder (keukenscherm: tot 30 s) |
| Lichte schermen | Geen frameworks: kassa = 3 scripts, ± 140 kB (± 35 kB gecomprimeerd) |

## Voorstel

Een kleine **Sprint 18 "snelheid en verharding"** met:

| Deel | Inhoud |
|---|---|
| **Kassa en keuken** | P1, P2, P4 (favorieten, X-rapport), P9 |
| **Hosting** | P6, plus B1 en B6 uit het beveiligingsverslag (dezelfde `.htaccess`) |
| **Toestellen** | P7 |
| **Beheer** | P3, P4 (voorraad, ledenrapport) |
| **Beveiliging** | B2–B5 uit het beveiligingsverslag |
| **Meten** | Hetzelfde meetscript met een jaar data, voor en na, met de cijfers in `TEST_PLAN.md` |

P5 (dagtabel) en P8 (minder queries per bestelling) kunnen later, als er meer verenigingen of
vestigingen zijn.
