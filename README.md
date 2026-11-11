# HorecaPOS

Horeca Point of Sale System — modulair kassasysteem voor de Belgische horeca.

> **Status: Sprint 0 — technische basis.** Er is nog geen kassa-, bestel-, betaal- of
> printerfunctionaliteit. Niet gebruiken als wettelijke kassa (zie `COMPLIANCE.md`).

## Technologie

- PHP 8.3+ (productie: 8.5; modulaire monoliet, geen runtime-afhankelijkheden), Composer-autoloading (PSR-4, `App\` → `app/`)
- MariaDB/MySQL via PDO (InnoDB, utf8mb4)
- REST API (JSON) + responsive webfrontend zonder build-stap
- PHPUnit 12

## Snel starten (lokaal)

```bash
composer install
cp .env.example .env          # zet APP_ENV=local, APP_DEBUG=true, SESSION_SECURE=false en je lokale DB_*
php scripts/publish-assets.php
php scripts/migrate.php status
php scripts/migrate.php up
php -S 127.0.0.1:8000 -t public
```

Open http://127.0.0.1:8000 en http://127.0.0.1:8000/api/health.

## Tests

```bash
php scripts/lint.php
composer validate --strict
vendor/bin/phpunit
```

Integratietests draaien alleen met een testdatabase (`TEST_DB_*`), zie `TEST_PLAN.md`.

## Productie

one.com Beginner op `pos.omewiet.be` (geen SSH, geen cron, 4 PHP-processen). Er is nog niets
gedeployed; zie [DEPLOYMENT.md](DEPLOYMENT.md).

## Documentatie

| Document | Inhoud |
|---|---|
| [PROJECT_PLAN.md](PROJECT_PLAN.md) | Doelen, sprints, risico's |
| [ARCHITECTURE.md](ARCHITECTURE.md) | Architectuur, modules, datastromen |
| [DATABASE.md](DATABASE.md) | Database en migratieprocedures |
| [SECURITY.md](SECURITY.md) | Beveiligingsprincipes en checklist |
| [DEPLOYMENT.md](DEPLOYMENT.md) | Deployment naar one.com, benodigde pakketgegevens |
| [PRINTERS.md](PRINTERS.md) | Printerstrategie |
| [COMPLIANCE.md](COMPLIANCE.md) | Belgische wettelijke aandachtspunten (GKS, btw, GDPR) |
| [TEST_PLAN.md](TEST_PLAN.md) | Teststrategie en -procedures |
