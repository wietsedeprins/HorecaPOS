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

Een testdatabase lokaal aanmaken (MariaDB):

```sql
CREATE DATABASE horecapos_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'horecapos_test'@'localhost' IDENTIFIED BY '<kies-een-lokaal-wachtwoord>';
GRANT ALL ON horecapos_test.* TO 'horecapos_test'@'localhost';
```

## Rooktest na deployment (productie of staging)

1. `GET /` → 200, HTML, pagina toont "Systeem online" na enkele seconden.
2. `GET /api/health` → 200 en `{"status":"ok","checks":{"app":"ok","database":"ok"},...}`.
   Response bevat geen versie, paden, hostnamen of foutdetails.
3. `GET /api/bestaat-niet` → 404 JSON. `POST /api/health` → 405.
4. Toegang geweigerd (403/404) voor: `/.env`, `/.git/config`, `/composer.json`,
   `/config/app.php`, `/storage/logs/`, `/vendor/autoload.php`, `/database/migrations/…`.
5. Response-headers bevatten `Content-Security-Policy`, `X-Frame-Options: DENY`,
   `Strict-Transport-Security` (via HTTPS) en **geen** `X-Powered-By`.
6. `php scripts/migrate.php status` (of `SELECT * FROM schema_migrations`) → alle migraties `applied`.

## Toekomstige testlagen

- Sprint 1+: tests voor authenticatie, autorisatie (elke rol × elke gevoelige actie) en
  **tenant-isolatie** (cross-tenant-toegang moet altijd falen).
- Financiële logica: property-based tests op afronding/btw (som van regels = totaal).
- Browser-tests (Playwright) voor kassaflows op tablet- en smartphone-viewport — lokaal/CI
  uitgevoerd, geen runtime-afhankelijkheid in productie.
- Belastingtest van polling-endpoints op een staging-omgeving vergelijkbaar met one.com.
- CI (GitHub Actions): lint, composer validate, PHPUnit met MariaDB-service, op PHP 8.1 en 8.3.

## Resultaten Sprint 0

Zie `CHANGELOG.md` en het sprintrapport. Samengevat (lokale container, PHP 8.3.6, MariaDB 10.11.14):
- `php scripts/lint.php`: 54 bestanden, 0 fouten.
- `composer validate --strict`: geldig.
- PHPUnit zonder DB: 40 tests, 32 geslaagd, 8 overgeslagen (integratie).
- PHPUnit met lokale testdatabase: 40 tests, 136 asserties, alle geslaagd.
- Smoke: ingebouwde PHP-server en Apache 2.4 (beide document-root-opstellingen) — zie rapport.
- Niet getest: PHP 8.1/8.2 (enkel 8.3 lokaal), de echte one.com-omgeving, MySQL 8.
