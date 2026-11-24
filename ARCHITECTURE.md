# Architectuur — HorecaPOS

Status: Sprint 0 (technische basis). Dit document beschrijft de gekozen architectuur en de
redenen erachter. Wijzigingen aan fundamentele keuzes worden als ADR (Architecture Decision
Record) toegevoegd onder `docs/adr/`.

## 1. Randvoorwaarden

| Randvoorwaarde | Gevolg voor de architectuur |
|---|---|
| Productie op one.com **Beginner** (PHP 8.5, MariaDB 10.11.19, 1 database, geen SSH, geen cron, 4 gelijktijdige PHP-processen) | Geen eigen daemons, geen Node.js-runtime, geen WebSocket-server, geen Redis/queue-workers, geen cron. Alles gebeurt binnen korte HTTP-requests. Zie `DEPLOYMENT.md` voor het volledige hostingprofiel. |
| Beheer database via phpMyAdmin (geen SSH) | Migraties als gewone `.sql`-bestanden; in productie uitgevoerd via phpMyAdmin. |
| Clients: tablets, vaste kassa's, smartphones, keuken-/bardisplays, printers | Eén responsive webfrontend + REST API. Printers via netwerk (ESC/POS) vanaf een lokaal apparaat, niet vanaf de webserver (zie `PRINTERS.md`). |
| Eerst één zaak, later meerdere organisaties (SaaS) | Datamodel krijgt vanaf Sprint 1 een `organization_id` (tenant) en `location_id` op alle functionele tabellen. |
| België: btw, GKS/SCE (geregistreerd kassasysteem), GDPR | Wettelijke eisen zijn ontwerpinput, geen latere toevoeging (zie `COMPLIANCE.md`). |

## 2. Gekozen stijl: modulaire monoliet

Eén PHP-applicatie, één database, één deployment — intern opgesplitst in **modules** met duidelijke
grenzen. Redenen:

- Past op gedeelde hosting (geen orkestratie van meerdere services).
- Transacties over modules heen blijven eenvoudig (bv. bestelling + voorraad + betaling in één DB-transactie).
- Modules kunnen later losgemaakt worden als dat ooit nodig is, zonder nu die complexiteit te betalen.

Bewust **geen** framework (Laravel/Symfony) in Sprint 0: de footprint, de vendor-grootte en
de aannames over CLI/queue/cache passen slecht bij beperkte gedeelde hosting, en de benodigde
kern (router, config, PDO, foutafhandeling) is klein. Deze keuze wordt in Sprint 1 opnieuw
geëvalueerd (ADR) zodra de one.com-limieten bekend zijn. Composer wordt wel gebruikt
(autoloading, PHPUnit), zonder runtime-afhankelijkheden.

## 3. Mappenstructuur

```
app/
  Core/            Kern: Application, Router, Container, Config, Env, ErrorHandler, View,
                   Http/ (Request, Response, JsonResponse, HttpException),
                   Database/ (Database, Migrator, SqlSplitter), Logging/, Session/
  Modules/         Functionele modules; elk met routes.php, controllers, services, repositories
    System/        Startpagina, healthcheck, schermen /beheer, /koppelen, /kassa
    Auth/          Back-office-login, toestel koppelen, PIN-login (Sprint 1)
    Access/        Permissiecatalogus, rollen, Authorizer (Sprint 1)
    Users/         Personeelsbeheer (Sprint 1)
    Devices/       Toestelbeheer (Sprint 1)
    Organization/  Organisatie, vestigingen, bootstrap-SQL (Sprint 1)
    Audit/         Audit-log (Sprint 1)
    Floor/         Zaalplan: zones, tafels, bedrijfsdag, afdelingen per keukenscherm (Sprint 3)
    Orders/        Bestellen: versturen (idempotent), annuleren met goedkeuring, overzetten,
                   tafeloverzicht en keukenscherm met gebeurtenissen-cursor en ETag (Sprint 3);
                   ManagerApproval (PIN-goedkeuring voor annuleren, korting, terugbetalen)
    Payments/      Afrekenen: pro forma, verkoop met splitsen/samenvoegen, korting, betaalwijzen,
                   cash-afronding, terugbetaling; tickets met doorlopende nummering (Sprint 4)
    Cash/          Kassalade per toestel: openen, storten/opnemen, sluiten met telling (Sprint 4)
    Reports/       X/Z-rapporten, CSV-export, journaalcontrole (back-office) (Sprint 4)
    Printing/      Printers, routering, printwachtrij, ESC/POS-opmaak (PC858), print-bridge-API (Sprint 5);
                   de bridge zelf is scripts/print-bridge.php (draait in de zaak, niet op de hosting)
    Fiscal/        Financieel journaal met SHA-256-hashketen; FiscalDevice-interface (GKS 2.0),
                   nu NoFiscalDevice = "geen geldig btw-kasticket" (Sprint 4)
    Catalog/       Catalogus: categorieën, producten, varianten, extra's, allergenen, btw-labels,
                   prijs/uitverkocht per vestiging, CSV-import, toestelcatalogus met ETag (Sprint 2)
  Middleware/      HTTP-middleware (security headers, sessie, CSRF; later auth/rollen)
  Services/        Gedeelde services die niet bij één module horen (health, security)
  Views/           PHP-templates (server-side gerenderde pagina's)
config/            Configuratie (leest uit environmentvariabelen); bevat geen geheimen
database/
  migrations/      Genummerde .sql-migraties (YYYY_MM_DD_NNNNNN_omschrijving.sql)
  seeds/           Testdata/demogegevens (nooit wachtwoorden)
docs/              Aanvullende documentatie en ADR's
public/            ENIGE publieke map: index.php (front controller), .htaccess, assets/
resources/css|js   Bronbestanden frontend; gekopieerd naar public/assets/ (geen Node.js nodig)
storage/logs       Logbestanden (niet publiek)
storage/cache      Cache (niet publiek)
tests/             Unit / Integration / Feature (PHPUnit)
scripts/           CLI-hulpmiddelen: migrate.php, lint.php, publish-assets.php, build-release.sh
```

