# Deployment — HorecaPOS

> Sprint 0 voert **geen** deployment uit. Dit document beschrijft de beoogde procedure.
> Productie wordt pas aangeraakt na expliciete toestemming van de opdrachtgever.

## Doelomgeving: one.com-webhosting

Kenmerken (algemeen; **te verifiëren voor het concrete pakket**):
- Apache met `.htaccess`/mod_rewrite, PHP (versie kiesbaar in het controlepaneel), MariaDB.
- Beheer via controlepaneel, (S)FTP en phpMyAdmin; SSH en cron afhankelijk van het pakket.
- Geen permanente processen, geen Node.js-runtime, geen root-toegang.

## Vereisten van de applicatie

| Vereiste | Minimum |
|---|---|
| PHP | 8.1 (aanbevolen 8.3) — Composer is vergrendeld op platform 8.1 |
| PHP-extensies | pdo, pdo_mysql, json, mbstring (standaard aanwezig bij one.com, te verifiëren) |
| Database | MariaDB 10.4+ of MySQL 5.7+ met InnoDB en utf8mb4 |
| Webserver | Apache met mod_rewrite (mod_headers aanbevolen) |
| HTTPS | Verplicht in productie |

## Twee opstellingen voor de document root

**A. Aanbevolen — domein/subdomein wijst naar `public/`**
Indien one.com toelaat de document root van een (sub)domein te kiezen: upload het project
in een map buiten de webroot (of in een submap) en laat het domein naar `.../public` wijzen.
Dan is niets buiten `public/` via HTTP bereikbaar.

**B. Fallback — vaste webroot**
Upload het volledige project in de webroot. Het `.htaccess`-bestand in de projectroot stuurt
alles door naar `public/` en blokkeert `app/`, `config/`, `storage/`, `vendor/`, `.env`,
dotfiles en root-bestanden. Elke interne map heeft bovendien een eigen `Require all denied`.
Controleer na upload expliciet de checklist in `SECURITY.md`.

Draait de applicatie in een submap (bv. `https://domein.be/kassa`), zet `APP_BASE_PATH=/kassa`.

## Release bouwen (lokaal)

```bash
composer install                 # inclusief dev, voor tests
composer test                    # alle tests moeten slagen
php scripts/lint.php
bash scripts/build-release.sh    # maakt build/release/ zonder tests en dev-afhankelijkheden
```

`build/release/` bevat: `app/`, `config/`, `database/`, `public/` (incl. `assets/`),
`scripts/`, `storage/`, `vendor/` (alleen autoloader), `.htaccess`'s, `.env.example`, docs.

## Eerste installatie (wanneer toegestaan)

1. In het one.com-controlepaneel: database aanmaken; noteer host, databasenaam, gebruiker.
   (Wachtwoord nooit via chat of e-mail delen; rechtstreeks in `.env` op de server zetten.)
2. PHP-versie op 8.3 (of minstens 8.1) zetten.
3. `build/release/` uploaden via **SFTP** (niet plain FTP).
4. Op de server `.env` aanmaken op basis van `.env.example` (via SFTP-editor of SSH):
   `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`, `DB_*`.
5. Controleer dat `storage/logs` schrijfbaar is voor PHP.
6. Migraties uitvoeren volgens `DATABASE.md` (SSH: `php scripts/migrate.php up`;
   anders phpMyAdmin met gegenereerd script).
7. Controleren:
   - `https://<domein>/` toont de startpagina;
   - `https://<domein>/api/health` geeft `{"status":"ok",...}`;
   - checklist in `SECURITY.md` (o.a. `.env` niet bereikbaar).

## Updates

1. Back-up van database én bestanden.
2. Nieuwe release bouwen en testen.
3. Onderhoudsmodus (later te implementeren: bestand `storage/maintenance` → 503).
4. Bestanden uploaden (overschrijven; `.env` en `storage/` niet overschrijven).
5. Migraties uitvoeren.
6. Healthcheck + rooktest; onderhoudsmodus uit.

Rollback: vorige release opnieuw uploaden + database-back-up terugzetten als een migratie
niet-compatibel was. Daarom: migraties bij voorkeur **achterwaarts compatibel** (expand/contract).

## Beperkingen en aandachtspunten

- Geen WebSocket-server en geen workers: realtime via polling (zie `ARCHITECTURE.md` § 6).
- Cron-beschikbaarheid bepaalt hoe periodieke taken (rapporten, opschoning) lopen.
- `max_execution_time`, `memory_limit`, `upload_max_filesize` en het maximum aantal
  gelijktijdige PHP-processen bepalen hoeveel apparaten tegelijk kunnen pollen → meten.
- Printers in het restaurant zijn niet bereikbaar vanaf one.com (zie `PRINTERS.md`).
- Bij groei naar SaaS met veel klanten is een VPS/managed platform waarschijnlijk nodig;
  de architectuur (geen hostingspecifieke code) houdt die migratie eenvoudig.

## Benodigde gegevens over het one.com-pakket

Geen wachtwoorden of sleutels delen — alleen deze kenmerken:

1. Exacte pakketnaam (bv. Beginner/Professional/Business).
2. Beschikbare PHP-versies en welke actief is; lijst van extensies (`phpinfo()` tijdelijk,
   daarna verwijderen) — vooral pdo_mysql, mbstring, intl, sodium, openssl, curl.
3. MariaDB-versie (`SELECT VERSION();` in phpMyAdmin) en aantal toegelaten databases.
4. SSH-toegang ja/nee; SFTP ja/nee.
5. Cronjobs (geplande taken) beschikbaar ja/nee, minimale frequentie.
6. Kan de document root van een (sub)domein naar een submap (`public/`) wijzen?
7. Wordt `.htaccess` met mod_rewrite en mod_headers ondersteund? `AllowOverride` volledig?
8. Limieten: `memory_limit`, `max_execution_time`, `post_max_size`, max. gelijktijdige
   PHP-processen/entry processes, CPU-limieten, opslag.
9. SSL-certificaat (Let's Encrypt) actief en HTTPS-redirect mogelijk?
10. Uitgaande verbindingen vanaf PHP toegestaan (nodig voor latere betaal-/GKS-integraties)?
    Vaste uitgaande IP-adressen?
11. Back-upbeleid van one.com (frequentie, bewaartermijn, zelf terugzetten?).
12. Locatie van de datacenters (EU) en beschikbaarheid van een verwerkersovereenkomst (GDPR).
13. Domeinnaam/subdomein dat voor de kassa gebruikt wordt.
