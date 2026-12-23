# Testplan — HorecaPOS

## Testniveaus

| Niveau | Map | Wat | Afhankelijkheden |
|---|---|---|---|
| Unit | `tests/Unit` | Losse klassen: Env, Config, Router, Logger (redactie), SqlSplitter, Response, PasswordHasher | Geen |
| Feature | `tests/Feature` | Volledige HTTP-afhandeling via `Application::handle()` zonder webserver: startpagina, healthcheck, 404/405, foutafhandeling productie vs. debug, security headers, CSRF | Geen (SQLite in-memory als DB-stub voor de healthcheck) |
| Integration | `tests/Integration` | Echte MariaDB/MySQL: verbinding, sessie-instellingen (utf8mb4, UTC, strict mode), prepared statements, migrator (registratie, checksum, batch, phpMyAdmin-script) | Wegwerpbare testdatabase via `TEST_DB_*`; anders **overgeslagen** |
| Smoke (handmatig/script) | — | Ingebouwde PHP-server en Apache met `.htaccess`: bereikbaarheid van `/`, `/api/health`, assets; blokkade van interne bestanden | PHP CLI; Apache optioneel |

## Uitvoeren

```bash
composer install
php scripts/lint.php                 # syntaxcontrole
composer validate --strict
vendor/bin/phpunit                   # unit + feature (integratie wordt overgeslagen zonder DB)

# Integratietests tegen een LOKALE testdatabase (nooit productie: tests verwijderen tabellen)
TEST_DB_HOST=127.0.0.1 TEST_DB_DATABASE=horecapos_test \
TEST_DB_USERNAME=horecapos_test TEST_DB_PASSWORD=... vendor/bin/phpunit
```

Het one.com-pakket heeft maar **één** database (productie): integratietests draaien **altijd lokaal**.

Een testdatabase lokaal aanmaken (MariaDB 10.11, zelfde reeks als productie):

```sql
CREATE DATABASE horecapos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'horecapos_test'@'localhost' IDENTIFIED BY '<kies-een-lokaal-wachtwoord>';
GRANT ALL ON horecapos_test.* TO 'horecapos_test'@'localhost';
```

## Rooktest na deployment (https://pos.omewiet.be)

1. `GET /` → 200, HTML, pagina toont "Systeem online" na enkele seconden.
2. `GET /api/health` → 200 en `{"status":"ok","checks":{"app":"ok","database":"ok"},...}`.
   Response bevat geen versie, paden, hostnamen of foutdetails.
3. `GET /api/bestaat-niet` → 404 JSON. `POST /api/health` → 405.
4. Toegang geweigerd (403/404) voor: `/.env`, `/.git/config`, `/composer.json`,
   `/config/app.php`, `/storage/logs/`, `/vendor/autoload.php`, `/database/migrations/…`.
5. Response-headers bevatten `Content-Security-Policy`, `X-Frame-Options: DENY`,
   `Strict-Transport-Security` (via HTTPS) en **geen** `X-Powered-By`. Ontbreekt HSTS, dan
   herkent PHP HTTPS niet: zie `DEPLOYMENT.md`, installatie stap 9.
6. `http://pos.omewiet.be/` wordt doorgestuurd naar `https://`.
7. Staat het project in de webroot van omewiet.be: punt 4 ook via `https://omewiet.be/<projectmap>/…`.
8. phpMyAdmin: `SELECT version, checksum, applied_by FROM POS_schema_migrations ORDER BY id;` → alle
   migraties aanwezig, checksums gelijk aan die in het gegenereerde script (geen SSH, dus geen CLI).

## Toekomstige testlagen

- Sprint 1+: tests voor authenticatie, autorisatie (elke rol × elke gevoelige actie) en
  **tenant-isolatie** (cross-tenant-toegang moet altijd falen).
- Financiële logica: property-based tests op afronding/btw (som van regels = totaal).
- Browser-tests (Playwright) voor kassaflows op tablet- en smartphone-viewport — lokaal/CI
  uitgevoerd, geen runtime-afhankelijkheid in productie.
- Belastingtest van polling-endpoints op een staging-omgeving vergelijkbaar met one.com.
- CI (GitHub Actions): lint, composer validate, PHPUnit met MariaDB 10.11-service, op PHP 8.3 en 8.5.

## Belastingstest op pos.omewiet.be

| Datum | Profiel | Verzoeken | Resultaat |
|---|---|---|---|
| 2026-11-21 | stresstest (6 schermen × 3/s, ±11/s, één IP) | 1371 | 200=98, 304=378, **429=895** (65%); mediaan 148 ms, 95% 231 ms, max 2473 ms |
| 2026-11-21 | **realistisch** (5 schermen, elke 3 s, 180 s, ±1,6/s) | 295 | 200=10, 304=285, **0 fouten**; mediaan 135 ms, 95% 219 ms, max 414 ms |

| 2026-11-21 | **stappen** 1 / 2 / 4 / 8 per s (30 s per fase) | 26 / 51 / 104 / 214 | 0 / 0 / **0** / **82 × 429 (38%)** fouten; mediaan 134 / 146 / 202 / 156 ms |

Conclusie: een realistische belasting (5 schermen, iets meer dan een drukke dienst met 3 tablets
en 2 keukenschermen) verloopt foutloos op one.com Beginner. 97% van de antwoorden is `304 Not
Modified` (ETag werkt). **Grens per IP: foutloos tot ±3,5 verzoeken/s, weigeringen vanaf ±7/s.**
De 429 komt van one.com's **Varnish**-proxy (`server: Varnish`, `retry-after: 5`), niet van HorecaPOS.

Analyse: de 429-antwoorden komen van de hosting (HorecaPOS geeft geen 429 op `/api/v1/kds`,
`/api/v1/catalog` of `/api/health`). Gevolg: tablet en KDS wachten bij 429 (getest in Chromium met
gesimuleerde 429's: geen foutmelding op de tablet, KDS herstelt zelf). Nieuwe meting nodig met
de profielen `realistisch` en `stappen` (script getest tegen een nagebootste limiet van 3/s:
stappen 1–2/s zonder weigeringen, 4/s 30%, 8/s 65%).

## Verbetering: verlopen sessie in Beheer

**PHPUnit**: 274 tests geslaagd (PHP 8.3); `AuthApiTest` controleert de sessietijden in
`/api/v1/auth/me` en de code `unauthenticated` na 30 minuten.

**Browsertest**: (a) sessie op de server weg → bij de volgende klik het aanmeldscherm met "Je
sessie is verlopen", geen menu of oude gegevens meer; (b) niets doen (test met
`SESSION_IDLE_TIMEOUT=90`) → na 45 s vanzelf afgemeld, ook op de server.

**Niet getest**: platformbeheer in de browser (zelfde code als Beheer), op de echte server.

## Resultaten Sprint 26 (kiosk B: QR-code, talen, menu's, suggesties, papier)

Lokaal (PHP 8.3, MariaDB 10.11), met de oefenterminal en een nagebootste Mollie-API
(`tests/Support/FakeMollie.php`).

| Test | Resultaat |
|---|---|
| `Sprint26Test` (7 tests): menuprijs verdelen (som klopt altijd, gelijke resten, alles gratis) | OK |
| Menu's beheren: minstens 2 onderdelen, alcohol niet op de kiosk (wel aan de kassa), vakken behouden hun id, archiveren, verwijderen zolang nooit verkocht | OK |
| Menu aan de kassa: server rekent (prijs van de kassa genegeerd), meerprijzen erbovenop, één onderdeel annuleren = hele menu | OK |
| Ongeldige menu's geweigerd: onderdeel ontbreekt, product hoort er niet bij, ongelijke aantallen, twee keer hetzelfde onderdeel | OK |
| Kiosk: alleen QR, standaardtaal Frans, vertalingen, suggesties (alleen kioskproducten, niet zichzelf), product alleen-in-menu niet los te koop, menu meenemen met oefen-QR, menu met alcohol verdwijnt van de kiosk | OK |
| QR via Mollie naast een SumUp-terminal: sleutel nooit terug naar de browser, `bancontact` en `redirectUrl` `/betaald`, idempotentiesleutel, vervalste webhook genegeerd, echte webhook → betaald → afgewerkt, terugbetalen via Mollie (niet SumUp) | OK |
| Zonder https-`APP_URL` geen QR; klant annuleert → ook bij Mollie geannuleerd, niets naar de keuken | OK |
| `PrintBridgePaperTest`: statusbyte papier ok / bijna op / op, geen of ongeldig antwoord | OK |
| `UpgradePathTest`: 43 migraties, bestaande regels zonder menu | OK |
| `TenantIsolationTest`: menu's van een andere vereniging lezen, wijzigen of verwijderen | geweigerd |
| Volledige suite | 356 tests, 20 075 asserties OK; lint 0 fouten (370 bestanden) |
| Playwright `s23` → `s25` → `s26-e2e.js`: menu via het formulier, vertalingen, taal en betaalwijze per kiosk, kiosk in het Frans, "En faire un menu ?", menu met meerprijs, oefen-QR, nummer, taal wisselen; kassa: menutegel, onderdelen kiezen, versturen, menu annuleren | **OK** |

Niet getest: een echte Mollie-account (QR scannen met de Bancontact-app, webhook van buitenaf),
een echte printer zonder papier (papiersensor), de kiosk op de Raspberry Pi.

## Resultaten stresstest (scripts/stresstest.php)

Lokaal (PHP 8.3, ingebouwde server met 8 werkers, MariaDB 10.11), testbanner aan, oefenterminal:

| Test | Resultaat |
|---|---|
| 4 kassa's, 20 bestellingen/min, 40 % kaart, 60 s | 79 tickets, 0 fouten, 95 % ≤ 21 ms |
| 8 kassa's zo snel mogelijk, 45 s (vóór correctie) | 493 tickets, **2 × HTTP 500 door een deadlock** |
| 10 kassa's zo snel mogelijk, 90 s (na correctie) | 1010 tickets (220 kaart), 0 fouten, 95 % ≤ 18 ms; journaal intact (1020 posities) |
| In het Docker-image (PHP 8.5), 3 kassa's | 19 tickets, 0 fouten |
| Via `http://localhost` met `SESSION_SECURE=true` | werkt (zoals in de container) |
| Zonder testbanner / foute PIN / foute opties | geweigerd; bij een foute PIN start alleen kassa 1 |

`TransactionRetryTest` (3 tests): opnieuw na een deadlock, standaard niet, en nooit bij een
andere fout. Volledige suite: 340 tests OK, lint 0 fouten.

Niet getest: de stresstest op de VPS en via Cloudflare; de hardwarecontrolelijst (§ 6 van
`docs/STRESSTEST.md`) met de echte toestellen.

## Resultaten Docker-installatie

Uitgevoerd op 2026-12-21 op een lokale Linux-machine (Docker 29, Compose 5). Nginx Proxy Manager
is nagebootst met een nginx-container (eigen certificaat, dezelfde proxy-headers als NPM), in
een eigen Docker-netwerk.

| Test | Resultaat |
|---|---|
| `docker/init-env.sh prod` en `test`: `.env` 600, `backups/` 700, NPM-netwerk en subnet gevonden, geen geheim op het scherm, weigert een bestaande `.env` | OK |
| Image bouwen (PHP 8.5.14, Apache 2.4.72), alle containers gezond; app draait als `www-data`; geen `tests/` of `.env` in het image | OK |
| Eerste start: 41 migraties automatisch; `/api/health` via de proxy (https) `ok`; HSTS gezet (dus `X-Forwarded-Proto` aanvaard); `/.env` en `/composer.json` 403 | OK |
| Playwright `s23-e2e.js` en `s24-e2e.js` tegen `https://pos.test.local` achter de proxy | **OK** (alle stappen) |
| Cron-container: taken lopen elke minuut (back-up in de app afgemaakt) | OK |
| Nachtelijke dump: bij de start (na het uur), `now`, bewaartermijn (bestand van 20 dagen oud verwijderd), naam per project | OK |
| `docker/restore.sh`: veiligheidsdump, gewijzigde naam teruggezet, app gezond | OK |
| `docker/update.sh` met een git-remote: dump, pull, nieuwe build, gezond, nieuwe tekst zichtbaar, volume `storage` behouden | OK |
| Productie en test naast elkaar: eigen containers, volumes, netwerknaam (`horecapos-test-app`) | OK |
| `copy-prod-to-test.sh`: KOPIEER gevraagd, productie alleen gelezen, test vervangen, betaalsleutels gewist en uit (0 actief), tijdelijke dump verwijderd | OK |
| Testomgeving: oranje rand en label, "TEST ·" in de titel, niet in productie; mail naar een adres buiten `MAIL_ALLOWLIST` alleen in `mail.log` met "[TESTOMGEVING, niet verstuurd]", binnen de lijst echt verstuurd | OK |
| Een dump op het live-schema (26 migraties) teruggezet: de app voerde de 15 latere migraties uit; schema (1020 kolommen) gelijk aan een verse installatie | OK |
| Wachtwoord resetten met `reset-password.php` in de container en de SQL via de db-container | OK |
| `TrustedProxiesTest` (4) en `AllowlistMailerTest` (2) | OK |

