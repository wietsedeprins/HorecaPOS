# Deployment — HorecaPOS

> Sprint 0 voert **geen** deployment uit. Dit document beschrijft de beoogde procedure.
> Productie wordt pas aangeraakt na expliciete toestemming van de opdrachtgever.

## Doelomgeving: one.com Beginner (vastgesteld 2026-11-11)

| Kenmerk | Waarde | Gevolg |
|---|---|---|
| Pakket | one.com **Beginner** | Krapste pakket: limieten hieronder zijn harde grenzen |
| PHP | **8.5** actief; pdo_mysql, mbstring, intl, sodium, openssl, curl aanwezig | Applicatie vereist PHP ≥ 8.3; getest op 8.3 en 8.5 |
| MariaDB | **10.11.19**, **1 database** | Alleen productie op one.com; geen staging-/testdatabase daar (zie hieronder) |
| SSH | **Nee** (SFTP wel) | Geen `composer`/`php` op de server: release lokaal bouwen incl. `vendor/`; migraties via phpMyAdmin |
| Cron | **Nee** | Geen geplande taken; zie "Taken zonder cron" |
| Document root naar submap | **Ja** | Opstelling A (aanbevolen): `pos.omewiet.be` → `…/public` |
| `.htaccess`, mod_rewrite, mod_headers, AllowOverride | **Ja** | Beveiligingsregels uit de repository werken |
| Gelijktijdige PHP-processen (entry processes) | **4**, volledig voor de kassa (pos.omewiet.be is de enige website in het pakket) | Geen long polling/SSE; korte requests; zie "Capaciteit" |
| `memory_limit` | **128 MB** per request | Grote rapporten/exports streamen of pagineren; geen volledige datasets in geheugen laden |
| `max_execution_time` | **30 s** | Harde grens per request; streefduur blijft < 100 ms voor de API, < 5 s voor rapporten |
| `post_max_size` | **256 MB** (vastgesteld bij installatie) | Ruim voor uploads; de applicatie legt zelf strengere limieten op per uploadtype |
| Opslag | 25 GB | Ruim voldoende; logs worden automatisch na 30 dagen opgeruimd |
| SSL / HTTPS-redirect | **Ja**, actief; PHP ziet `HTTPS=on` rechtstreeks | `APP_TRUST_PROXY=false` blijft correct; HSTS en Secure-cookies werken (geverifieerd) |
| Client-IP | `REMOTE_ADDR` = echte IP van de bezoeker (geverifieerd) | Rate limiting per IP werkt zoals bedoeld; geen proxyconfiguratie nodig |
| Argon2id / `mail()` | Beide beschikbaar | Wachtwoordhashing zoals ontworpen; `mail()` bestaat, of verzenden echt aankomt is nog niet getest |
| Uitgaande verbindingen | **Toegestaan** (vast uitgaand IP-adres onbekend) | Betaal-/GKS-integraties mogelijk; IP-whitelisting bij derden kan problematisch zijn → verifiëren als een integratie het vereist |
| Back-ups one.com | **Dagelijks, 7 dagen bewaard** | Onvoldoende als enige back-up en voor de fiscale bewaarplicht: eigen exports en archivering verplicht (zie `DATABASE.md` § Back-ups) |
| Datacenter | **EU** | Verwerkersovereenkomst nog op te vragen (zie `COMPLIANCE.md`) |
| Domein | **pos.omewiet.be** | `APP_URL=https://pos.omewiet.be`, `APP_BASE_PATH` leeg |

### Gevolgen van één database

- De one.com-database is **uitsluitend productie**. Integratietests, experimenten en
  staging gebeuren **lokaal** (eigen MariaDB 10.11). Tests nooit tegen one.com draaien: ze
  verwijderen tabellen.
- Een echte staging-omgeving vereist later een tweede pakket/database of andere hosting.
- De database niet delen met andere toepassingen (bv. een website/WordPress op omewiet.be).