Afwijking ten opzichte van de opdracht: `app/Core/Http`, `app/Core/Database`, `app/Core/Logging`
en `app/Core/Session` zijn submappen binnen `Core` om de kern overzichtelijk te houden;
`storage/cache` is toegevoegd voor latere file-cache. Verder volgt de structuur de opdracht.

### Opbouw van een functionele module (vanaf Sprint 1)

```
app/Modules/Orders/
  routes.php                Registreert routes (Closure(Router))
  Http/OrderController.php  Vertaalt HTTP <-> use cases; geen SQL
  Application/PlaceOrder.php Use case / applicatieservice; transactiegrenzen
  Domain/Order.php          Domeinlogica en invarianten (bedragen in centen, btw-regels)
  Infrastructure/OrderRepository.php  SQL via PDO prepared statements
```

Regels:
- Modules praten met elkaar via publieke services/interfaces, niet via elkaars tabellen.
- Controllers bevatten geen SQL; repositories bevatten geen HTTP.
- Bedragen altijd als gehele getallen in **eurocent**; nooit floats.

## 4. Verzoekverwerking (datastroom)

```
Client (tablet/kassa/KDS)
   │  HTTPS
   ▼
Apache (.htaccess)  ── statisch bestand? ──► public/assets/*
   │ anders
   ▼
public/index.php ─► Bootstrap (Env, Config, Logger, ErrorHandler, Container, Router, modules)
   ▼
Application::handle(Request)
   ├─ globale middleware (SecurityHeaders, …)
   ├─ Router::match()  → 404 / 405 als HttpException
   ├─ route-middleware (StartSession, Csrf, later Auth/Role)
   └─ Controller → Service → Repository → PDO (MariaDB)
   ▼
Response / JsonResponse  ─►  ErrorHandler zet exceptions om (JSON voor /api, HTML anders)
```

## 5. API-conventies

- Basis-URL: `/api/v1/...` voor functionele endpoints; `/api/health` is onversioneerd.
- JSON in en uit (`Content-Type: application/json; charset=UTF-8`), `Cache-Control: no-store`.
- Succes: `{"data": ...}`. Fout: `{"error": {"code": "snake_case", "message": "...", "reference": "..."}}`.
- Statuscodes: 200/201/204, 400 validatie, 401, 403, 404, 405, 409 conflict, 419 CSRF, 422, 429, 500, 503.
- Idempotentie: state-wijzigende POSTs vanaf kassa's krijgen vanaf Sprint 2 een
  `Idempotency-Key`-header (dubbele bestellingen bij netwerkproblemen voorkomen).
- Tijden in UTC ISO 8601 (`2026-11-11T12:00:00Z`); weergave in `Europe/Brussels`.

## 6. Realtime zonder WebSocket-server

Keukendisplays en tablets moeten nieuwe bestellingen snel zien. Zonder permanente processen:

Geïmplementeerd in Sprint 3: tafeloverzicht elke 5 s en keukenscherm elke 3 s, met `ETag`
op basis van de laatste gebeurtenis (`POS_order_events`) → meestal `304 Not Modified`.
Lokale meting met 4 PHP-processen: 17 verzoeken/s, 0 fouten, 95% < 8 ms (`scripts/loadtest.sh`).

