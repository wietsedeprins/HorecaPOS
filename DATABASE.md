# Database — HorecaPOS

## Platform

- MariaDB (one.com) — compatibel met MySQL 5.7+/8.0. Lokaal getest met MariaDB 10.11.
- Engine: **InnoDB** (transacties, foreign keys, row-level locking).
- Tekenset: **utf8mb4**, collatie **utf8mb4_unicode_ci** (volledige Unicode incl. emoji;
  correcte sortering voor Nederlands/Frans).
  - Als de one.com-server een recente MariaDB heeft, kan later `utf8mb4_uca1400_ai_ci`
    overwogen worden; dat beslissen we pas na verificatie van de versie.
- Verbinding (zie `app/Core/Database/Database.php`):
  - PDO met `ATTR_EMULATE_PREPARES=false` (echte prepared statements);
  - `ERRMODE_EXCEPTION`, `FETCH_ASSOC`;
  - `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci`;
  - `SET time_zone = '+00:00'` — **alle tijden in UTC** opslaan, weergave in `Europe/Brussels`;
  - strikte `sql_mode` (`STRICT_TRANS_TABLES`, `NO_ZERO_DATE`, …) zodat foute data faalt
    in plaats van stil afgekapt te worden.

## Migraties

### Formaat

- Map: `database/migrations/`
- Naam: `YYYY_MM_DD_NNNNNN_omschrijving.sql` (bv. `2026_11_11_000001_create_schema_migrations.sql`).
- Inhoud: gewone SQL-statements gescheiden door `;`. Geen `DELIMITER`, stored procedures of
  triggers (die kunnen niet betrouwbaar gesplitst én via phpMyAdmin uitgevoerd worden).
- Een migratie wordt **nooit gewijzigd** nadat ze ergens is uitgevoerd. Correcties = nieuwe migratie.
- Geen "down"-migraties: MariaDB voert DDL niet transactioneel uit, dus automatische rollback
  is schijnveiligheid. Herstel = back-up terugzetten of een nieuwe voorwaartse migratie.

### Registratie: `schema_migrations`

| Kolom | Type | Betekenis |
|---|---|---|
| id | INT UNSIGNED PK | Volgnummer |
| version | VARCHAR(191) UNIQUE | Bestandsnaam zonder `.sql` |
| checksum | CHAR(64) | SHA-256 van het bestand (regeleinden genormaliseerd) |
| batch | INT UNSIGNED | Uitvoeringsronde |
| execution_ms | INT UNSIGNED | Duur |
| applied_by | VARCHAR(16) | `cli` of `manual` (phpMyAdmin) |
| applied_at | DATETIME | Tijdstip (UTC bij CLI; servertijd bij phpMyAdmin) |

De migrator:
- weigert verder te gaan als een uitgevoerde migratie gewijzigd is (`modified`) of het
  bestand ontbreekt (`missing_file`);
- gebruikt `GET_LOCK()` zodat twee processen niet tegelijk migreren.

### Procedure — lokaal

```bash
cp .env.example .env        # vul DB_* in voor je lokale database
composer install
php scripts/migrate.php status
php scripts/migrate.php up  # vraagt bevestiging ("ja")
```

### Procedure — productie (gecontroleerd)

Variant A — **met SSH** (indien het one.com-pakket SSH biedt):
1. Back-up maken (phpMyAdmin → Exporteren, of `mysqldump`).
2. `php scripts/migrate.php status` — controleer welke migraties openstaan.
3. `php scripts/migrate.php up` — bevestig met `ja` na controle van omgeving en databasenaam.
4. `php scripts/migrate.php status` — alles `applied`.

Variant B — **zonder SSH, via phpMyAdmin**:
1. Bepaal lokaal de laatst uitgevoerde versie in productie (phpMyAdmin:
   `SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1;`).
   Bestaat de tabel nog niet: gebruik `--all`.
2. Genereer lokaal het script:
   ```bash
   php scripts/migrate.php sql --after=2026_11_11_000001_create_schema_migrations > migratie.sql
   # of, eerste keer:
   php scripts/migrate.php sql --all > migratie.sql
   ```
3. Lees het script na. Maak een back-up in phpMyAdmin (Exporteren → Snel → SQL).
4. phpMyAdmin → juiste database selecteren → tabblad SQL → script plakken/importeren → Uitvoeren.
5. Controleer: `SELECT * FROM schema_migrations ORDER BY id;` — de versies zijn geregistreerd
   met `applied_by = 'manual'` en dezelfde checksum als het bestand.

Er is bewust **geen webpagina** die migraties uitvoert: dat zou een aanvalsoppervlak zijn op een
publieke server.

## Huidig schema (Sprint 0)

Alleen `schema_migrations`. Functionele tabellen worden ontworpen in Sprint 1, na review van
het datamodel. Voorlopige ontwerpprincipes voor die review:

- Primaire sleutels: `BIGINT UNSIGNED AUTO_INCREMENT` intern; voor objecten die op apparaten
  offline aangemaakt kunnen worden (bestellingen, regels) een extra `uuid` (`BINARY(16)` of `CHAR(36)`).
- `organization_id` (tenant) en waar relevant `location_id` op elke functionele tabel; unieke
  sleutels inclusief `organization_id`.
- Bedragen: `BIGINT` in eurocent; btw-tarief als `DECIMAL(5,2)` of basispunten (`INT`), samen
  met het toegepaste tarief **op de regel bewaard** (historische correctheid).
- Financiële records (tickets, betalingen, kasbewegingen) zijn **append-only**: geen UPDATE/DELETE;
  correcties via tegenboekingen. Audit-log voor alle gevoelige acties.
- `created_at`/`updated_at` als `DATETIME(3)` in UTC; soft delete alleen voor stamdata.
- Foreign keys met expliciete `ON DELETE`-regels (meestal `RESTRICT`).
- Indexen op elke foreign key en op polling-cursors (`updated_at`, volgnummer).

## Back-ups

- Te verifiëren: welke automatische back-ups one.com voorziet (frequentie, bewaartermijn,
  terugzetprocedure). Daarnaast eigen periodieke export aanbevolen.
- Fiscale bewaarplicht (7 jaar voor boekhoudkundige stukken; GKS-gegevens volgens de regels
  van de FOD Financiën) — zie `COMPLIANCE.md`.