### Capaciteit: 4 gelijktijdige PHP-processen

Dit is de krapste beperking. Elk lopend PHP-request bezet één proces; een vijfde gelijktijdig
request wordt door de hosting geweigerd of moet wachten (meestal HTTP 503/508).
pos.omewiet.be is de enige website in het pakket, dus de 4 processen zijn volledig voor de kassa.
Zet er geen andere website bij zonder pakketupgrade.

Ontwerpregels die hieruit volgen (bindend voor volgende sprints):
1. **Geen long polling en geen Server-Sent Events** (die houden een proces vast). Realtime via
   korte polling.
2. API-requests streefduur **< 100 ms** aan serverzijde; zware rapporten gepagineerd en geïndexeerd.
3. Sessies zo kort mogelijk open (`session_write_close()` zodra de sessie gelezen is), zodat
   parallelle requests van hetzelfde toestel elkaar niet blokkeren.
4. Polling met **adaptief interval** (bv. KDS 3–5 s, inactieve toestellen 15–30 s) en goedkope
   "niets nieuws"-antwoorden (cursor/`ETag` → `304 Not Modified`).
5. Clients herproberen bij 503/508 met backoff; schrijfacties zijn idempotent (`Idempotency-Key`).
6. Statische bestanden (CSS/JS) worden door Apache geserveerd en kosten geen PHP-proces.

**Gemeten op pos.omewiet.be (2026-11-21, stresstest: 6 schermen × 3 verzoeken/s ≈ 11 verzoeken/s
vanaf één IP):** 65% van de verzoeken kreeg `429 Too Many Requests`, mediaan 148 ms. HorecaPOS
stuurt op deze endpoints nooit 429: het is een **limiet van de hosting per IP-adres**. Alle
toestellen in de zaak delen één publiek IP, dus die limiet geldt voor de hele zaak. Een drukke
dienst vraagt ±1,3 verzoeken/s. **Realistische test (5 schermen, elke 3 s, ±1,6 verzoeken/s):
0 fouten**, mediaan 135 ms, 95% 219 ms, max 414 ms; 97% van de antwoorden `304`. De exacte grens
ligt tussen **±3,5 verzoeken/s (foutloos) en ±7/s (38% geweigerd)**, gemeten met de stappentest.
De weigering komt van one.com's **Varnish**-proxy (`server: Varnish`, `retry-after: 5`).

Capaciteitsbudget (per zaak = per publiek IP, veilig rekenen met 3 verzoeken/s):
- tablet in tafeloverzicht: 0,2/s (elke 5 s) · keukenscherm: 0,33/s (elke 3 s) · versturen: kortstondig;
- dus ruim 10 actieve toestellen; een gewone zaak (3 tablets + 2 schermen ≈ 1,3/s) heeft ±2,5× marge;
- meer toestellen of kortere intervallen → eerst opnieuw meten.

Varnish en gegevens: alle API-antwoorden dragen `Cache-Control: no-store` of `private, no-cache`
en toestellen sturen cookies mee; standaard slaat Varnish zulke antwoorden niet op en geeft het
verzoeken met cookies door. Er worden dus geen persoonlijke of zaakgegevens gedeeld via de cache.
Tablet en keukenscherm wachten bij een 429 rustig (met `Retry-After`) en versturen blijft
idempotent.

Ruwe schatting: bij ~50 ms per request en 10 toestellen die elke 3 s pollen (≈ 3,3 req/s) is
gemiddeld ~0,2 proces bezet. Pieken (drukte, rapporten) moeten gemeten worden: belastingstest
gepland vóór de kassamodule in gebruik gaat.

### Taken zonder cron

1. Synchroon in het request als het snel is.
2. **Opportunistisch**: uitgevoerd tijdens een gewoon request, beschermd met een DB-lock
   (`GET_LOCK`) en een "laatst uitgevoerd"-tijdstempel. Eerste voorbeeld, al geïmplementeerd:
   het opruimen van oude logbestanden bij de eerste logregel van de dag.
