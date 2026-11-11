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
8. phpMyAdmin: `SELECT version, checksum, applied_by FROM schema_migrations ORDER BY id;` → alle
   migraties aanwezig, checksums gelijk aan die in het gegenereerde script (geen SSH, dus geen CLI).

## Toekomstige testlagen

- Sprint 1+: tests voor authenticatie, autorisatie (elke rol × elke gevoelige actie) en
  **tenant-isolatie** (cross-tenant-toegang moet altijd falen).
- Financiële logica: property-based tests op afronding/btw (som van regels = totaal).
- Browser-tests (Playwright) voor kassaflows op tablet- en smartphone-viewport — lokaal/CI
  uitgevoerd, geen runtime-afhankelijkheid in productie.
- Belastingtest van polling-endpoints op een staging-omgeving vergelijkbaar met one.com.
- CI (GitHub Actions): lint, composer validate, PHPUnit met MariaDB 10.11-service, op PHP 8.3 en 8.5.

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
