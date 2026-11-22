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
