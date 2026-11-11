# Architectuur — HorecaPOS

Status: Sprint 0 (technische basis). Dit document beschrijft de gekozen architectuur en de
redenen erachter. Wijzigingen aan fundamentele keuzes worden als ADR (Architecture Decision
Record) toegevoegd onder `docs/adr/`.

## 1. Randvoorwaarden

| Randvoorwaarde | Gevolg voor de architectuur |
|---|---|
| Productie op one.com-webhosting (gedeelde hosting, PHP + MariaDB) | Geen eigen daemons, geen Node.js-runtime, geen eigen WebSocket-server, geen Redis/queue-workers. Alles moet binnen een HTTP-request (PHP-FPM/CGI) of via cron werken. |
| Beheer database via phpMyAdmin | Migraties als gewone `.sql`-bestanden die ook handmatig uitvoerbaar zijn. |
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
    System/        Startpagina en healthcheck (Sprint 0)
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

1. **Short polling** (Sprint 1–2): `GET /api/v1/kds/tickets?since=<cursor>` elke 2–5 s;
   goedkoop dankzij index op `updated_at`/volgnummer en kleine payloads. Werkt overal.
2. **Long polling** (optioneel): request blijft max. ~20 s open. Alleen als one.com-limieten
   (max_execution_time, aantal PHP-processen) dit toelaten — eerst meten.
3. **Server-Sent Events / externe push-dienst** (later, optioneel): enkel als hosting dit
   ondersteunt of een externe dienst wordt toegelaten; nooit verplicht.

De frontend abstraheert dit achter één "sync"-module zodat de transportlaag later kan wisselen.

## 7. Frontend

- Server-side gerenderde basispagina's + vanilla JavaScript (ES2018, geen build-stap).
- Mobile-first, responsive, touchvriendelijk (min. 44×44 px tikdoelen), donkere modus.
- Geen verplichte Node.js; als later een build-stap nodig is (bv. bundling), draait die lokaal of
  in CI en worden enkel de resultaten geüpload.
- Offline-strategie (Service Worker + lokale wachtrij voor bestellingen) wordt ontworpen in de
  sprint van de kassamodule; GKS-regels bepalen wat offline mag (zie `COMPLIANCE.md`).

## 8. Achtergrondtaken

Geen workers. Mogelijke mechanismen, in volgorde van voorkeur:
1. Synchroon binnen het request als het snel is.
2. **Cron** via het one.com-controlepaneel (indien beschikbaar in het pakket) → `scripts/*.php`.
3. "Poor man's cron": een taak die opportunistisch door een request wordt uitgevoerd, met DB-lock.

## 9. Configuratie

- Alle omgevingsafhankelijke waarden via environmentvariabelen of `.env` (buiten `public/`).
- `config/*.php` leest die waarden; er staan nooit geheimen in Git.
- `APP_ENV=production` forceert `APP_DEBUG=false`, ook bij een configuratiefout.

## 10. Multi-tenancy (voorbereid, niet gebouwd)

- Gedeelde database, gedeeld schema, `organization_id` op elke functionele tabel.
- Elke repository-query filtert verplicht op de tenant uit de geauthenticeerde context
  (centraal afgedwongen, getest met tests die cross-tenant-toegang proberen).
- Unieke sleutels altijd inclusief `organization_id`.

## 11. Bekende beperkingen

- Gedeelde hosting: beperkte CPU/geheugen/processen, mogelijk geen SSH of cron → te verifiëren.
- Geen transactionele DDL in MariaDB: migraties zijn voorwaarts; back-up vóór elke migratie.
- Printen vanaf de webserver naar een printer in het restaurant is niet mogelijk (geen
  netwerkpad); vereist een lokale component (zie `PRINTERS.md`).