1. **Short polling** (gekozen): `GET /api/v1/kds/tickets?since=<cursor>` met adaptief
   interval (KDS 3–5 s, inactieve toestellen 15–30 s); goedkoop dankzij index op
   cursor/volgnummer, kleine payloads en `304 Not Modified` als er niets nieuws is.
2. **Long polling en Server-Sent Events: uitgesloten** op het huidige pakket. Elk open request
   bezet één van de slechts **4** gelijktijdige PHP-processen; enkele wachtende toestellen
   zouden de hele kassa blokkeren.
3. **Externe push-dienst** (later, optioneel): alleen na akkoord over een derde partij en
   alleen als aanvulling; de kassa moet zonder werken.

De frontend abstraheert dit achter één "sync"-module zodat de transportlaag later kan wisselen.

## 7. Frontend

- Server-side gerenderde basispagina's + vanilla JavaScript (ES2018, geen build-stap).
- Mobile-first, responsive, touchvriendelijk (min. 44×44 px tikdoelen), donkere modus.
- Geen verplichte Node.js; als later een build-stap nodig is (bv. bundling), draait die lokaal of
  in CI en worden enkel de resultaten geüpload.
- Offline-strategie (Service Worker + lokale wachtrij voor bestellingen) wordt ontworpen in de
  sprint van de kassamodule; GKS-regels bepalen wat offline mag (zie `COMPLIANCE.md`).
- **Kassa als app (Sprint UI)**: een webmanifest en iconen (`resources/app/`, gepubliceerd naar
  `public/assets/app/`) laten kassa en keukenscherm schermvullend openen vanaf het beginscherm.
  Er is bewust **geen service worker**: bestellingen en prijzen komen altijd van de server.
- **Instellingen per toestel**: thema (licht/donker/automatisch), lettergrootte en de
  wachttijdgrenzen van het keukenscherm staan in `localStorage` van dat toestel. Het gaat
  alleen om weergave, nooit om gegevens. `api.js` past ze toe vóór de eerste weergave.
- **Scherm blijft aan** via de Screen Wake Lock API zolang iemand aangemeld is (kassa) of
  altijd (keukenscherm). Ondersteunt een toestel dit niet, dan gebeurt er niets.
- De kassa-indeling wisselt bij 760 px: daaronder de gsm-weergave (paneel onderaan, afrekenen
  in twee stappen), daarboven de tabletweergave (twee kolommen).

### Betaalterminal (Sprint 7)

De server stuurt de SumUp Solo aan via de Cloud API (uitgaande HTTPS, `HttpTransport`; in tests
een nagebootste SumUp). Er is geen achtergrondproces: de kassa vraagt elke 2 s de status bij
HorecaPOS, en HorecaPOS vraagt ze hoogstens om de 2 s door aan SumUp. Een webhook van SumUp is
een extra signaal. Een terminalbetaling hangt pas in de tickettransactie aan een ticket.

### Rapporten, archief en voorraad (Sprint 8)

- Modules `Analytics` (rapporten, dagboek, detailexport, archief, activiteit) en `Stock`.
- Rapporten rekenen per **bedrijfsdag** (wisseluur van de vestiging) en zetten de grenzen om naar
  UTC voor de queries, op de nieuwe indexen.
- Het archief is een ZIP met "stored" entries, gemaakt door een eigen `ZipWriter` (geen
  zip-extensie nodig) en verstuurd als `FileResponse`.
- De voorraad wordt bijgewerkt **in dezelfde transactie** als het versturen of annuleren. De rijen
  worden in een vaste volgorde (per product) vergrendeld om deadlocks te vermijden.
- De voorraadmelding op de kassa vraagt elke 20 s `GET /api/v1/pos/stock/low` op (alleen op het
  tafeloverzicht).

### Btw-regime (live-sprint)

`OrganizationSettings` geeft het regime (`exempt` of `liable`) en de naam op het ticket.
- **Niet btw-plichtig:** de btw-berekening blijft ongewijzigd (alles op D = 0 %). Alleen de
  weergave en de invoer veranderen:
  - `TicketView`, `Layouts` en `receipt.js` tonen geen btw;
  - de Z-totalen krijgen `vat_exempt`;
  - het dagboek telt per categorie;
  - de catalogus verbergt de btw-velden.
- Tickets en Z-rapporten bewaren het regime als momentopname. De journaalinhoud van een ticket is
  ongewijzigd. Bij niet btw-plichtig staat `vat_exempt` in de Z-totalen, en dus ook in het
  journaal van dat Z-rapport.

### Vereniging (Sprint 9)