3. Dagafsluiting (Z-rapport) is een **gebruikersactie**, geen geplande taak.
4. Optioneel later: een externe cron-dienst die een beveiligd endpoint aanroept — alleen na
   akkoord (derde partij).

## Vereisten van de applicatie

| Vereiste | Minimum |
|---|---|
| PHP | 8.3 of hoger (productie: 8.5) — Composer is vergrendeld op platform 8.3 |
| PHP-extensies | pdo, pdo_mysql, json, mbstring (standaard aanwezig bij one.com, te verifiëren) |
| Database | MariaDB 10.4+ of MySQL 5.7+ met InnoDB en utf8mb4 |
| Webserver | Apache met mod_rewrite (mod_headers aanbevolen) |
| HTTPS | Verplicht in productie |

## Document root

**Gekozen: opstelling A** — het subdomein `pos.omewiet.be` wijst naar de map `public/` van
het project. Voorbeeld: upload het project naar een map `horecapos/` en stel in het
controlepaneel de document root van `pos.omewiet.be` in op `horecapos/public`.

Let op: ligt `horecapos/` binnen de webroot van het hoofddomein, dan is het project ook
bereikbaar als `https://omewiet.be/horecapos/…`. Het `.htaccess`-bestand in de projectroot
blokkeert daar alle interne mappen en bestanden en stuurt de rest naar `public/`
(opstelling B blijft dus als tweede verdedigingslinie actief). Controleer de checklist in
`SECURITY.md` op **beide** adressen.

Opstelling B (volledig project in een vaste webroot, met `APP_BASE_PATH` indien in een
submap) blijft ondersteund, maar is hier niet nodig.

## Release bouwen (lokaal)

```bash
composer install                 # inclusief dev, voor tests
composer test                    # alle tests moeten slagen
php scripts/lint.php
bash scripts/build-release.sh    # maakt build/release/ zonder tests en dev-afhankelijkheden
```

`build/release/` bevat: `app/`, `config/`, `database/`, `public/` (incl. `assets/`),
`scripts/`, `storage/`, `vendor/` (alleen autoloader), `.htaccess`'s, `.env.example`, docs.

## Eerste installatie

Volg het stappenplan **`docs/INSTALLATIE-ONE-COM.md`** (macOS, zonder SSH en zonder lokale PHP).
Samengevat:

1. Controlepaneel: PHP 8.5, HTTPS + doorsturen voor `pos.omewiet.be`, databasegegevens noteren.
2. Lokaal (Terminal): `APP_KEY` en `SETUP_TOKEN` maken met `openssl rand`.
3. Installatiekit uitpakken, `.env` invullen, map `horecapos` via **SFTP** uploaden.
4. Document root van `pos.omewiet.be` → `horecapos/public`.
5. phpMyAdmin: `01-migraties.sql` importeren (6 migraties, `applied_by = manual`).
6. `https://pos.omewiet.be/api/health` → `ok`.
7. `https://pos.omewiet.be/setup` met het `SETUP_TOKEN`: eerste zaak en eigenaar. Daarna is
   `/setup` definitief uitgeschakeld; de regel `SETUP_TOKEN` uit `.env` verwijderen.
8. `/beheer`: aanmelden, eigen kassa-PIN instellen.
9. Controles (HTTPS-detectie, geblokkeerde bestanden, optioneel IP-/proxycontrole).

Alternatief met lokale PHP 8.3+: `php scripts/bootstrap-organization.php` levert SQL met alleen
een wachtwoordhash voor phpMyAdmin (dan is `SETUP_TOKEN` niet nodig).

Een installatiekit bouwen (ontwikkelaar): `bash scripts/build-release.sh`, daarna
`php scripts/migrate.php sql --all > 01-migraties.sql`.

