# Changelog

Alle noemenswaardige wijzigingen worden hier bijgehouden.
Formaat gebaseerd op [Keep a Changelog](https://keepachangelog.com/nl/1.1.0/); versies volgen [SemVer](https://semver.org/lang/nl/).

## [Unreleased]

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