Gevonden bij de generale repetitie op de VPS (2026-12-21): een export uit **phpMyAdmin 5.2.3**
(one.com) bevat de 116 benoemde CHECK-regels niet, alleen de 6 automatische JSON-controles.
Daardoor faalde de migratie van Sprint 23 (`DROP CONSTRAINT chk_pos_cash_movements_type`). Lokaal
nagebootst met phpMyAdmin 5.2.3. Opgelost: `docker/restore.sh` vergelijkt na de import met een
verse opbouw op dezelfde versie (`scripts/schema-check.php`) en voegt de ontbrekende regels toe.
Getest:
- export op versie 41: 126 regels terug, schema gelijk;
- export op versie 39 met gegevens: 116 regels terug, daarna de 2 migraties, app gezond, schema
  gelijk aan een verse installatie.

Gevonden en opgelost tijdens het testen:
- het mariadb-image maakte voor de back-upcontainer telkens een leeg volume aan (nu `tmpfs`);
- de waarschuwing van Apache over `ServerName`.

**Niet getest**:
- een echte VPS;
- de echte Nginx Proxy Manager met Let's Encrypt (nagebootst met nginx);
- SMTP naar een echte mailserver (driver `log`);
- rclone naar een externe bestemming;
- `ufw` samen met Docker;
- een server met weinig geheugen.

De build had in deze testomgeving een extra CA-certificaat nodig voor Composer (proxy van de
testomgeving). Dat staat niet in het Dockerfile en is op een gewone server niet nodig.

## Resultaten Sprint 25 (kiosk)

Uitgevoerd op 2026-12-23, lokaal (PHP 8.3, MariaDB). Niet in Docker en niet op een Raspberry Pi.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **347 tests, 19 883 controles: OK** (daarna kwam de test voor de kioskbon in `EscPosTest` erbij; die apart: 6 tests OK) |
| `KioskTest` (7): technische medewerker (niet in Team, geen PIN, niet beheerbaar); kaart alleen kioskproducten, nooit alcohol; eerst betaald, dan keuken en ticket (meeneemprijs, btw C, geen lade, verkoper = kiosk); dubbele aanvraag; geweigerde betaling stuurt niets; cron werkt af als de kiosk wegvalt; gesloten, maximum, annuleren; aanrekening per kiosk en verwijderen; afgeleide UUID's | OK |
| `UpgradePathTest`: 42 migraties; bestaande producten niet op de kiosk; geen technische gebruikers | OK |
| `TenantIsolationTest`: kioskfoto van een andere organisatie niet bereikbaar | OK |
| Playwright `s25-e2e.js` (lokaal, 540 × 960 staand): alcohol + kiosk geweigerd; foto via het formulier; "Bevat alcohol" schakelt "Op de kiosk" uit; koppelen stuurt naar `/kiosk`; meenemen; kaart zonder alcohol; foto; verplichte keuze; prijs in het venster; mandje € 16,50; tijdens het betalen niets in de keuken; oefenterminal → nummer; bestelling en ticket € 16,50; gesloten kiosk | **OK** |
| `EscPosTest`: klantenbon met nummer bovenaan, MEENEMEN / TER PLAATSE, geen lade | OK |
| `scripts/lint.php` | OK |
| `bash -n scripts/kiosk-pi-setup.sh` | OK (shellcheck niet beschikbaar) |

Niet uitgevoerd:
- de Raspberry Pi, het aanraakscherm en `kiosk-pi-setup.sh` op echte hardware;
- een echte betaalterminal (alleen de oefenterminal);
- de klantenbon op een echte printer; dat de afdrukopdracht na het afwerken aangemaakt wordt, staat in geen test;
- de stresstest met kiosken.

Gevonden en opgelost:
- het venster met keuzes had geen achtergrond (alleen een grijs vlak);
- een oude foutmelding bleef staan bij het openen van een ander product.

## Resultaten Sprint 24 (jaaroverzicht)

Uitgevoerd op 2026-12-21.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **337 tests, 19 754 controles: OK** |
| PHPUnit volledig, PHP 8.5.14 (Docker, zonder zip-extensie) | **337 tests, 19 754 controles: OK** |
| `Sprint24Test` (2): boekjaar vanaf juli; rubrieken per categorie en kasboekcategorie (ook een uitgaverubriek bij "in" → andere ontvangsten); lidgeld, drankkaart vooraf min verbruikt, afgeboekte waarborgen, evenementkosten, afronding; vorig boekjaar; maanden; wat openstaat op het einde; CSV; xlsx (eigen zip-lezer met CRC, geldige XML, getallen); rechten (kelner geweigerd, manager wel rubrieken maar geen boekjaar); andere organisatie ziet niets en kan niets wijzigen | OK |
| `UpgradePathTest`: 41 migraties, boekjaar en rubrieken aanwezig | OK |
| xlsx geopend met openpyxl (strikte modus, zonder waarschuwingen): bladnamen uniek en zonder verboden tekens, bedragen als getal `#,##0.00`, kop vet, "=SOM(1)" als tekst (geen formule) | OK |
| Playwright `s24-e2e.js` (lokaal en in Docker): kop met boekjaar, minimumschema, afgeboekte waarborg als andere ontvangst, verkoop per categorie, boekjaar naar juli (keuzelijst 2026-2027), Dranken naar Subsidies, Excel en CSV gedownload, afdrukweergave zonder menu en knoppen, PDF (3 bladzijden, nagekeken), gsm zonder horizontale scroll | **OK** |

Gevonden en opgelost:
- de afdruk was leeg (de kasticketregel van `app.css` verborg alles);
- een melding stond mee op de afdruk;
- de getallenkolommen en de sublijnen stonden scheef;
- `styles.xml` miste de standaardstijl "Normal" (Excel kan daarover klagen).

**Niet getest**:
- het xlsx-bestand in Microsoft Excel en LibreOffice;
- de PDF in Safari en Firefox;
- een jaar met veel gegevens: de snelheid van het jaaroverzicht is niet gemeten. De queries
  lezen de dagtabel niet maar de tickets van het jaar.

### Update in één keer (Sprint 9 + Live → 24)