- Module `Club`:
  - `ClubRepository`: actief evenement, vakjeswaarde, ledenprijzen;
  - `ClubService`: instellingen, kascategorieën, vrijwilligers;
  - `EventService`;
  - `CashbookService`.
- **Prijs bij het versturen** (momentopname op de regel, met `price_source`): evenementprijs >
  ledenprijs > prijs van de vestiging > basisprijs. Vakjes en "voorverkoop" worden ook
  vastgelegd.
- **Afrekenen**: `tokens` dekt precies de regels met vakjes (na korting). Omzet = ticketregels
  zonder voorverkoop. Een drankkaartbetaling is geen ontvangst.
- De journaalinhoud krijgt `tokens` alleen bij een drankkaartbetaling, zodat oudere tickets
  ongewijzigd blijven.
- Evenement activeren of prijzen wijzigen verhoogt de catalogusversie; de kassa's laden opnieuw
  via de ETag.

## 8. Achtergrondtaken

Geen workers en **geen cron** (one.com Beginner). Mechanismen, in volgorde van voorkeur:
1. Synchroon binnen het request als het snel is.
2. Opportunistisch: een taak die tijdens een gewoon request wordt uitgevoerd, met DB-lock en
   tijdstempel van de laatste uitvoering (voorbeeld: opruimen van logs, al geïmplementeerd).
3. Gebruikersactie (bv. dagafsluiting/Z-rapport door de manager).
4. Optioneel later: externe cron-dienst die een beveiligd endpoint aanroept (na akkoord).

Sprint 10: `App\Services\Tasks\TaskRunner` (e-mailwachtrij elke 2 min, herinneringen elk uur,
opruimen elke dag). `public/index.php` start hem na het antwoord bij ongeveer 1 op 10 aanvragen
(`fastcgi_finish_request`/`litespeed_finish_request` als die bestaan). `POS_task_runs` houdt per
taak de laatste run en een slot van 5 minuten bij. `scripts/cron.php` doet hetzelfde vanuit cron.

### Capaciteitsregels (4 gelijktijdige PHP-processen)

- API-requests < 100 ms serverzijde; geen requests die wachten of lang rekenen.
- Sessie direct na lezen sluiten (`session_write_close()`), zodat een toestel zichzelf niet blokkeert.
- Statische assets via Apache (geen PHP); clients herproberen bij 503/508 met backoff.
- Zware rapporten gepagineerd; exports gestreamd of in stukken (128 MB geheugen, 30 s per request).

### Publieke pagina's (Sprint 11)

`/` (startpagina), `/help` en `/juridisch/…` worden op de server opgebouwd (geen scripts nodig,
behalve het zoeken in de hulp). Teksten staan als Markdown in `resources/help/` en
`resources/legal/` en worden door `LegalText::toHtml` veilig weergegeven (eerst escapen, dan een
kleine subset). Afbeeldingen staan in `resources/img/` en gaan via `publish-assets.php` naar
`public/assets/img/`.

## 9. Configuratie

- Alle omgevingsafhankelijke waarden via environmentvariabelen of `.env` (buiten `public/`).
- `config/*.php` leest die waarden; er staan nooit geheimen in Git.
- `APP_ENV=production` forceert `APP_DEBUG=false`, ook bij een configuratiefout.

## 10. Multi-tenancy (Sprint 10: gebouwd)

- Gedeelde database, gedeeld schema, `organization_id` op elke functionele tabel.
- Elke repository-query filtert verplicht op de tenant uit de geauthenticeerde context
  (centraal afgedwongen, getest met tests die cross-tenant-toegang proberen).
- Unieke sleutels altijd inclusief `organization_id`.
- Sprint 10: `tests/Integration/TenantIsolationTest.php` overloopt **elke route** als organisatie B
  met de id's, uuid's en vestiging van A: geen naam van A in een antwoord, geen 2xx op een GET met
  een id van A, en een vingerafdruk van alle rijen van A blijft gelijk. Nieuwe routes worden
  automatisch meegetest.
- Platformbeheer staat los van de organisaties (eigen tabel, sessiesleutel en middleware).

## 11. Bekende beperkingen

- Gedeelde hosting: 4 gelijktijdige PHP-processen, geen SSH, geen cron, 1 database,
  `memory_limit` 128 MB en `max_execution_time` 30 s per request.
- Back-ups van one.com: 7 dagen bewaard → eigen export en archivering nodig.
- Geen transactionele DDL in MariaDB: migraties zijn voorwaarts; back-up vóór elke migratie.
- Printen vanaf de webserver naar een printer in het restaurant is niet mogelijk (geen
  netwerkpad); vereist een lokale component (zie `PRINTERS.md`).
