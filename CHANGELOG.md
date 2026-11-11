# Changelog

Alle noemenswaardige wijzigingen worden hier bijgehouden.
Formaat gebaseerd op [Keep a Changelog](https://keepachangelog.com/nl/1.1.0/); versies volgen [SemVer](https://semver.org/lang/nl/).

## [Unreleased]

### Sprint 1 — gestart
- Datamodelvoorstel voor organisaties, vestigingen, gebruikers, rollen, rechten, toestellen,
  audit-log en rate limiting (`docs/datamodel/sprint-1-voorstel.md`), ter beoordeling.
- CI-pipeline (GitHub Actions): lint, composer validate, PHPUnit op PHP 8.3 en 8.5 met MariaDB 10.11.
- ADR 0001 herbevestigd.

### Gewijzigd — hostingprofiel one.com Beginner vastgelegd
- Minimum PHP-versie naar 8.3 (productie draait 8.5); PHPUnit 10 → 12.
- Logbestanden worden automatisch opgeruimd na `LOG_RETENTION_DAYS` (standaard 30), omdat
  er geen cron is.
- Documentatie bijgewerkt: one.com Beginner (PHP 8.5, MariaDB 10.11.19, 1 database, geen SSH,
  geen cron, 4 gelijktijdige PHP-processen), document root `pos.omewiet.be` → `public/`,
  migraties uitsluitend via phpMyAdmin, geen long polling/SSE, ADR 0002.
- `.env.example`: `APP_URL=https://pos.omewiet.be`, `LOG_RETENTION_DAYS`.
- Aangevuld: `memory_limit` 128 MB, `max_execution_time` 30 s, uitgaande verbindingen
  toegestaan, enige website in het pakket, back-ups 7 dagen bewaard → eigen back-up- en
  archiveringsbeleid vastgelegd in `DATABASE.md` en `COMPLIANCE.md`.

### Toegevoegd — Sprint 0 (technische basis)
- Architectuur- en projectdocumentatie: PROJECT_PLAN, ARCHITECTURE, DATABASE, SECURITY,
  DEPLOYMENT, PRINTERS, COMPLIANCE, TEST_PLAN, ADR 0001.
- Projectstructuur (modulaire monoliet) met Composer PSR-4-autoloading.
- Front controller (`public/index.php`), router met padparameters, groepen en middleware.
- Configuratie via environmentvariabelen/`.env`; debug geforceerd uit in productie.
- PDO-databaselaag (echte prepared statements, utf8mb4, UTC, strikte sql_mode).
- Centrale foutafhandeling met referentiecodes; JSON-fouten voor `/api`.
- Logger met redactie van geheimen en persoonsgegevens.
- Veilige sessiebasis, CSRF-middleware, security headers, password hasher (Argon2id).
- Healthcheck `GET /api/health` zonder gevoelige informatie.
- SQL-migratiesysteem met versieregistratie (`schema_migrations`), checksums, lock en
  phpMyAdmin-scriptgenerator; eerste migratie.
- Responsive startpagina (zonder build-stap).
- PHPUnit-configuratie met unit-, feature- en integratietests.
- `.htaccess`-beveiliging voor beide document-root-opstellingen.