| Controle | Resultaat |
|---|---|
| Import `24-migraties-10-tot-24.sql` op het **lege** live-schema (26 migraties) | OK, 41 migraties |
| Schema na de update vs. verse installatie (kolommen, sleutels, CHECK's: 1 750 regels) | **identiek** |
| Gegevens behouden (`UpgradePathTest`, testgegevens in het live-schema) | OK |
| Import `24-migraties-21b-tot-24.sql` op een leeg schema van Sprint 21B (39 migraties; one.com staat daarop, gecontroleerd 2026-12-21) | OK, 41 migraties, schema **identiek** |
| Hetzelfde bestand een tweede keer | stopt bij de eerste stap met een fout, niets dubbel |

**Niet getest**: de import op een kopie met een jaar gegevens (36 500 tickets), zoals bij 19–21B.
Het script dat die gegevens maakte, bestaat niet meer in deze omgeving.

## Resultaten Sprint 23 (waarborgen en leeggoed)

Uitgevoerd op 2026-12-21.

| Test | Resultaat |
|---|---|
| `Sprint23Test` (5): waarborgartikel (geen bon naar de bar, btw-label D, niet op het QR-menu) en koppeling (ongeldige koppelingen 422), kassacatalogus; verkoop met waarborgregel; teruggave cash (ladebeweging, verwachte kas) en naar het saldo van een lid; tweede poging met dezelfde uuid boekt niets; geen waarborgartikel = geweigerd; X-rapport met waarborgen apart; afboeken (niet meer dan er uitstaat); offline teruggave één keer geboekt, ander bedrag = markering; QR-bestelling krijgt de waarborg automatisch; leeggoed bij leveranciers | OK |
| `TenantIsolationTest` met leveranciers en waarborgen | OK |
| Playwright `s23-e2e.js` (lokaal en in Docker): catalogusformulier, waarborgregel volgt het aantal, versturen en afrekenen (€ 7,00), leeggoed terug cash en naar een lid, te weinig in de lade geweigerd, X-rapport, overzicht in Beheer, leverancier en leeggoed, te veel teruggeven geweigerd zonder tweede beweging, afboeken, 390 px zonder horizontale scroll, zonder internet: geen keuze "lid", bewaard en na internet één keer doorgestuurd met offline-nummer | **OK** |

Opmerking: "nog uit" kan negatief worden als er meer teruggebracht wordt dan er via HorecaPOS
uitgegeven werd (bv. bekers van een vorig evenement). Dat is zo gelaten: het toont wat er
gebeurde.

**Niet getest**:
- de QR-bestelpagina met een waarborg in een browser (wel via de API in `Sprint23Test`);
- het kasticket met waarborgregels op een echte printer.

## Resultaten Sprint 21B (kassa zonder internet, deel 2)

Uitgevoerd op 2026-12-10.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **324 tests, 19 517 controles: OK** |
| PHPUnit volledig, PHP 8.5.12 (Docker) | **324 tests, 19 517 controles: OK** |
| `Sprint21BTest` (3): offline-gegevens alleen voor bediening op een kassatoestel (niet manager, eigenaar of keukenscherm), 24 uur of tot de einddatum, geen PIN of PIN-hash in de antwoorden, kenmerk per toestel en anders na een nieuwe PIN; doorsturen met `offline_login`: audit per medewerker (niet opnieuw bij een tweede poging), manager offline = markering `permission`; kop `X-Offline-Pending` opgeslagen (rommel genegeerd), X-rapport toont het toestel, Z geweigerd (409) tot bevestigd, toestel 5 min stil = waarschuwing, na 6 uur niet meer | OK |
| `UpgradePathTest`: Sprint 20 → 21A → 21B (39 migraties, toestellen zonder wachtrij) | OK |
| Playwright e2e `s21b-e2e.js` (Chromium, netwerk uitgezet): toestel bewaart alleen voor Tom (bediening) een afgeleide, niet de PIN en niets voor manager Mia; zonder internet "Roep af: Tafel 1" met Keuken 1 × Steak en Bar 2 × Pils; vergrendelen: Tom mag, Mia en Lies (nooit hier aangemeld) grijs met uitleg; foute PIN geweigerd; Tom aangemeld, bestelt en rekent af; internet terug: kassa vergrendelt en vraagt opnieuw aan te melden, server kent "3 te versturen"; tablet: X-rapport waarschuwt, Z vraagt bevestiging (geweigerd = geen Z); Tom meldt aan: alles doorgestuurd, bestellingen en ticket op de juiste naam, audit, keukenbon, server kent Tom, waarschuwing weg, journaal intact | **OK** |
| Playwright e2e 21A (aangepast: sluit het nieuwe "Roep af"-venster), Sprint 18 en Sprint 17 (regressie) | **OK** (Sprint 18 faalde één keer op een keuzelijst die nog niet geladen was; de herhaling liep volledig door) |
| PBKDF2 met 100 000 rondes in Chromium (pc) | 25 ms |

Gevonden en opgelost tijdens het testen: na het doorsturen bleef de waarschuwing op het
X-rapport staan (de melding werd niet leeggemaakt).

### Update in één keer (Sprint 9 + Live → 21B)

| Controle | Resultaat |
|---|---|
| Import `21b-migraties-10-tot-21b.sql` op de kopie van het live-schema (36 500 tickets) | OK, 3,4 s, 39 migraties |
| Schema na de update vs. verse installatie | **identiek** |
| Bestaande gegevens | **ongewijzigd**, behalve `POS_role_permissions` +2 (zoals in Sprint 19) |
| Browser (`s19-live-e2e.js`) na de update | **OK** |

**Niet getest**: een echte tablet, iPad of gsm (Safari/iOS kan opslag wissen, WebCrypto-snelheid op
een goedkope tablet); `/kassa-sw` en de kop `X-Offline-Pending` door Apache bij one.com; een
toestel met het scherm uit tijdens de dienst (geeft bij het Z-rapport de waarschuwing "niet
verbonden"; bedoeld, maar niet in de praktijk bekeken); de keukenprinter na het doorsturen.

## Resultaten Sprint 21A (kassa zonder internet)

Uitgevoerd op 2026-12-10.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **321 tests, 19 462 controles: OK** |
| PHPUnit volledig, PHP 8.5.12 (Docker) | **321 tests, 19 462 controles: OK** |
| `Sprint21Test` (9): offline verkoop geboekt met echt tijdstip, opnieuw doorsturen onschadelijk; oude bestelling als geserveerd, prijs gewijzigd en geen lade open gemarkeerd (niet geweigerd); tafel intussen bezet → extra rekening en de volgende ronde volgt; dag al afgesloten → volgende dag, dubbel betaald bewaard en gemarkeerd; onboekbaar → geweigerd en bewaard; klok vooruit en limieten; online regel-`uuid` behouden en dubbel geweigerd; Beheer: lijst, samenvatting, Nagekeken (recht, 409, audit); doorsturen alleen met personeelssessie op een kassatoestel | OK |
| `TenantIsolationTest`: organisatie B kan een offline-melding van A niet lezen of nagekeken zetten | OK |
| `UpgradePathTest`: Sprint 20 → 21A (38 migraties, offlinekolommen leeg) | OK |
| Playwright e2e `s21-e2e.js` (Chromium, netwerk uitgezet in de browser): service worker actief; oranje balk; offline bestellen, cash (T1-0001, € 30,65) en kaart (T1-0002); herladen zonder internet (kassa opent, 5 te versturen); tweede toestel neemt tafel 3 online; doorsturen: 2 tickets met voorlopig nummer en tijdstip, cash in de lade, tafel 3 = rekening A + B met markering, geen dubbele regels, verse bestellingen naar de keuken, journaal intact; Beheer → Offline verkopen: 1 na te kijken, nagekeken met notitie, geen horizontale scroll | **OK** |
| Playwright e2e Sprint 18 en Sprint 17 (regressie) | **OK** |

### Update in één keer (Sprint 9 + Live → 21A)

Zelfde kopie van het live-schema als in Sprint 19 en 20 (26 migraties, 36 500 tickets).

| Controle | Resultaat |
|---|---|
| Import `21a-migraties-10-tot-21a.sql` | OK, 1,8 s, 38 migraties |
| Schema na de update vs. verse installatie | **identiek** |
| Bestaande gegevens | **ongewijzigd**, behalve `POS_role_permissions` +2 (zoals in Sprint 19) |
| Browser (`s19-live-e2e.js`) na de update | **OK** (36 500 tickets, netto gelijk, Dagafsluiting, Abonnement gratis, printers, nieuwe PIN van 6) |

Gevonden en opgelost tijdens het testen: de isolatietest kende de nieuwe route
`/api/v1/offline-issues/{id}/resolve` nog niet; toegevoegd met een melding van organisatie A.

**Niet getest**: een echte tablet, iPad of gsm zonder wifi (alleen Chromium met het netwerk
uitgezet; Safari/iOS bewaart service workers en IndexedDB anders en kan ze na weken zonder gebruik
wissen); `/kassa-sw` op Apache bij one.com; twee toestellen die echt tegelijk offline dezelfde tafel
afrekenen (wel nagebootst in `Sprint21Test`); een lange storing (uren, honderden verkopen); de
keukenprinter na het doorsturen (alleen de keukenbon in de databank).

## Resultaten Sprint 20 (back-up, bewaking, handleiding)

Uitgevoerd op 2026-12-10.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **312 tests, 19 354 controles: OK** |
| PHPUnit volledig, PHP 8.5.12 (Docker) | **312 tests, 19 354 controles: OK** |
| `Sprint20Test` (12): back-up in stappen → tabellen kapot → terugzetten → identiek (aantal + `CHECKSUM TABLE`, lastige tekst, > 1 000 rijen over meerdere stappen); geldige gzip; slot tegen gelijktijdige stappen; wanneer automatisch (nacht, na Z, > 30 u, niet binnen het uur na een mislukte); opruimen 7 + 4 weken; vervalste bestandsnaam geweigerd; platform: zonder aanmelding/CSRF geweigerd, audit, downloadheaders, bestand blijft na download; bewaking: alle taken in het overzicht, fouten zonder boodschap, route genormaliseerd, ErrorHandler meldt, e-mail één keer (en opnieuw bij nieuwe fouten), geen ontvangers = niets als verstuurd gemarkeerd | OK |
| `LegalTextTest`: afbeeldingen alleen met `imageBase` en uit de eigen map (geen `..`, `https://`, `.svg`, hoofdletters, `/img`, attribuutinjectie); alt ge-escaped; ★ en Å heel | OK |
| `SiteTest`: 16 hulpartikels; elke afbeelding waar een artikel naar verwijst bestaat (56); de drie handleidingen tonen figuren, geen ruwe `![` | OK |
| `UpgradePathTest`: Sprint 19 → 20 (37 migraties, nieuwe tabellen leeg) | OK |
| Playwright e2e `s20-platform.js`: platform → Bewaking → **Nu back-up maken** → klaar → **Downloaden** (geldige `.sql.gz` met tabellen en gegevens); bewaking toont back-up en taken; geen horizontale scroll op 390 px; alle 56 afbeeldingen van de handleidingen laden | **OK** (op een kleine database is de back-up in één stap klaar; "tabel X van Y" kwam daarom niet in beeld, wel in de test met een jaar gegevens via de service) |
| Playwright e2e Sprint 18 en Sprint 17 (regressie) | **OK** |
| Schermafdrukken (`tools/handleiding/schermafdrukken.js`) in een verse demovereniging: kassa (tablet), bediening (gsm), Beheer | Geen JS-fouten; alle 56 afdrukken bekeken |
| PDF (`tools/handleiding/pdf.js`) | 37 bladzijden, 3,5 MB, alle afbeeldingen ingebed, bekeken |

### Update in één keer (Sprint 9 + Live → 20) en back-up met een jaar gegevens

Zelfde kopie van het live-schema als in Sprint 19 (26 migraties, 36 500 tickets).

| Controle | Resultaat |
|---|---|
| Import `20-migraties-10-tot-20.sql` | OK, 1,4 s, 37 migraties |
| Schema na de update vs. verse installatie | **identiek** |
| Bestaande gegevens | **ongewijzigd**, behalve `POS_role_permissions` +2 (zoals bedoeld) |
| Browser (`s19-live-e2e.js`) na de update | **OK** (36 500 tickets, netto gelijk, Abonnement gratis, printers, nieuwe PIN van 6) |
| Automatische back-up na de update | startte vanzelf tijdens de browsertest en liep mee met de aanvragen; `scripts/cron.php` maakte hem af: 805 464 rijen, 18,5 MB |
| Back-up met de hand (service) | 20 stappen, traagste 0,63 s, samen 5,6 s, piekgeheugen 27 MB, 18,3 MB gzip |
| Terugzetten in een lege database (`gunzip -c | mysql`, 10 s) | schema en gegevens van alle 84 tabellen **identiek**; `POS_backups` leeg zoals bedoeld |

Gevonden en opgelost tijdens het testen:
- Bewaking toonde op een verse installatie een lege takenlijst (taken die nog nooit liepen
  stonden er niet in): nu alle taken, met "nog niet".
- Hulpartikels: `\R` zonder `u`-vlag splitste regels op byte 0x85 en verminkte ★ en Å.
- PDF: afbeeldingen laadden niet buiten de eigen oorsprong (CORP); nu ingebed.
- Tijdens het bouwen werd `app/Core/Http/FileResponse.php` per ongeluk overschreven (3 tests
  faalden); teruggezet uit git. De back-updownload gebruikt de bestaande klasse met
  `deleteAfter = false` en een test controleert dat het bestand blijft bestaan.

**Niet getest**: one.com zelf (phpMyAdmin-import van een back-up, upload- en tijdslimiet, Apache),
de echte databank van Café De Hoek, e-mail via SMTP van one.com, een echte Epson-printer
(`docs/EPSON-TESTLIJST.md`), de bewakingsmail in een echte mailbox (alleen de mailwachtrij in
tests).

## Resultaten Sprint 19 (Beheer v2, dagtabel, update in één keer)

Uitgevoerd op 2026-12-10.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3 | **297 tests, 19 105 controles: OK** |
| PHPUnit volledig, PHP 8.5 (Docker) | **297 tests, 19 105 controles: OK** |
| `Sprint19Test`: zijbalk en `admin.css`; per tabblad precies één knop en één paneel (20); groepen; geen `style=`, inline script of `on…`; platform en aanmelden in de nieuwe stijl; kassa laadt `admin.css` niet | OK |
| `AnalyticsApiTest`: dagtabel na Z (waarden, productrijen, gelijk aan `compute`), rapporten lezen de tabel (gewijzigde rij → ander rapport), `catchUp` vult bij, dashboard (vandaag, vorige week, 7 dagen), 401 zonder aanmelding, 403 voor een andere organisatie | OK |
| `UpgradePathTest`: Sprint 18 → 19 (36 migraties) | OK |
| Playwright e2e Sprint 18 (`s18-e2e.js`) en Sprint 17 (`s17-e2e.js`) in de nieuwe Beheer | **OK** (scripts aangepast: naam in `.person`, rol "Bediening" voor een PIN van 4 cijfers sinds Sprint 18) |
| Schermafdrukken (1440×900 en gsm, licht en donker) met een jaar gegevens: Start, Personeel, Catalogus, Rapporten, Dagafsluiting, Toestellen, Abonnement, Instellingen, Account, platform, aanmelden | Bekeken, geen JS-fouten |

Gevonden en opgelost tijdens het testen:
- Het eerste vullen van een jaar dagtabel in één keer (2,7 s) hield de PHP-testserver bezig:
  nu per 31 dagen (traagste stuk 234 ms) en de rest via de taak.
- Rapporten → "Alle vestigingen" kon de tabel twee keer tonen (twee aanvragen kort na elkaar).

### Dagtabel: snelheid (een jaar gegevens, in het proces, service-aanroep)

| Rapport | Met dagtabel | Resultaat |
|---|---:|---|
| Overzicht 1 maand | 2 ms | zelfde als zonder tabel |
| Producten 1 maand | 6 ms | zelfde |
| Overzicht 12 maanden | 3 ms | zelfde |
| Producten 12 maanden | 47 ms | zelfde |
| Dashboard (Start) | 2 ms | |

Ter vergelijking, Sprint 18 (via de API, andere meting): producten 12 maanden 608 ms. De tabel
vullen: 12 stukken van 31 dagen, traagste 234 ms, samen 2,7 s, verspreid over de taak.

### Update in één keer (Sprint 9 + Live → 19)

Kopie van het live-schema (kits 01 t/m Sprint 9, 26 migraties) met de gegevens van de
prestatietest (36 500 tickets, 109 477 bestelregels, 365 Z, 9 medewerkers) plus 2 printers.

| Controle | Resultaat |
|---|---|
| Import `20-migraties-10-tot-19.sql` | OK, 1,4 s, 36 migraties |
| Schema na de update vs. verse installatie (mysqldump zonder gegevens) | **identiek** |
| Bestaande gegevens (aantal + controlesom per tabel over alle oude kolommen) | **ongewijzigd**, behalve `POS_role_permissions` +2 (`members.register` voor eigenaar en manager, zoals bedoeld) |
| Abonnement Café De Hoek: `complimentary` 1, QR gratis; functies drankkaart/leden 0, evenementen/voorraad 1; printers `bridge` | OK |
| Dagtabel na de update leeg; taak vult 365 dagen; elke dag gelijk aan de berekening; rapporten 1 en 12 maanden en per dag identiek | OK |
| Browser (`s19-live-e2e.js`): Beheer, Start, rapport 12 maanden = 36 500 tickets (= databank), netto € 1 013 151,00 (= som vóór de update), Dagafsluiting, Abonnement gratis, printers; kassa: manager met oude PIN van 4 cijfers → nieuwe van 6 → aangemeld | **OK** |
| Terugzetten: import halverwege gestopt (31) → alle tabellen weg → back-up (zonder DROP TABLE, zoals phpMyAdmin) → 26 migraties, gegevens identiek → opnieuw volledige import → 36 | OK |

Niet getest: one.com zelf (phpMyAdmin, upload- en tijdslimiet, Apache), de echte databank van
Café De Hoek, `mail()` van one.com. De back-up van dit testjaar was 135 MB; daarom raadt het
draaiboek gzip aan.

## Resultaten Sprint 18 (snelheid en verharding)

Uitgevoerd op 2026-12-03.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **293 tests, 18 953 controles: OK** |
| PHPUnit volledig, PHP 8.5.12 (Docker) | **293 tests, 18 953 controles: OK** |
| `Sprint18Test` (11): PIN-blokkade oplopend 5 min → 30 min → 4 uur, e-mail vanaf de 3e, opheffen; PIN van 6 cijfers voor eigenaar/manager (409 `pin_change_required`, nieuwe PIN bij aanmelden, Beheer weigert kortere); back-office-blokkade per e-mail + IP (vreemde sluit eigenaar niet buiten) en 50/uur; veelgebruikte wachtwoorden; 413 zonder lezen en limiet volgens `post_max_size`; `/pos/status` met ETag/304; keukenscherm slaat gesloten bestellingen over; `journalPayloads` = losse versie, dagboekcontrole < 15 queries en vervalsing gevonden; dagmelding en regel op Start; ANALYZE 's nachts; CSV-formules geneutraliseerd | OK |
| `QrOrderingTest`: 10 per uur per tafel + IP, 60 per uur per IP | OK |
| `UpgradePathTest`: Sprint 17 → 18 (35 migraties, indexen aanwezig) | OK |
| Playwright e2e (`s18-e2e.js`), PHP-server: Beheer laadt één bundel; manager 4 cijfers geweigerd; `Password1234!` geweigerd; kassa: manager met oude PIN kiest nieuwe van 6 (twee keer); kassa vraagt `/pos/status` in plaats van drie aanvragen; verborgen scherm 11 s geen aanvragen, bij terugkeer meteen bijgewerkt; kelner geblokkeerd na 5 foute PIN's, "Blokkade opheffen" in Beheer, kan weer aanmelden; Start toont de blokkade | **OK** ("alles in orde") |
| Dezelfde e2e achter **Apache 2.4 + mod_php** met `public/.htaccess` (`AllowOverride All`) | **OK** |
| Apache: gzip, `Cache-Control: public, max-age=31536000, immutable`, CSP op statische bestanden; 13 MB → 413 door `LimitRequestBody` | OK |
| Apache met beperkte `AllowOverride`: `FileInfo Indexes AuthConfig Options` werkt (ook `LimitRequestBody`); minder dan dat gaf al vóór Sprint 18 een 500 (`DirectoryIndex`, `Require`, `Options`) | OK, geen nieuw risico |

Gevonden en opgelost tijdens het testen:
- Apache (mod_php) zette status **419** om in **500**: de automatische nieuwe poging bij een verlopen
  beveiligingstoken gebeurde niet. Nu met eigen statusregel; de schermen kijken ook naar de foutcode.
- Een aanvraag tussen `post_max_size` (bv. 8 MB) en 12 MB kwam leeg aan; nu een 413.
- Tijdens de metingen koos MariaDB voor een paar queries een slecht plan (vertrekken bij de
  gebruikers of bij de categorieën en dan alles lezen). Die queries hebben nu een vaste index of
  volgorde: favorieten, productrapport (tot 3 maanden), ticketlijst, "Bediend", personeelsrapport,
  telling van tafeldelen (keukenscherm en bon). Resultaten per query vergeleken: identiek.

### Snelheid voor en na (een jaar testdata)

Zelfde meting als de audit (`docs/audit/2026-12-prestaties.md`): 365 dagen × 100 tickets
(36 500 tickets, 109 465 ticketregels), PHP 8.3 en MariaDB lokaal, mediaan van 5 aanvragen, in het
proces (zonder netwerk en zonder Apache). "q" = aantal queries.

| Verzoek | Vóór Sprint 18 | Na Sprint 18 |
|---|---:|---:|
| Kassa: toestel (GET /device) | 4 ms (4 q) | 4,2 ms (4 q) |
| Kassa: catalogus | 8,9 ms (19 q) | 9,4 ms (19 q) |
| Kassa: zaalplan/tafels | 7 ms (8 q) | 6,1 ms (8 q) |
| Kassa: favorieten | 186,3 ms (4 q) | 25,3 ms (4 q) |
| Kassa: kassalade | 4,5 ms (4 q) | 3,1 ms (4 q) |
| Kassa: X-rapport | 122,9 ms (17 q) | 6 ms (17 q) |
| Kassa: tickets vandaag | 5,3 ms (4 q) | 3,5 ms (4 q) |
| Kassa: leden zoeken | 5,1 ms (5 q) | 4,2 ms (5 q) |
| Kassa: bestelling plaatsen | 22,3 ms (54 q) | 21,9 ms (54 q) |
| Keukenscherm (GET /kds) | 255,4 ms (6 q) | 6,1 ms (6 q) |
| Beheer: wie ben ik (/auth/me) | 3,1 ms (7 q) | 5,2 ms (7 q) |
| Beheer: catalogus (admin) | 5,3 ms (17 q) | 10,9 ms (17 q) |
| Rapport overview: 1 dag | 8,2 ms (9 q) | 9,3 ms (9 q) |
| Rapport overview: 1 maand | 100,5 ms (9 q) | 54 ms (9 q) |
| Rapport overview: 12 maanden | 537,9 ms (9 q) | 442,3 ms (9 q) |
| Rapport products: 1 dag | 9,8 ms (4 q) | 6,9 ms (4 q) |
| Rapport products: 1 maand | 412,5 ms (4 q) | 48,6 ms (4 q) |
| Rapport products: 12 maanden | 503,2 ms (4 q) | 608,5 ms (4 q) |
| Rapport time: 1 dag | 3,9 ms (5 q) | 4,6 ms (5 q) |
| Rapport time: 1 maand | 14,6 ms (5 q) | 16,8 ms (5 q) |
| Rapport time: 12 maanden | 138,3 ms (5 q) | 131,6 ms (5 q) |
| Rapport staff: 1 dag | 9,7 ms (6 q) | 5,7 ms (6 q) |
| Rapport staff: 1 maand | 50,3 ms (6 q) | 16 ms (6 q) |
| Rapport staff: 12 maanden | 248,1 ms (6 q) | 126,9 ms (6 q) |
| Rapport payments: 1 dag | 5,3 ms (6 q) | 5 ms (6 q) |
| Rapport payments: 1 maand | 14,5 ms (6 q) | 16,2 ms (6 q) |
| Rapport payments: 12 maanden | 175,9 ms (6 q) | 169,8 ms (6 q) |
| Rapport vat: 1 dag | 5,6 ms (4 q) | 4,9 ms (4 q) |
| Rapport vat: 1 maand | 17,4 ms (4 q) | 16,5 ms (4 q) |
| Rapport vat: 12 maanden | 163,2 ms (4 q) | 147,6 ms (4 q) |
| Rapport alle vestigingen: 12 maanden | 462,9 ms (10 q) | 327,6 ms (10 q) |
| Dagboek: 1 maand | 46,5 ms (9 q) | 70 ms (9 q) |
| Dagboek: 12 maanden | 468,9 ms (9 q) | 548,1 ms (9 q) |
| Detail-CSV: 1 maand | 110,5 ms (6 q) | 145,9 ms (6 q) |
| Activiteit: 1 dag | 9,1 ms (8 q) | 7,8 ms (8 q) |
| Activiteit: 1 maand | 18,5 ms (8 q) | 17,7 ms (8 q) |
| Bediend: 1 maand | 67,1 ms (6 q) | 19,6 ms (6 q) |
| Aanwezigheid: 1 maand | 80,2 ms (9 q) | 123,2 ms (9 q) |
| Z-rapporten (lijst) | 9,8 ms (4 q) | 7 ms (4 q) |
| Z-rapport (één) | 4,4 ms (4 q) | 3,1 ms (4 q) |
| Tickets (lijst beheer) | 6,7 ms (4 q) | 7,4 ms (4 q) |
| Ticket (één) | 4,5 ms (12 q) | 5 ms (12 q) |
| Audit-log | 5,4 ms (4 q) | 9,5 ms (4 q) |
| Archief-ZIP: 1 maand | 3351,6 ms (12453 q) | 1090,9 ms (82 q) |
| Leden (lijst) | 5,2 ms (5 q) | 6 ms (5 q) |
| Ledenrapport | 262,8 ms (20 q) | 259,8 ms (20 q) |
| Voorraad | 191,5 ms (7 q) | 7,7 ms (7 q) |
| Vestigingen | 5,5 ms (17 q) | 8,4 ms (17 q) |
| Abonnement | 3,7 ms (11 q) | 6,9 ms (11 q) |

Lezing:
- **Doelen gehaald**: keukenscherm (255 → 6 ms), favorieten (186 → 25 ms), X-rapport (123 → 6 ms),
  voorraad (192 → 8 ms), "Bediend" (67 → 20 ms).
- **Archief-ZIP** van 1 maand: 12 453 → 82 queries en 3,4 → 1,1 s. Het doel was < 500 ms en < 50
  queries: **niet helemaal gehaald**. De resterende tijd zit in het opbouwen van de ZIP zelf.
- **Ledenrapport** blijft ± 260 ms: de omzet per lid vraagt een extra kolom of index (niet in deze
  sprint).
- **Iets trager** in deze meting, zonder codewijziging aan die verzoeken: dagboek, detail-CSV,
  aanwezigheid, productrapport over 12 maanden. Bij herhaalde metingen schommelden die tussen
  ± 470 en 790 ms (dagboek 12 maanden), ook met de code van vóór Sprint 18 op dezelfde databank.
  Wij zien dit als meetspreiding, niet als achteruitgang.
- **Afrekenen** is niet gemeten: de meting loopt na het Z-rapport van de laatste dag (409
  `day_closed`); ook de audit had er geen geldige waarde voor. De query van afrekenen zelf is getest
  met `EXPLAIN` (altijd de juiste index).

Niet getest (kan hier niet):
- `public/.htaccess` op **one.com** zelf (mod_deflate, `LimitRequestBody`, `AllowOverride`): alleen op
  een lokale Apache. Zie het stappenplan voor wat te doen bij een 500.
- **Echte e-mails** (blokkade, dagmelding) via one.com: alleen via het e-maillogboek.
- Snelheid op **one.com** en onder echte belasting; de cijfers hierboven zijn lokaal.
- Keukenscherm en kassa op een echte tablet in slaapstand (verborgen scherm alleen nagebootst in
  de browser).

## Resultaten Sprint 17 (meerdere vestigingen)

Uitgevoerd op 2026-12-02.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **281 tests, 18 837 controles: OK** |
| PHPUnit volledig, PHP 8.5.12 (Docker) | **281 tests, 18 837 controles: OK** |
| `LocationsTest` (2): niet tijdens de proef; nieuwe prijs bevestigen (fout bedrag geweigerd); Mollie-abonnement € 20 → € 30 → (QR) € 40 → (QR in 2 vestigingen) € 50; e-mail en audit; factuur met een regel per onderdeel; sluiten (naam, laatste vestiging niet), heropenen; maximum; gratis vereniging zonder prijsmail; sluiten geweigerd met open bestelling en open kassalade; rapport "alle vestigingen"; na sluiten toestel ingetrokken en kassa weg, alleen lezen (rapport ja, toestel/QR nee); verwijderen zonder historiek; manager mag niet; rollen per vestiging; andere vereniging | OK |
| `UpgradePathTest`: Sprint 16 → 17, bestaande organisaties houden één actieve vestiging en € 10 toeslag | OK |
| `TenantIsolationTest`: ook `/api/v1/organization/locations/{id}/…` | OK |
| `QrOrderingTest`: factuur met module nu als factuurregels | OK |
| Playwright e2e (`s17-e2e.js`): abonnement via nep-Mollie, vestiging toevoegen met bevestiging (Mollie € 30, e-mail), opbouw in Abonnement, toestel in de nieuwe vestiging, rollen per vestiging, rapport "Alle vestigingen", sluiten (Mollie € 20, toestel ingetrokken), platformbeheer toeslag € 12,50 | **OK** ("Alles in orde") |

Niet getest: echte Mollie (alleen nep-Mollie); een kassa die echt in twee vestigingen tegelijk
verkoopt op productie.

## Resultaten Sprint 16 (hardware en printen zonder pc)

Uitgevoerd op 2026-12-02.

| Test | Resultaat |
|---|---|
| PHPUnit volledig, PHP 8.3.6 | **279 tests, 18 761 controles: OK** |
| PHPUnit volledig, PHP 8.5.12 (Docker) | **279 tests, 18 761 controles: OK** |
| `DirectPrintTest` (2): nagebootste Epson haalt bonnen op (ePOS-Print-XML met hex), fout → opnieuw met wachttijd, gelukt; andere printer kan niet bevestigen; XXE genegeerd; nieuwe sleutel; terug naar bridge; raden geblokkeerd; andere vereniging | OK |
| `HardwareTest` (3): catalogus + foto (SVG/`javascript:` geweigerd), publieke pagina NL/FR, advies op maat, aanvraag (honeypot, 429, e-mail, wissen na een jaar); kopen → Mollie → factuur met regels → verzonden/geleverd; annuleren met terugbetaling en creditnota; huren do–ma, bezet/vrij, reservering vervalt, borg en schade, huurprinter klaargezet en weer uit, herinnering | OK |
| `TenantIsolationTest`: ook de nieuwe routes (`/api/v1/hardware/orders/{id}`, `/rentals/{id}`, printersleutel) | OK |
| Upgrade: alle kit-SQL na elkaar op een lege databank (zonder `04c`) | zie de kit (`00-LEES-MIJ-UPDATE.md`) |
| Playwright e2e (`s16-e2e.js`): website (keuzehulp, aanvraag, FR, geen cookies), platform (pakketten, voorraad via de schermen), Beheer → Hardware (advies, kopen en huren via nep-Mollie), printer zonder pc met nagebootste Epson, platform: meegegeven → terug → afsluiten (borg − schade) | **OK** (alle controles, "Alles in orde") |
| `scripts/pi-setup.sh` in een Debian-container (php:8.5-cli): gebruiker, map, dienstbestand, twee keer na elkaar | OK; **stap 1 (apt-get install) niet getest**: de pakketbron van Debian is vanuit deze omgeving geblokkeerd |

Niet getest (kan hier niet):
- **Een echte Epson TM-m30III** met Server Direct Print (de uitbater test zelf). Het berichtformaat
  volgt de documentatie van Epson; getest is alleen met een nagebootste printer.
- Een echte Raspberry Pi; echte Mollie-betalingen en -terugbetalingen (alleen nep-Mollie).

## Resultaten Sprint 15, deel B (startpagina en demo)

**PHPUnit**: 274 tests, 18 559 controles, geslaagd op PHP 8.3.6 én PHP 8.5.12. Nieuw of uitgebreid:
- `DemoTest`: demo aanmaken via platformbeheer (twee keer = één demo), geen gebruikers, "Scan mij"
  op de startpagina pas met een demo, menu zonder open kassa, bestelling meteen bevestigd en na
  20 s klaar, grens per toestel, geen echte bestellingen, dagelijkse opruiming raakt alleen de demo.
- `SiteTest`: alleen een eigen script en geen externe bronnen, taal per pagina (nl-BE, fr-BE, en),
  hreflang, getuigenis alleen uit de instellingen, feestmodus (en geen vreemde waarden).

**Browser** (Playwright): desktop, gsm (iPhone 13), donker thema in het Engels, Frans met
kerstaccent: lettertype geladen, geen horizontale overloop, mini-demo rekent mee; "Scan mij" van de
startpagina naar de demotafel, bestellen, "bevestigd" en na ± 20 s "klaar", geen cookies.

**Niet getest**: op de echte server, een echte gsm die de QR-code op een scherm scant, de Franse
en Engelse teksten door een moedertaalspreker.

## Resultaten Sprint 15, deel A (QR zonder tafel)

**PHPUnit**: 273 tests, 18 525 controles, geslaagd op PHP 8.3.6. Nieuw: `QrPointTest` (2 tests):
punt aanmaken (dubbele naam geweigerd), code alleen versleuteld, voornaam verplicht, grens per
toestel (een tweede toestel mag wel), toogbestelling met de naam, bestelnummer en "klaar" voor de
gast, punt alleen tijdens een evenement, uitzetten, nieuwe code, andere vereniging heeft geen
toegang. `TenantIsolationTest` en `UpgradePathTest` (32 migraties) uitgebreid.

**Browsertest** (Beheer, kassa op iPad, gast op iPhone), 8 controles geslaagd: punt aanmaken,
affiche, gast geeft voornaam, kassa ziet "Feesttent · Jan" en aanvaardt, toogbestelling met de
naam, bestelnummer en "Klaar om af te halen" bij de gast.

**Niet getest**: op de echte server, met echte gsm's die scannen.

## Resultaten Sprint 14 (bestellen via QR, tafels splitsen)

**PHPUnit**: 271 tests, 18 484 controles, geslaagd op PHP 8.3.6 én PHP 8.5.12. Nieuw:
- `TableSplitTest` (3 tests):
  - splitsen met regels en een naam, opnieuw dezelfde vraag (niets dubbel), regels terugzetten;
  - een deel dat al bestaat (409), deel E (422), tafel met 2 stoelen;
  - afrekenen per deel ("5" zodra er één rekening over is), afgerekende regels verhuizen niet;
  - verplaatsen naar een vrije tafel (deel A), samenvoegen, max. 4 delen;
  - naam niet in het logboek, na 30 dagen gewist; tafelnaam tot 40 tekens.
- `QrOrderingTest` (4 tests):
  - kaartjes en codes (alleen versleuteld bewaard), menu zonder drankkaart, niet-aangevinkte
    producten of verplichte keuzes, geen cookies voor de gast;
  - gesloten zonder open kassa, grenzen (30 s per tafel, 20 stuks, maximumbedrag);
  - aanvaarden (regels op de tafel, naar de bar), "klaar" voor de gast, weigeren met reden,
    status van een andere tafel niet zichtbaar, gesplitste tafel (kiezen), vervallen na 30 min;
  - zonder bevestiging aanvaardt de kassa zelf;
  - nieuwe code, tafel uit, raden geblokkeerd, andere vereniging kan niets;
  - module: proef, abonnement zonder module (niet beschikbaar), nemen (Mollie € 30), factuur
    met twee regels, opzeggen (tot einde periode, Mollie € 20), gratis.
- `TenantIsolationTest` dekt de nieuwe routes; `UpgradePathTest` tot 31 migraties.

**Browsertest** (Playwright: Beheer op desktop, kassa op iPad, gast op iPhone 13), 25 controles
geslaagd: QR aanzetten, 4 kaartjes (ook als PDF), gast bestelt (mandje, opmerking, geen cookies),
kassa krijgt de melding en aanvaardt, gast ziet "bevestigd" en de rekening, naam "Jan", splitsen
naar "1B · Els", zaalplan met 2 rekeningen en kiezen, geen horizontale overloop op de gsm.

De browsertest vond een fout: het venster met de QR-bestellingen overschreef het keuzevenster
van de kassa, waarna Naam en Splitsen niet meer openden. Verbeterd.

**Niet getest**:
- op de echte server (one.com) en met echte gsm's die de QR-code scannen (de camera opent de
  link; hier werd de link rechtstreeks geopend);
- met een echte Mollie-account (alleen met de nagebootste Mollie);
- de keukenbon op een echte printer met "5B · Jan" (alleen de opmaak in code);
- het keukenscherm (KDS) met deel en naam in de browser (alleen via de API).

## Resultaten Sprint 13 (Beheer opruimen)

**PHPUnit**: 264 tests, 18 312 controles, geslaagd op PHP 8.3.6 én PHP 8.5.12. Nieuw:
- `FeaturesTest` (3 tests):
  - alleen de eigenaar zet functies aan of uit;
  - audit-log;
  - drankkaart en ledenbeheer uit: drankkaart- en lidgeld-producten verdwijnen uit de catalogus
    van de kassa, betalen met vakjes geweigerd (422), leden zoeken, een lid op een bestelling en
    de ledenlijst geweigerd (409 `feature_off`);
  - evenementen uit: geen evenementprijs meer; voorraad uit: geen voorraadbewegingen en geen
    waarschuwingen;
  - weer aan: de gegevens (lid, evenement, waarde van een vakje) zijn er nog.
  - Niet apart getest: lidgeld afrekenen met ledenbeheer uit (de server weigert het, maar het
    product staat dan ook niet meer op de kassa).
- `RemoveTest` (3 tests):
  - personeel: zonder geschiedenis gewist, met geschiedenis verborgen en uitgeschakeld;
  - niet jezelf en niet de laatste eigenaar; terughalen;
  - toestellen: ongebruikt gewist, gebruikt ingetrokken en verborgen;
  - catalogus: product, categorie, keuzegroep en productiezone gewist of verborgen;
  - "Toon verwijderd" geeft `archived_at` mee.
- `UpgradePathTest` uitgebreid tot 30 migraties; `TenantIsolationTest` dekt de nieuwe routes.

**Browsertest** (Playwright, desktop en gsm-breedte), 21 controles geslaagd:
- de zeven hoofdtabbladen en hun onderdelen, de hulp-link per onderdeel, en Mijn account via de
  naam bovenaan;
- btw en naam op het ticket bewaren in Instellingen;
- functies uitzetten: Voorraad verdwijnt uit Verkoop, Leden uit Vereniging; na het bewaren
  blijft Instellingen open; terug aanzetten;
- personeel wissen, verbergen en terughalen; toestel en product wissen;
- geen horizontale overloop op gsm-breedte.

De browsertest vond een fout die PHPUnit miste: de personeelslijst gaf `archived_at` niet mee,
waardoor de knop **Terughalen** ontbrak. Verbeterd, en `RemoveTest` controleert het nu.

**Niet getest**:
- op de echte server (one.com);
- de kassa in de browser met drankkaart en ledenbeheer uit (alleen via PHPUnit op de API);
- de oudere browsertests (Sprint 9–12) zijn niet opnieuw gedraaid: ze klikken nog op de oude
  tabbladen;
- de migratie op een kopie van de echte database (wel op een database die de weg van de vorige
  kits volgde, zie de kit).

## Resultaten Sprint 12b (eerste platformbeheerder zonder PHP)

**PHPUnit** (`PlatformSetupTest`, 4 tests), geslaagd:
- dicht zonder token of met een te kort token;
- éénmalig: een tweede poging geeft 404, ook met het token nog in `.env`;
- het wachtwoord staat alleen als hash in de database;
- platformlog;
- aanmelden vraagt eerst de tweestapsverificatie;
- na 5 foute tokens 429 per IP-adres, en elke poging gelogd;
- dicht als er al een platformbeheerder is.

**Browsertest** (gsm), geslaagd:
- een fout token geeft een melding;
- daarna aanmaken;
- `/platform` toont de QR-code voor de tweestapsverificatie;
- `/platform/setup` antwoordt daarna 404.

**Niet getest**: op de echte server (one.com) via https.

**Op de echte server (24/11/2026, gemeld door de uitbater)**: de testmail lukte niet via
`mail()`. Na de nieuwe foutmelding is overgeschakeld naar SMTP, en **de testmail via SMTP
werkt**. Daarmee is de SMTP-driver op one.com bevestigd. Of de mail ook in de inbox komt (en niet
in de spam), heeft de uitbater zelf gezien; dat is hier niet nagegaan.

## Resultaten Sprint 12 (ledenbeheer)

**PHPUnit**: 252 tests, 18 187 controles, geslaagd op PHP 8.3.6 én PHP 8.5 (zonder
afkeuringsmeldingen). Nieuw: `MemberApiTest`:
- **Beheer**:
  - lidnummers en dubbels, zoeken op naam of nummer, filters;
  - uitschrijven en anonimiseren;
  - alleen met `club.manage`.
- **CSV-import**:
  - voorbeeld met fouten, waarna niets wordt ingelezen;
  - BOM, komma of puntkomma, datum 31/08/2027;
  - bijwerken op lidnummer;
  - export.
- **Kassa**:
  - korte weergave "Jan P.";
  - zoeken met de kaartcode (hash), een valse code, en een nieuwe kaart die de oude ongeldig maakt;
  - ledenprijs alleen voor een geldig lid;
  - "lid kiezen verplicht";
  - lid aanmaken alleen met `members.register`;
  - lidnummer op het ticket.
- **Lidgeld**:
  - zonder lid geweigerd;
  - 11/11/2026 → 31/08/2027, nog eens → 31/08/2028;
  - terugbetalen draait terug;
  - vroeg hernieuwen;
  - schrikkeljaar (29/02).
- **Digitale drankkaart**:
  - opladen, betalen en terugbetalen, in beide richtingen;
  - te weinig saldo → geen ticket en niets afgeschreven;
  - correctie met reden, geen negatief saldo;
  - anonimiseren met saldo geweigerd;
  - logboek.
- **Bewaartermijn en rapport**:
  - anonimiseren na 2 jaar, via de periodieke taak;
  - rapport met alleen totalen.

Verder aangepast:
- `TenantIsolationTest` overloopt ook de ledenroutes; de leden van A lekken niet.
- `OrganizationDataTest` dekt de nieuwe tabellen bij export en verwijderen.
- `UpgradePathTest` gaat door tot migratie 29; `members.register` hebben alleen eigenaar en
  manager.

**End-to-end in Chromium** (lokaal, `php -S`; Beheer op pc, kassa op een iPad liggend), geslaagd:
- **Beheer**:
  - digitale drankkaart aanzetten;
  - nieuw lid;
  - CSV-import met voorbeeld (2 leden);
  - twee lidkaarten met QR, ook als PDF.
- **Kassa**:
  - lid kiezen;
  - drankkaart van € 20 → saldo 20;
  - 2 pils aan ledenprijs met het saldo betaald → saldo 16;
  - nieuw lid aan de kassa en lidgeld → lid tot 31/08/2027;
  - lidnummer op het betaalscherm.
- **Rapport** (saldo, lidgeld, ledenprijs) en **saldo-logboek**.

**Gevonden en opgelost tijdens het testen:**
- de kassa stuurde "van het saldo" niet mee: de betaling werd als papieren drankkaart geboekt en
  het saldo bleef staan (de API-test zag dat niet; de browsertest wel);
- het betaalscherm toonde "Drankkaart" in plaats van "Saldo lid";
- de lidkaart vermeldde de vereniging niet;
- een nieuwe bestelling met "lid" terwijl de ledenprijzen uit stonden, gaf een fout in plaats
  van (zoals vroeger) gewoon de gewone prijs.

**Niet getest:**
- **scannen met de camera** (BarcodeDetector): in deze omgeving is er geen camera. Op iPhone en
  iPad kan de browser het niet; daar blijft zoeken op naam of nummer, of een USB-scanner;
- een echte **USB-scanner** (die gedraagt zich als een toetsenbord; nagebootst door de code in te
  typen in de API-test);
- **afdrukken van lidkaarten** op papier: alleen de PDF van Chromium.

## Resultaten Sprint 11 (marktintroductie)

**PHPUnit**: 246 tests, 18 033 controles, geslaagd op PHP 8.3.6 én PHP 8.5 (Docker
`php:8.5-cli`, zonder afkeuringsmeldingen). Nieuw:
- `InvoiceApiTest`:
  - geen facturen zonder verkopersgegevens;
  - één factuur per betaling (webhook twee keer = één factuur);
  - nummering 2026-0001, 0002, en 2027-0001 in het nieuwe jaar;
  - momentopname van de klant;
  - btw-plichtig: 1653 + 347 = 2000;
  - alleen eigen facturen en alleen voor de eigenaar;
  - creditnota (één per factuur, niet van een creditnota), CSV per kwartaal;
  - facturen blijven na het verwijderen van de organisatie.
- `SiteTest`:
  - startpagina standaard `noindex`, prijs uit de configuratie, *Gratis proberen* alleen als
    aanmelden open staat;
  - `robots.txt`;
  - hulpartikels, en elk artikel waarnaar *? Hulp* in Beheer verwijst, bestaat;
  - onderhoudsmodus.
- `PlatformApiTest`: controlelijst voor de lancering (zet niets aan, back-up vervalt na 7 dagen).
- `BillingApiTest`: webhooks van lopende abonnementen naar een nieuw adres.
- `AccountApiTest`: welkomstmail.
- `TenantIsolationTest` dekt nu ook de factuurroutes.
- `UpgradePathTest` gaat door tot migratie 28.

**End-to-end in Chromium** (lokaal, `php -S`, nep-Mollie-server, facturen aan), geslaagd:
- startpagina op pc en gsm (drie afbeeldingen, geen overloop);
- hulp: 10 artikels, zoeken, artikel op de gsm;
- aanmelden met welkomstmail;
- *? Hulp* volgt het tabblad;
- facturatiegegevens bewaren, abonnement betalen, factuur 2026-0001 in de lijst en per e-mail,
  *Volgende betaling*;
- de factuur bekijken, de afdrukweergave zonder balk, en PDF bewaren (56 kB);
- platformbeheer:
  - de controlelijst (onderneming ✔, juridisch ✘, Mollie live ✘);
  - testmail ✔;
  - de factuur in het kwartaal;
  - creditnota (kwartaaltotaal € 0,00);
  - CSV.

**Gevonden en opgelost tijdens het testen:**
- de afdrukregel van de kassabon verborg ook de factuur (lege PDF);
- zoeken in de hulp vond "print-bridge" niet (koppeltekens weggefilterd), en de samenvatting
  nam alleen de eerste regel;
- het ondernemingsnummer stond in twee vormen op de factuur (nu overal 0123.456.789);
- de merknaam bovenaan de publieke pagina's stond als blauwe link;
- de onderhoudsmodus uit het draaiboek bestond nog niet (nu gebouwd en getest).

**Niet getest:**
- of de factuur **juridisch volledig** is voor jouw situatie: de verplichte vermeldingen, de
  btw-regeling en de tekst van de vrijstelling, en eventueel RPR/rechtbank bij een
  vennootschap. Laat dit nakijken door je boekhouder;
- **Peppol** (niet gebouwd);
- de **verhuis zelf** (alleen het draaiboek);
- **Mollie PATCH** op een echt abonnement (alleen tegen de nagebootste Mollie, volgens de SDK
  4.6.0);
- **afdrukken** in Safari en Firefox (alleen de PDF van Chromium).

## Resultaten Sprint 10 (HorecaPOS als dienst)

**PHPUnit**: 236 tests, 17 914 controles, geslaagd op PHP 8.3.6 én PHP 8.5 (Docker `php:8.5-cli`).
Nieuw in deze sprint:
- `MollieTerminalApiTest`: koppelen, betalen, annuleren, terugbetalen, webhook (nep-Mollie).
- `AccountApiTest`: wachtwoord vergeten (geen lek of een account bestaat, eenmalig, 1 uur,
  limieten), e-mailwachtrij met nieuwe poging, zelf aanmelden (dicht, valstrik, bevestiging,
  voorbeeldcatalogus, proef 15 dagen).
- `BillingApiTest`: proef → eerste betaling → maandabonnement, webhook twee keer = één keer,
  vervaldag/respijt/alleen lezen (HTTP 402), opzeggen met 90 dagen, gratis betaalt nooit.
- `PlatformApiTest`: verplichte tweestapsverificatie, gescheiden van Beheer, 30 min, acties,
  meekijken alleen met toestemming, verwijderen pas na opzegging en bewaartermijn.
- `OrganizationDataTest`: alle tabellen met `organization_id` gedekt, export zonder geheimen en
  zonder andere vereniging, nulstelling (export < 24 u, naam, wachtwoord; niet btw-plichtig).
- `TenantIsolationTest`: B probeert **elke route** met de id's van A (± 230 aanvragen): geen
  naam van A in een antwoord, geen 2xx op een GET met een id van A, geen enkele rij van A
  gewijzigd. Vond één onvolkomenheid (afdelingen van een vreemd toestel: 200 met lege lijst,
  nu 404; er lekte niets).
- `TaskRunnerTest`: taken alleen als ze aan de beurt zijn, slot, herinneringen één keer,
  opruimen; `LegalTextTest`: veilige weergave van de juridische teksten.

**End-to-end in Chromium** (lokaal, `php -S`, nep-Mollie-server, `MAIL_DRIVER=log`), geslaagd:
juridische pagina's op de gsm; zelf aanmelden op de gsm met bevestigingslink (eenmalig);
tweestapsverificatie voor de nieuwe eigenaar; abonnement starten → (nep-)Mollie-checkout →
terug → *Actief*, maandabonnement van € 20,00; toegang voor ondersteuning geven en intrekken;
export downloaden en controleren; platformbeheer met QR-code, overzicht (Café De Hoek gratis),
meekijken; wachtwoord vergeten (oude sessie afgemeld); alleen lezen met banner en 402.

**Gevonden en opgelost tijdens het testen:**
- na de terugkeer van Mollie sprong Beheer naar het tabblad Start in plaats van Abonnement;
- `MAIL_DRIVER=log` schreef niets weg (nu `storage/logs/mail.log` lokaal; in productie alleen
  aan wie en het onderwerp);
- verstuurde e-mails bewaarden hun tekst met eenmalige link (nu gewist na verzending);
- de audit-log maskeert het veld `key`; de herinneringen gebruiken nu `ref`;
- PHP 8.5 keurt `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` af (nu de juiste constante per versie);
- de vinkjes op `/aanmelden` stonden op de gsm los van hun tekst.

**Niet getest:**
- de **echte Mollie-API**: docs.mollie.com en api.mollie.com zijn hier niet bereikbaar. De
  aanroepen volgen de officiële SDK `@mollie/api-client` 4.6.0 (paden, velden, idempotentie);
  een proef met je eigen testsleutel blijft nodig (abonnement en terminal);
- een **echte Mollie-terminal**;
- **webhooks van Mollie** naar de server (alleen nagebootst; ze vereisen een publiek bereikbare
  https-URL). Zonder webhook werkt de status toch bij via het opvragen bij het openen van het
  scherm;
- **e-mail verzenden** via `mail()` op one.com en via SMTP (alleen de logdriver en een nep-mailer);
- de **periodieke taken** na het antwoord (`fastcgi_finish_request`) op one.com;
- de juridische teksten zijn **niet juridisch nagekeken**.

## Resultaten Sprint 9 (functies voor verenigingen)

**213 tests**, alle geslaagd op PHP 8.3.6 en PHP 8.5.12 (Docker), met MariaDB 10.11.

**Integratie** (`ClubApiTest`):
- drankkaart:
  - de drankkaart zelf kan niet met vakjes betaald worden;
  - het bedrag moet precies de regels met vakjes zijn (anders 422, met het aantal vakjes);
  - geen fooi op een drankkaart;
  - vakjes + cash op één ticket;
  - vakjes teruggeven, en dat geweigerd voor een cashticket;
  - Z-rapport: omzet zonder voorverkoop, de voorverkoop apart, vakjes in de betaalwijzen;
  - rapport en dagboek: geen dubbele omzet, vakjes geen ontvangst, CSV-kolommen;
  - journaal intact;
  - drankkaart uit in de vestiging → 422;
- evenementen:
  - een product "alleen tijdens evenementen" is daarbuiten niet te koop (422);
  - ongeldige data → 422;
  - prijslijst en activeren (nieuwe catalogusversie), en de kassacatalogus toont het evenement en
    de prijzen;
  - prijsbron `event` op de regel;
  - categorie die niet bij de beweging past → 422;
  - uitgave uit de lade telt als kost, plus een factuur;
  - rapport (omzet, kosten, resultaat), CSV;
  - na het stoppen niet meer te koop;
  - een evenement met tickets kan niet weg (409);
  - de manager mag, een kelner niet;
- ledenprijzen:
  - uit → gewone prijs en 409 op de knop;
  - aan → ledenprijs alleen waar die bestaat;
  - uitzetten geldt alleen voor nieuwe regels;
  - de evenementprijs gaat voor;
- vrijwilligers:
  - alleen met `users.manage`;
  - een te eenvoudige PIN wordt geweigerd;
  - geldig tot 05:00 na vandaag;
  - zichtbaar op de tegels, kan bestellen;
  - aanwezigheden;
  - na het wisseluur: sessie weg, geen tegel, aanmelden 401, status "expired";
  - verlengen in beheer;
  - een datum in het verleden of een einddatum op het eigen account → 422;
- kasboek:
  - standaardcategorieën en een eigen categorie (dubbele naam → 422);
  - per lade: beginbedrag, verkoop, in, uit, verwacht, geteld en verschil;
  - per categorie;
  - CSV;
  - ongeldige maand → 422;
- upgradepad: van de live-sprint naar Sprint 9, met alleen `club.manage` erbij, de
  standaardcategorieën, en bestaande producten zonder vakjes of ledenprijs.

**End-to-end** (Chromium, beheer op laptop en gsm, kassa als iPhone 13):
1. Drankkaart (vakje € 1,00) en ledenprijzen aangezet in Vereniging. Het catalogusformulier
   toont de vakjes (2) en de ledenprijs (1,50).
2. Evenement "Quiz-avond":
   - spaghetti op de lijst en pils aan € 2,50;
   - actief gezet; de kassa toont 🎉 Quiz-avond.
3. Uitgave uit de lade (€ 12,50, Aankopen), met de melding "telt als kost van Quiz-avond".
4. 2 pils + spaghetti:
   - de knop "Lid" is zichtbaar;
   - "Drankkaart · 4 vakjes" betaalt € 5,00, en de rest (€ 12,00) wordt cash betaald.
5. Een drankkaart van € 20 cash verkocht; die kan niet met vakjes betaald worden.
6. Vrijwilliger Jens toegevoegd via het menu en aangemeld.
7. Evenementrapport:
   - omzet € 17,00;
   - kosten € 42,50 (lade + factuur);
   - resultaat −€ 25,50;
   - voorverkoop € 20,00.
8. Kasboek en aanwezigheden; Personeel toont Jens "actief tot …".
9. Vereniging op de gsm zonder horizontaal scrollen; geen JavaScript-fouten.

**Niet getest:**
- de update op je echte database (getest op een database die de tests opbouwen);
- de printbon met vakjes op een echte printer (alleen de ESC/POS-tekst);
- evenementen met meerdere vestigingen tegelijk (er is één vestiging).

## Resultaten live-sprint (verenigingen, startcontrole, nulstelling)

**208 tests**, alle geslaagd op PHP 8.3.6 en PHP 8.5.12 (Docker), met MariaDB 10.11. De tests van
Sprint 2–8 draaien op een btw-plichtige organisatie en controleren dus nog het oude gedrag.

**Integratie** (`LiveSprintTest`):
- instellingen:
  - alleen de eigenaar wijzigt, de penningmeester krijgt 403;
  - ongeldige invoer → 422;
  - de wijziging staat in de audit-log;
  - naar niet btw-plichtig → alle producten op D en een nieuwe catalogusversie;
  - een product met btw A wordt toch D;
  - CSV zonder btw-kolommen wordt geïmporteerd;
  - terug naar btw-plichtig → btw-kolommen weer verplicht;
- niet btw-plichtig:
  - ticket zonder btw, met de eigen naam, "TICKET" en de tekst "Betalingsbewijs";
  - ESC/POS-bon zonder "Btw" en zonder "KASTICKET";
  - Z-rapport, Z-CSV en printbon van het rapport zonder btw;
  - dagboek per hoofdcategorie (een subcategorie telt bij de hoofdcategorie), met als som de
    netto omzet;
  - CSV-koppen;
  - detailexport zonder btw-kolommen;
  - archief met "niet btw-plichtig";
- overschakelen naar btw-plichtig: het oude ticket blijft een betalingsbewijs, een nieuw ticket
  toont btw;
- startcontrole:
  - 12 punten met de juiste kleur (bv. geen toestel = rood, eigenaar zonder PIN = oranje);
  - na een verkoop en een telling worden de punten bijgewerkt;
  - geen wachtwoorden, hashes, sleutels of serverpaden in de uitvoer;
  - de penningmeester mag kijken maar niet wijzigen; een kelner wordt geweigerd;
- nulstelling:
  - weigert zonder datum, met een datum in de toekomst en met tickets na de laatste proefdag;
  - na een weigering is niets gewist;
  - met een geldige datum: de 20 transactietabellen zijn leeg, en instellingen, audit-log en
    regime blijven behouden;
  - daarna ticket 1, Z 1, journaal intact, en de voorraad telt opnieuw;
- upgradepad: van Sprint 1 t/m de live-sprint, met daarin regime `exempt`, producten op D en
  geen nieuwe rechten.

**Op een kopie van de e2e-database van Sprint 8** (met proefgegevens), via de mariadb-client:
- `09-migratie-live.sql`: 25 migraties, de organisatie wordt `exempt`, de producten gaan van A/B/C
  naar D, en de 2 bestaande tickets houden hun btw-weergave (regime leeg);
- nulstelling:
  - zonder datum geweigerd;
  - met de dag vóór het laatste ticket geweigerd;
  - met de juiste dag uitgevoerd: tickets, bestellingen, journaal en bewegingen op 0;
  - producten en gebruikers behouden;
  - één `trial.reset` in de audit-log.

**End-to-end** (Chromium, beheer op laptop en op iPhone 13, kassa als iPhone 13, lege database):
1. Beheer opent op **Start**:
   - rood: catalogus, kassatoestellen, personeel met PIN, https (de testserver draait op http);
   - het regime staat op niet btw-plichtig.
2. Naam op het ticket ingevuld; de voorbeeldtekst klopt.
3. Catalogus zonder kolom Btw en een productformulier zonder btw-velden.
4. Op de kassa rekent Tom € 12,00 cash af. Het ticket toont de naam van de vereniging en
   "Betalingsbewijs — … is niet btw-plichtig", zonder btw, "KASTICKET" of GKS.
5. Rapporten:
   - geen tabblad Btw;
   - dagboek met de kolommen Dranken en Eten;
   - geen GKS-opmerking bij Kassa (X/Z).
6. Start na het inrichten: alleen https blijft rood (zie 1). Op de gsm scrolt de pagina niet
   horizontaal.
7. Geen JavaScript-fouten. De enige 401 is de normale aanmeldcontrole vóór het inloggen.

**Niet getest:**
- de update en de nulstelling op je echte database (alleen op lokale kopieën);
- de import van het nulstellingsscript in phpMyAdmin zelf (getest met de mariadb-client, die net
  als phpMyAdmin stopt bij de eerste fout);
- de belastingstest op pos.omewiet.be (alleen jij kunt die starten; deel B van
  `docs/UPDATE-LIVE.md`);
- de printbon op een echte printer (alleen de ESC/POS-tekst is gecontroleerd).

## Resultaten Sprint 8 (rapporten, export, archief, voorraad, activiteit)

**204 tests**, alle geslaagd op PHP 8.3.6 en PHP 8.5.12 (Docker), met MariaDB 10.11.

**Unit:** CSV (BOM, `;`, decimale komma, aanhalingstekens; formules zoals `=`, `+`, `@` en
`-1+…` worden onschadelijk gemaakt, negatieve bedragen blijven getallen).

**Integratie:**
- rapporten:
  - periode per bedrijfsdag, maximaal 400 dagen;
  - vergelijking met de vorige periode;
  - terugbetalingen tellen negatief;
  - annuleringen;
  - uren en weekdagen in lokale tijd;
  - btw per label;
  - elk rapport ook als CSV;
- dagboek en detailexport: de totalen sluiten aan op de tickets;
- archief-ZIP:
  - alle bestanden aanwezig;
  - SHA-256 per bestand klopt;
  - aantallen kloppen;
  - een aangepaste ticketregel in de database → "Journaalcontrole: BROKEN";
  - een ongeldige periode → 422;
  - download in de audit-log;
  - herinnering voor de vorige maand.
  - De test leest de ZIP zelf (centrale directory + CRC32), zonder de zip-extensie.
- voorraad:
  - aftrekken bij versturen met de factor per variant;
  - terug bij annuleren;
  - levering, telling, correctie (reden verplicht);
  - minimum en melding;
  - een levering die niet positief is of een correctie zonder reden → 422;
  - automatisch uitverkocht (nieuwe catalogusversie) en terug beschikbaar na een telling;
  - kelner zonder `stock.manage` geweigerd;
- activiteit:
  - wie opende, ingaf en afrekende per tafel;
  - filters op medewerker, tafel en soort;
  - "goedgekeurd door" alleen bij een andere persoon;
- rechten: een kelner zonder `reports.view` krijgt geen activiteit te zien;
- upgradepad: database van Sprint 7 → Sprint 8 met het phpMyAdmin-script.

**End-to-end** (Chromium, beheer op laptop, kassa als iPhone 13):
1. Voorraad instellen: Huiswijn in flessen, glas = 0,2 fles, minimum 2, automatisch uitverkocht;
   levering van 3 flessen.
2. Tom en Mia verkopen op de kassa (met een variantkeuze en een annulering).
3. Rapporten: netto € 50,10, 2 tickets, 1 annulering; de grafieken per uur en weekdag.
4. CSV van het dagboek gedownload.
5. Archief-ZIP (19 845 bytes): `unzip -t` zonder fouten, `CONTROLE.txt` "Journaalcontrole: OK".
6. Activiteit: wie bediende welke tafel, filter op Tom, tijdlijn van tafel 2.
7. Voorraad na de verkoop: 1,6 fles.
8. Melding "onder het minimum" in Beheer en op de kassa.
9. Geen JavaScript-fouten.

**Niet getest:**
- pro-formatickets in de rapporten (de code sluit ze uit, maar geen aparte test);
- grote hoeveelheden gegevens op de one.com-hosting (de duur van een jaararchief of een rapport
  over 13 maanden; lokaal een kleine dataset);
- openen van de CSV-bestanden in een echte Excel (alleen het formaat is gecontroleerd);
- de update op een kopie van de echte productiedatabase (getest op een Sprint 7-database die
  door de tests is opgebouwd).

## Resultaten Sprint 7 (betaalterminal SumUp)

**197 tests**, alle geslaagd op PHP 8.3.6 en PHP 8.5.12 (Docker), met MariaDB 10.11.

**Integratie** (nagebootste SumUp met de paden en velden van de officiële SDK):
- aanbieder en geheimen:
  - API-sleutel versleuteld, nooit teruggegeven, niet in de audit-log;
  - koppelcode genormaliseerd;
  - verbinding testen;
  - foute sleutel → duidelijke fout;
- betaling:
  - bedrag + fooi naar de terminal, met affiliate en `foreign_transaction_id`;
  - idempotent op uuid;
  - een tweede betaling op een bezette terminal → 409;
- ticket:
  - pas na "betaald";
  - fooi moet kloppen;
  - één terminalbetaling nooit aan twee tickets;
  - alleen bij kaart;
- annuleren, terminal offline, SumUp onbereikbaar, kaart geweigerd: telkens een duidelijke reden;
- lopende betaling na 4 min gestopt, na 10 min verlopen, en daarna toch "betaald" via de
  webhook → betaald zonder ticket → afgehandeld in beheer (eenmalig, met audit);
- webhook:
  - geheim in `return_url`;
  - verkeerd geheim genegeerd;
  - inhoud niet vertrouwd (SumUp zegt nog "pending" → niets gewijzigd);
- terugbetalen op de kaart:
  - SumUp weigert → geen creditticket;
  - lukt → creditticket, bedrag naar SumUp;
  - cashticket kan niet via de terminal;
- oefenterminal: lukt na 4 s, ,13 geweigerd, niets naar SumUp;
- rechten: keukenscherm en niet-aangemelde kassa geweigerd, ongeldige invoer 422;
- kassa herladen tijdens het wachten → de betaling wordt toch gevonden;
- upgradepad: database van Sprint 5 → Sprint 7, met alleen `terminals.manage` erbij.

**End-to-end** (Chromium, beheer op laptop, kassa als iPhone 13, nep-SumUp-server die na 3 s
betaald meldt):
1. SumUp instellen, verbinding testen, Solo koppelen, aan "Gsm Mia" hangen, status (online,
   batterij); de API-sleutel staat nergens in de pagina.
2. Betaling met 10 % fooi (€ 7,80 + € 0,78 = € 8,58 op de terminal) → "Betaald".
3. Geweigerd ("Kaart geweigerd door de bank") → Opnieuw → betaald.
4. Annuleren tijdens het wachten → "Geannuleerd op de terminal. Er is niets betaald."
5. Kassa herladen tijdens het wachten:
   - melding "betaald maar nog niet afgerekend";
   - bij afrekenen "Betaalde kaartbetaling gebruiken" → ticket;
   - melding verdwijnt.
6. Terugbetalen "Kaart, via de terminal" → creditticket; bij SumUp één terugbetaling van € 7,80.
7. Geen JavaScript-fouten.

**Niet getest:**
- echte SumUp-API en echte Solo: geen toegang vanuit deze omgeving en geen testsleutel (stap 7
  van `docs/UPDATE-SPRINT-7.md`);
- de echte webhook van SumUp;
- uitgaande HTTPS vanaf one.com.

## Resultaten Sprint UI (bediening gsm en tablet)

**188 tests**, alle geslaagd op PHP 8.3.6 en PHP 8.5.12 (Docker), met MariaDB 10.11.

**Nieuw (integratie):**
- vloer-API: `outstanding_cents` na een deelbetaling;
- `last_sent_at` in UTC;
- `GET /api/v1/pos/favorites`:
  - leeg zonder verkoop;
  - meest verkocht eerst;
  - geannuleerde regels tellen niet mee;
  - zonder aangemelde medewerker 401.

**Nieuw (feature):**
- `/kassa` en `/kds` hebben een manifest, een apple-touch-icon en een body-klasse;
- geen inline scripts of `style="…"` (de CSP blijft streng);
- het manifest is `standalone`, met een relatieve start-URL, en alle iconen bestaan.

**End-to-end in Chromium (Playwright, geëmuleerde toestellen)**: iPhone 13, iPhone SE, Pixel 7
en iPad liggend, tegen een lokale PHP-server met MariaDB. Per toestel doorlopen:
1. koppelen en aanmelden met PIN;
2. kassalade openen via ☰;
3. bestellen met categorie-tabs, teller op de knop (Pils: 2);
4. gsm: uitschuifpaneel openen, een regel naar links vegen en verwijderen (Kriek weg);
5. versturen;
6. tweede tafel via 🔍 zoeken ("cola");
7. afrekenen:
   - één product uitzetten;
   - gsm: Verder →;
   - Cash, € 20;
   - € 11,10 te betalen, € 8,90 wisselgeld;
8. bevestigingsscherm "Betaald" met wisselgeld € 8,90;
9. de tafel toont daarna alleen de rest (€ 9,50);
10. ticket, ticketlijst en X-rapport via ☰;
11. thema Donker en letters Groot;
12. ★ Vaak verschijnt op de volgende toestellen (na de eerste verkoop);
13. keukenscherm met gekleurde koppen.

**Layoutcontrole op elk scherm, alle geslaagd:**
- geen horizontale overloop;
- geen invoerveld kleiner dan 16 px (iOS-zoom);
- elke zichtbare knop minstens 44 × 44 px.

**Gevonden en opgelost tijdens het testen:**
- oude bestelbalkregel uit Sprint 4b (negatieve marge) liet het bestelscherm opzij schuiven;
- vegen dat op een knop begon, deed niets;
- de klikblokkering na een veegbeweging blokkeerde ook "Verwijder";
- te kleine knoppen (‹, Alles/Niets, 🖨, ⏱);
- de afrekenregel was te vol op de gsm;
- de tafeltegel toonde het totaal in plaats van de rest na een deelbetaling;
- een melding bleef over het volgende scherm hangen.

**Niet getest:**
- echte Safari/WebKit op iPhone/iPad (niet beschikbaar in deze omgeving): een proef op het
  eigen toestel blijft nodig (`docs/UPDATE-SPRINT-UI.md`, stap 5);
- "Zet op beginscherm" en het eigen geheugen van de app op iOS;
- Screen Wake Lock op echte toestellen;
- trillen bij een fout (Android).

## Resultaten Sprint 5 (printen)

186 tests, alle geslaagd op PHP 8.3 met MariaDB 10.11.

**ESC/POS (unit):**
- PC858-codering met € (0xD5) en accenten;
- onbekende tekens worden "?";
- regelbreedte ≤ 32 tekens;
- afbreken met behoud van inspringing;
- bedrag rechts uitgelijnd;
- kasticket: lokale tijd, ladepuls vooraan, doorvoeren zonder snijder en knippen met snijder, KOPIE;
- keukenbon: dubbele grootte, extra's, opmerking, gang;
- annuleringsbon;
- alleen lokale printeradressen toegelaten.

**Integratie:**
- Beheer:
  - adresvalidatie (extern IP of internetnaam → 422);
  - alleen een print-bridge als bridge;
  - modus printer vraagt een printer;
  - testbon en audit;
  - een andere zaak krijgt 403/404.
- Wachtrij en bridge:
  - versturen geeft één bon per afdeling, met de juiste inhoud en het juiste adres;
  - geclaimde jobs komen niet dubbel;
  - dubbele bevestiging is onschadelijk;
  - zonder bevestiging na 30 s volgt een nieuwe poging;
  - na een mislukking volgt eerst een wachttijd;
  - een bevestiging voor een job die niet geclaimd is → 409;
  - de printermelding verschijnt op de kassa;
  - na 2 min gaat de job naar de reserveprinter, en de oorspronkelijke printer blijft bewaard.
- Kassa:
  - cash in manuele modus geeft alleen een ladepuls;
  - afdrukken op verzoek, een kopie met KOPIE en audit;
  - automatisch: ticket en ladepuls in één job;
  - openen zonder verkoop geeft een ladepuls;
  - X-rapport afdrukken;
  - een toestel zonder bonprinter krijgt 409 `no_printer`.
- Annulering geeft een ANNULERING-bon. In de modus scherm komt er geen bon, maar een herdruk
  (KOPIE) kan wel.
- Isolatie:
  - een tablet is geen bridge (403);
  - de bridge van een andere zaak krijgt niets en kan niets bevestigen;
  - eerst claimen, dan bevestigen.
- Na 10 mislukte pogingen staat de job op `failed`; **Opnieuw** zet hem terug.
- Opruimen na 14 dagen.
- Upgradepad Sprint 1 → 5: alleen `printers.manage` komt erbij.

**End-to-end (lokaal):**
- de **echte print-bridge** (opdrachtregel, koppelen met koppelcode);
- twee nepprinters: een TCP 9100-printer en een Epson ePOS-HTTP-printer die het XML-formaat controleert;
- het tabblad Printers in Chromium.

Resultaat:
- printers en routes ingesteld via de UI;
- een internetadres geweigerd;
- de testbon met € kwam uit;
- de barbon kwam via TCP 9100, de keukenbon via ePOS-Print, allebei binnen enkele seconden;
- cash afrekenen in automatische modus gaf een ticket met de ladepuls vooraan;
- **Kopie afdrukken** gaf KOPIE.

Keukenprinter uitgezet:
- de kassa meldt "Keuken TM-P20 reageert niet · 1 bon(nen) wachten";
- de bridge probeert opnieuw met oplopende wachttijd. Eerder probeerde ze 10 keer in dezelfde
  seconde; dat is gevonden en verbeterd.

Geen JavaScript- of CSP-fouten.

**Bij de uitbater (2026-11-22):**
- echte Epson TM-P20 via wifi;
- `print-bridge.php test` met de **rechtstreekse verbinding (`raw`, poort 9100)** werkt;
- de testbon kwam correct uit, ook é en €.

PHP op Windows vroeg eerst een nieuwere Visual C++ Redistributable; die stap staat nu in het stappenplan.

**Nog niet getest:**
- de Windows-taakplanner;
- PHP op Windows.

## Resultaten Sprint 4b (tafels samenvoegen, iOS-layout)

175 tests, alle geslaagd op PHP 8.3 met MariaDB 10.11.

**Samenvoegen (integratie):**
- bediening voegt tafel 3 (deels betaald) bij tafel 2;
- totaal en openstaand bedrag kloppen;
- keukenbonnen verhuizen mee;
- de bron verwijst naar het doel en de tafel is vrij;
- verder bestellen op de oude bestelling geeft 409 `order_merged`;
- twee keer samenvoegen geeft 409;
- alles in één keer afrekenen sluit de bestelling;
- meenemen bij een tafel geeft 409;
- met zichzelf samenvoegen geeft 422;
- toog bij een tafel kan, ook voor een manager;
- zonder aangemelde medewerker geeft het 401.

**Layout:** iPhone 13 en iPad landscape, geëmuleerd in Chromium. Er is hier geen Safari/WebKit
beschikbaar. Op 15 kassaschermen en alle beheertabbladen gecontroleerd:
- geen horizontale overloop;
- geen elementen buiten beeld;
- geen invulvelden kleiner dan 16 px.

Vóór de correctie zoomden select- en invulvelden in (13,6–14,4 px), en liep het ticketzoekveld
op de iPhone 35 px buiten beeld.

**Niet getest:** echte Safari op een iPhone of iPad.

## Resultaten Sprint 4 (afrekenen, kassalade, rapporten, journaal)

173 tests, 16 175 asserties, alle geslaagd op PHP 8.3.6 en 8.5.12 (geen deprecations) met MariaDB 10.11. Nieuw:
- **Rekenwerk** (unit): cash-afronding op 5 cent (alle eindcijfers, negatief), korting % en bedrag
  (half naar boven, nooit meer dan het bedrag), verdeling met grootste rest (500 willekeurige gevallen:
  som exact, geen deel groter dan zijn gewicht), btw per label op ticketniveau, canonieke JSON en hash.
- **Afrekenen** (integratie): cash met afronding en wisselgeld; idempotent (zelfde `ticket_uuid` →
  niets dubbel); bestelling sluit en tafel komt vrij; zonder open lade 409; bediening mag geen lade
  openen; één open lade per toestel; splitsen per product met kaart + fooi en rest kaart + cash;
  te veel kiezen 409; onvolledige betaling 422 zonder verloren ticketnummer; samenvoegen van twee
  tafels; korting: reden verplicht, `approval_required`, eigen goedkeuring geweigerd, manager-PIN
  ok, regels en btw tellen exact op tot het totaal, audit; pro forma genummerd zonder betaling;
  terugbetaling per stuk en de rest, nooit meer dan betaald, cash uit de lade (afgerond);
  annuleren van een (deels) betaalde regel of bestelling geweigerd; lade: storten/opnemen (te veel
  opnemen geweigerd), openen zonder verkoop, sluiten met telling en verschil.
- **X/Z**: X met betaalwijzen netto na terugbetaling en fooien apart; Z geweigerd met open lade of
  open bestelling en voor bediening; Z #1, daarna afrekenen en tweede Z op dezelfde dag geweigerd;
  volgende bedrijfsdag: nummering loopt door, Z #2 bevat alleen het nieuwe; back-office-lijst en CSV.
- **Journaal**: intact na lade + 3 tickets; wijziging van een ticket in de tabel → breuk bij die
  positie ("brontabel"); wijziging in het journaal → "Inhoud gewijzigd"; verwijderde laatste rij → breuk.
  **Gelijktijdigheid**: met twee databaseverbindingen wacht het tweede toestel op de eerste
  (lock wait), daarna sluit de keten lineair aan.
- **Tenant-isolatie**: ander bedrijf ziet geen tickets/rapporten (404/403), kan niet terugbetalen
  en kent de bestelregels niet.
- **Upgradepad** Sprint 1 → 2 → 3 → 4 via phpMyAdmin-scripts: gegevens en eigen rollen blijven,
  nieuwe rechten alleen op standaardrollen, `fiscal_mode = none`.

Controle van de tests (mutaties, telkens teruggezet): zonder brontabelcontrole, zonder
cash-afronding, zonder hoeveelheidscontrole, zonder Z-blokkade of zonder "betaalde regel niet
annuleren" faalt telkens minstens één test.

End-to-end in Chromium (lokaal, `php -S`): MFA in beheer, catalogus op btw D (0 %), lade openen
(manager), bediening bestelt en rekent cash af (€ 20,97 → € 20,95, terug € 29,05), afdrukweergave
toont alleen de bon (48 mm breed op 58 mm-papier), pro forma, twee tafels samengevoegd en gesplitst
met 10 % korting goedgekeurd met manager-PIN, kaart + fooi, rest met een bon, terugbetaling van één
pils, X-rapport, Z geweigerd zolang de lade open is, lade sluiten met telling (verschil € 2,45),
Z-rapport #1, back-office: Z bekijken, journaal intact (8 registraties), CSV-download.
Geen JavaScript- of CSP-fouten.

Niet getest: echte bonprinter (Sprint 5), het printvenster zelf (alleen de afdrukweergave).

## Resultaten Sprint 3 (bestellen, keukenscherm, MFA)

141 tests, 6498 asserties, alle geslaagd op PHP 8.3.6 en 8.5.12 (geen deprecations) met MariaDB 10.11. Nieuw:
- **MFA**: RFC 6238-testvectoren, klokspeling, geen hergebruik (ook op een tweede toestel),
  verplicht instellen, half aangemelde sessie kan niets, verloopt na 5 min, oude sessies vervallen,
  herstelcodes eenmalig en hernieuwbaar, blokkade na 5 fouten, reset door eigenaar (niet door
  manager), offline-resetscript, versleuteld geheim, kassa-PIN zonder MFA.
- **Bestellen**: idempotent versturen (zelfde batch → niets dubbel), prijs-/btw-momentopname
  (prijswijziging achteraf verandert niets), verzending per afdeling en gang, één open
  bestelling per tafel (409 + rollback), toog/meenemen met meeneemprijs en btw C, volgnummers,
  validatie (verplichte/te veel extra's, extra van ander product, aantal, onbekend, uitverkocht),
  rechten (keukenscherm bestelt niet, zonder PIN niets), annuleren met managergoedkeuring
  (foute PIN, eigen goedkeuring geweigerd, audit), annuleren en overzetten, keukenscherm per
  afdeling met 304, PIN voor statuswijziging, geen auto-lock op KDS, "klaar" zichtbaar op de
  tablet, bedrijfsdag rond 05:00 Brusselse tijd, tenant-isolatie.
- **Upgradepad** Sprint 1 → 2 → 3 via phpMyAdmin-scripts: gegevens en eigen rollen blijven.

Controle van de tests: zonder replay-bescherming en zonder min/max-controle van extra's falen
de tests zoals verwacht.

End-to-end in Chromium met echte sessies: MFA instellen in beheer, tafels via het zaalplan-
formulier, tablet bestelt (variantkeuze, verplichte cuisson), keukenscherm ziet de bon binnen
3 s, kok start en meldt klaar met PIN, tablet ziet KLAAR en meldt opgediend, regel geannuleerd
met foute en daarna juiste manager-PIN. Geen JavaScript- of CSP-fouten.

Belastingstest lokaal (Apache, **4 PHP-processen** zoals one.com): 6 gesimuleerde schermen, elke
seconde 3 verzoeken: 1026 verzoeken in 60 s, 0 fouten, mediaan 3 ms, 95% 8 ms. De test op
pos.omewiet.be zelf (D12) volgt met `scripts/loadtest.sh` (zie `docs/UPDATE-SPRINT-3.md`).

## Resultaten Sprint 2 (catalogus)

119 tests, 6280 asserties (waarvan ~6000 in de btw-afrondingscontrole), alle geslaagd op PHP 8.3.6
en 8.5.12 met MariaDB 10.11. Nieuw: btw-berekening (vaste voorbeelden + 2860 combinaties: afwijking
≤ ½ cent), euro-invoer, product met varianten/extra's/allergenen, archiveren van weggelaten
varianten, prijswijziging in audit, validatie (label, prijs, PLU, kleur, diepte categorieën,
min/max extra's), rechten, tenant-isolatie, toestelcatalogus met vestigingsprijs/uitverkocht/
archief en `304 Not Modified`, btw-tarief volgens de Belgische datum (rond middernacht),
uitverkocht vanaf de kassa alleen met recht, CSV-import (BOM, `;` en `,`, fouten met regelnummer,
alles of niets, proefrun schrijft niets), en de **update van een Sprint 1-database** via het
phpMyAdmin-script (gegevens en eigen rollen blijven behouden).

Controle van de tests: zonder organisatiefilter op categorieën faalt de tenant-test (de
database weigert dan via de samengestelde FK: twee lagen).

End-to-end in Chromium: categorie, extra-groep met meerprijs, product met twee varianten en
allergeen, foute prijs gemeld, CSV-controle met fout, import, kassa koppelen, barman zet "Cola"
uitverkocht met PIN, audit-log. Gevonden en opgelost: na een import verdween de bevestiging (staat
nu in de berichtbalk). Geen JavaScript- of CSP-fouten; geen horizontale scroll op 375 px.

## Resultaten setup-pagina (vóór eerste installatie)

97 tests, 401 asserties, alle geslaagd op PHP 8.3.6 en 8.5.12 met MariaDB 10.11. Nieuw: setup
eenmalig (daarna 404), onbeschikbaar zonder of met te kort token, fout token geweigerd en na 5
pogingen geblokkeerd, CSRF en wachtwoordlengte, geen token/wachtwoord in log of audit.
End-to-end in Chromium: fout token → juiste token → zaak aangemaakt → `/setup` 404 → aanmelden
in `/beheer`. Geen JavaScript- of CSP-fouten.

## Resultaten Sprint 1

Lokale container, MariaDB 10.11.14 (productie: 10.11.19):

| Controle | PHP 8.3.6 | PHP 8.5.12 |
|---|---|---|
| `php scripts/lint.php` | 111 bestanden, 0 fouten | 0 fouten |
| PHPUnit met testdatabase | 92 tests, 369 asserties, alle geslaagd | idem, geen deprecations |
| PHPUnit zonder database | 92 tests, 41 overgeslagen (databasetests) | — |

Wat de tests afdekken: login (succes, fout, onbekend, CSRF, blokkering na 5 pogingen, idle
time-out, opgeschorte organisatie), sessie-invalidatie (uitschakelen, wachtwoordwijziging),
privilege-escalatie door een manager, laatste eigenaar, anonimiseren, tenant-isolatie
(gebruikers, rollen, vestigingen, toestellen, PIN), koppelen (eenmalig, vervalt, throttling,
cookie-vlaggen), tegels per toesteltype, PIN (fout, blokkering, auto-lock na 60 s, vergrendelen),
intrekken, geen geheimen in audit-log of logbestanden, alle migraties (prefix `POS_`, InnoDB,
utf8mb4) via CLI én via het phpMyAdmin-script.

Controle van de tests zelf: de sessieversie-controle en de anti-escalatieregel zijn tijdelijk
uitgeschakeld; de tests faalden daarop zoals verwacht (daarna hersteld).

End-to-end in Chromium (Playwright) tegen de ingebouwde PHP-server met echte bestandssessies:
bootstrap-SQL via de MariaDB-client → aanmelden in /beheer → medewerker + PIN → eigen PIN →
toestel aanmaken → koppelen op een tweede "toestel" → tegels → foute en juiste PIN → herladen →
vergrendelen → audit → intrekken → afmelden. Geen CSP-schendingen of JavaScript-fouten; geen
horizontale scroll op 375 px. Gevonden en opgelost: verminkte "é" als het SQL-script met een
latin1-client wordt uitgevoerd (scripts zetten nu zelf `SET NAMES utf8mb4`).

Niet getest: de echte one.com-omgeving (HTTPS-/IP-detectie, procesgrens) en MySQL 8.

## Resultaten Sprint 0

Lokale container met MariaDB 10.11.14 (productie: 10.11.19):

| Controle | PHP 8.3.6 | PHP 8.5.12 (productieversie) |
|---|---|---|
| `php scripts/lint.php` | 0 fouten | 0 fouten |
| PHPUnit 12.5 zonder DB | 41 tests, 8 overgeslagen (integratie) | — |
| PHPUnit 12.5 met lokale testdatabase | 41 tests, alle geslaagd | 41 tests, alle geslaagd, geen deprecations |

Daarnaast: `composer validate --strict` geldig; smoke-tests op de ingebouwde PHP-server en op
Apache 2.4 (beide document-root-opstellingen). Niet getest: de echte one.com-omgeving
(HTTPS-detectie, procesgrens, `.htaccess` op hun Apache) en MySQL 8.