Logbestanden lezen: via SFTP in `storage/logs/` (JSON, één regel per gebeurtenis).
Sessies staan in `storage/sessions/` (afgeschermd; PHP ruimt ze zelf op).

## Updates

Per sprint komt er een stappenplan (bv. `docs/UPDATE-SPRINT-2.md`). Principe: migraties zijn
**achterwaarts compatibel**, dus eerst de database bijwerken (phpMyAdmin), dan de bestanden.
Asset-URL's dragen een versie (`?v=<wijzigingstijd>`), zodat toestellen geen verouderde CSS/JS
uit hun cache blijven gebruiken.


1. Back-up van database én bestanden.
2. Nieuwe release bouwen en testen.
3. Onderhoudsmodus (later te implementeren: bestand `storage/maintenance` → 503).
4. Bestanden uploaden via SFTP (overschrijven; `.env` en `storage/` niet overschrijven).
5. Migraties uitvoeren via phpMyAdmin (`DATABASE.md`).
6. Healthcheck + rooktest; onderhoudsmodus uit.

Rollback: vorige release opnieuw uploaden + database-back-up terugzetten als een migratie
niet-compatibel was. Daarom: migraties bij voorkeur **achterwaarts compatibel** (expand/contract).

## Beperkingen en aandachtspunten

- Geen WebSocket-server en geen workers: realtime via polling (zie `ARCHITECTURE.md` § 6).
- Geen cron en geen SSH: periodieke taken opportunistisch of via gebruikersactie; beheer
  via SFTP en phpMyAdmin.
- 4 gelijktijdige PHP-processen: harde bovengrens voor gelijktijdige requests → meten
  vóór ingebruikname (zie "Capaciteit").
- Eén database: geen staging op one.com.
- Printers in het restaurant zijn niet bereikbaar vanaf one.com (zie `PRINTERS.md`).
- Bij groei naar SaaS met veel klanten is een VPS/managed platform waarschijnlijk nodig;
  de architectuur (geen hostingspecifieke code) houdt die migratie eenvoudig.

## Productie-installatie (2026-11-21)

Eerste installatie op `https://pos.omewiet.be` uitgevoerd door de opdrachtgever volgens
`docs/INSTALLATIE-ONE-COM.md`, release `42ac9d6`. Resultaten van stap 10:

| Controle | Resultaat |
|---|---|
| `/api/health` | `ok` (app en database) |
| `Strict-Transport-Security`-header | aanwezig |
| Interne bestanden (`.env`, config, logs, vendor, …) | allemaal 403/404 |
| `REMOTE_ADDR` | komt overeen met het IP van de bezoeker |
| `HTTPS` | `on` |
| `post_max_size` | 256M |
| `mail()` / Argon2id | beschikbaar / beschikbaar |

## Nog te verifiëren bij one.com

1. Wat gebeurt er precies bij overschrijding van de procesgrens (statuscode, wachtrij)? → vast te
   stellen tijdens de belastingstest.
2. Vast uitgaand IP-adres (alleen nodig als een betaal-/GKS-partner IP-whitelisting eist).
3. Kun je een one.com-back-up zelf terugzetten, en per database of alleen alles samen?
4. Verwerkersovereenkomst (GDPR) — opvragen door de opdrachtgever.
5. ~~Komen e-mails via `mail()` werkelijk aan?~~ **Vastgesteld (24/11/2026, door de uitbater):**
   `mail()` lukte niet op one.com; **SMTP werkt** (testmail vanuit platformbeheer).
   Gebruik op one.com dus:
   ```
   MAIL_DRIVER=smtp
   MAIL_SMTP_HOST=send.one.com
   MAIL_SMTP_PORT=465
   ```
   Daarbij `MAIL_SMTP_USERNAME`, `MAIL_SMTP_PASSWORD` en `MAIL_FROM_ADDRESS` van een echte
   mailbox. Het wachtwoord staat alleen in `.env` op de server.
