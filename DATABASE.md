# Database — HorecaPOS

## Platform

- MariaDB **10.11.19** (one.com Beginner, **1 database**). Lokaal getest met MariaDB 10.11.14
  (zelfde reeks). Code blijft compatibel met MySQL 8.0.
- Engine: **InnoDB** (transacties, foreign keys, row-level locking).
- Tekenset: **utf8mb4**, collatie **utf8mb4_unicode_ci** (volledige Unicode incl. emoji;
  correcte sortering voor Nederlands/Frans).
  - MariaDB 10.11 kent ook `utf8mb4_uca1400_ai_ci` (nieuwere Unicode-sortering). We houden
    `utf8mb4_unicode_ci` aan voor compatibiliteit met MySQL en oudere servers; heroverwegen
    bij de datamodelreview in Sprint 1.
- Verbinding (zie `app/Core/Database/Database.php`):
  - PDO met `ATTR_EMULATE_PREPARES=false` (echte prepared statements);
  - `ERRMODE_EXCEPTION`, `FETCH_ASSOC`;
  - `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci`;
  - `SET time_zone = '+00:00'` — **alle tijden in UTC** opslaan, weergave in `Europe/Brussels`;
  - strikte `sql_mode` (`STRICT_TRANS_TABLES`, `NO_ZERO_DATE`, …) zodat foute data faalt
    in plaats van stil afgekapt te worden.

## Naamgeving

- **Alle tabellen hebben het voorvoegsel `POS_`** (in hoofdletters), gevolgd door de naam in
  kleine letters met underscores: `POS_users`, `POS_user_location_roles`, …
- Let op: MariaDB op Linux (one.com) is hoofdlettergevoelig voor tabelnamen
  (`lower_case_table_names = 0`). Een export terugzetten op een lokale MariaDB/MySQL onder
  **Windows of macOS** zet de namen standaard om naar kleine letters (`pos_users`), waarna de
  applicatie ze niet meer vindt. Lokaal ontwikkelen onder Windows/macOS: zet daar
  `lower_case_table_names = 0` (macOS) of gebruik Linux/WSL/Docker.
- Indexen `ix_pos_<tabel>_…`, unieke sleutels `uq_pos_…`, foreign keys `fk_pos_…`,
  CHECK-constraints `chk_pos_…`.

## Migraties

### Formaat

- Map: `database/migrations/`
- Naam: `YYYY_MM_DD_NNNNNN_omschrijving.sql` (bv. `2026_11_11_000001_create_schema_migrations.sql`).
- Inhoud: gewone SQL-statements gescheiden door `;`. Geen `DELIMITER`, stored procedures of
  triggers (die kunnen niet betrouwbaar gesplitst én via phpMyAdmin uitgevoerd worden).
- Een migratie wordt **nooit gewijzigd** nadat ze ergens is uitgevoerd. Correcties = nieuwe migratie.
- Geen "down"-migraties: MariaDB voert DDL niet transactioneel uit, dus automatische rollback
  is schijnveiligheid. Herstel = back-up terugzetten of een nieuwe voorwaartse migratie.

### Registratie: `POS_schema_migrations`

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

Het one.com Beginner-pakket heeft **geen SSH**: productie wordt uitsluitend via phpMyAdmin
gemigreerd. (`php scripts/migrate.php up` is alleen voor lokaal gebruik, of voor een latere
hosting met SSH.)

**Via phpMyAdmin**:
1. Bepaal lokaal de laatst uitgevoerde versie in productie (phpMyAdmin:
   `SELECT version FROM POS_schema_migrations ORDER BY version DESC LIMIT 1;`).
   Bestaat de tabel nog niet: gebruik `--all`.
2. Genereer lokaal het script:
   ```bash
   php scripts/migrate.php sql --after=2026_11_11_000001_create_schema_migrations > migratie.sql
   # of, eerste keer:
   php scripts/migrate.php sql --all > migratie.sql
   ```
3. Lees het script na. Maak een back-up in phpMyAdmin (Exporteren → Snel → SQL).
4. phpMyAdmin → juiste database selecteren → tabblad SQL → script plakken/importeren → Uitvoeren.
5. Controleer: `SELECT * FROM POS_schema_migrations ORDER BY id;` — de versies zijn geregistreerd
   met `applied_by = 'manual'` en dezelfde checksum als het bestand.

Er is bewust **geen webpagina** die migraties uitvoert: dat zou een aanvalsoppervlak zijn op een
publieke server.

### Eén database

Het pakket laat één database toe: die is voor **productie**. Integratietests en proefmigraties
draaien op een lokale MariaDB 10.11. Nieuwe migraties worden altijd eerst lokaal uitgevoerd
(`php scripts/migrate.php up`) en getest vóór het script naar phpMyAdmin gaat.

## Huidig schema (Sprint 1 t/m 16)

Volgens de goedgekeurde voorstellen `docs/datamodel/sprint-1-voorstel.md` (B1–B9) en
`docs/datamodel/sprint-2-voorstel.md` (C1–C9), `docs/datamodel/sprint-3-voorstel.md` (D1–D12) en
`docs/datamodel/sprint-4-voorstel.md` (E1–E14), `docs/datamodel/sprint-5-voorstel.md` (F1–F13) en
`docs/datamodel/sprint-7-voorstel.md` (H1–H12) en `docs/datamodel/sprint-8-voorstel.md` (I1–I14),
met voorvoegsel `POS_`:

| Tabel | Migratie | Inhoud |
|---|---|---|
| `POS_schema_migrations` | 000001 | Migratieregistratie |
| `POS_organizations`, `POS_locations` | 000002 | Uitbater en vestigingen |
| `POS_users`, `POS_roles`, `POS_role_permissions`, `POS_user_location_roles` | 000003 | Personeel, rollen, rechten, rol per vestiging |
| `POS_devices` | 000004 | Gekoppelde toestellen (alleen hashes van codes/tokens) |
| `POS_audit_log` | 000005 | Append-only audit-log |
| `POS_auth_throttle` | 000006 | Rate limiting (gehashte sleutels) |
| `POS_tax_rates` | 2026_11_21_000001 | Btw-labels A–D met percentage en geldigheidsperiode (referentiedata) |
| `POS_production_areas`, `POS_categories` | 2026_11_21_000002 | Afdelingen (bar/keuken) en categorieën (één niveau sub) |
| `POS_products`, `POS_product_variants`, `POS_variant_location_settings` | 2026_11_21_000003 | Producten, varianten met prijs (eurocent, incl. btw), prijs/uitverkocht per vestiging |
| `POS_modifier_groups`, `POS_modifiers`, `POS_product_modifier_groups` | 2026_11_21_000004 | Extra's en koppeling aan producten |
| `POS_product_allergens`, `POS_modifier_allergens` | 2026_11_21_000005 | 14 EU-allergenen (bevat / kan sporen bevatten) |
| `POS_organizations.catalog_version` + rechten | 2026_11_21_000006 | Catalogusversie (ETag) en `catalog.manage`/`catalog.availability` op standaardrollen |
| `POS_user_mfa`, `POS_user_recovery_codes` | 2026_11_21_000007 | Tweestapsverificatie: versleuteld TOTP-geheim, laatst gebruikte stap, gehashte herstelcodes |
| `POS_floor_areas`, `POS_tables`, `POS_device_production_areas`, `POS_locations.business_day_starts_at` | 2026_11_21_000008 | Zaalplan (standaardzone "Zaal"), wisseluur bedrijfsdag, afdelingen per keukenscherm |
| `POS_order_counters`, `POS_orders`, `POS_order_batches`, `POS_order_sends`, `POS_order_lines`, `POS_order_line_modifiers`, `POS_order_events` | 2026_11_21_000009 | Bestellingen (UUID, max. 1 open per tafel), idempotente batches, verzendingen per afdeling/gang, append-only regels met prijs-/btw-momentopname, gebeurtenissen |
| rechten | 2026_11_21_000010 | `orders.create`, `orders.void`, `kds.bump`, `floor.manage` op standaardrollen |
| `POS_cash_sessions`, `POS_cash_movements` | 2026_11_21_000011 | Kassalade per toestel (max. 1 open, gegenereerde kolom + unieke sleutel), append-only bewegingen |
| `POS_ticket_counters`, `POS_tickets`, `POS_ticket_lines`, `POS_ticket_vat`, `POS_ticket_payments` | 2026_11_21_000012 | Tickets (verkoop, terugbetaling, pro forma) met nummering zonder gaten per vestiging en type; regel = (deel van) een bestelregel; btw per label op ticketniveau; betalingen met wisselgeld en fooi |
| `POS_journal_heads`, `POS_fiscal_journal`, `POS_z_reports`, `POS_locations.fiscal_mode` | 2026_11_21_000013 | Financieel journaal met SHA-256-hashketen, Z-rapporten (onveranderlijke momentopname), fiscale modus (`none`) |
| `POS_orders.merged_into_order_id`, status `merged` | 2026_11_21_000015 | Tafels samenvoegen zonder afrekenen |
| `POS_printers`, `POS_print_routes`, `POS_print_jobs` + `printers.manage` | 2026_11_22_000001 | Printers (bridge, raw/ePOS, 58/80 mm, lade, reserveprinter, laatst gezien), routering afdeling/toestel → printer, printwachtrij (ESC/POS in base64, claim met termijn, pogingen) |
| `POS_payment_providers`, `POS_payment_terminals`, `POS_terminal_payments`, `POS_devices.payment_terminal_id`, `POS_ticket_payments.terminal_payment_id` + `terminals.manage` | 2026_11_23_000001 | Betaalterminal (SumUp/oefenterminal): versleutelde API-sleutel, gehasht webhookgeheim, terminal per toestel, terminalbetalingen (max. 1 lopende per terminal via gegenereerde kolom + unieke sleutel), koppeling ticketbetaling ↔ terminalbetaling (uniek), terugbetalingen |
| `POS_stock_items`, `POS_stock_movements`, `POS_product_variants.stock_factor_milli`, indexen op `POS_order_events` en `POS_tickets` + `stock.manage` | 2026_11_23_000002 | Voorraad per vestiging en product (in duizendsten, mag negatief), minimum, automatisch uitverkocht, append-only bewegingen (verkoop, annulering, levering, telling, correctie) met stand daarna, wie en welk toestel; verbruik per variant |
| `POS_organizations.vat_regime`, `POS_organizations.receipt_name`, `POS_tickets.vat_regime` | 2026_11_23_000003 | Btw-regime (`exempt` = vereniging, niet btw-plichtig; `liable`), naam op het ticket, regime als momentopname per ticket; producten van niet btw-plichtige organisaties op D |
| `POS_events`, `POS_event_prices`, `POS_event_costs`, `POS_cash_categories`; kolommen voor vakjes, drankkaart, ledenprijs, prijsbron, evenement en categorie; `POS_ticket_payments.method = tokens` + `tokens`; `POS_users.valid_until` + `club.manage` | 2026_11_23_000004 | Sprint 9: drankkaart (voorverkoop is geen omzet), evenementen met prijslijst en kosten (max. 1 actief per vestiging via gegenereerde kolom + unieke sleutel), ledenprijzen, vrijwilligers met einddatum, kasboek met categorieën |
| `POS_subscriptions`, `POS_billing_payments`, `POS_email_tokens`, `POS_mail_outbox`, `POS_platform_users`, `POS_platform_audit`, `POS_support_grants`, `POS_task_runs`; aanbieder `mollie` | 2026_11_24_000001 | Sprint 10: abonnement per organisatie (proef, gratis, betaald tot, opgezegd, verwijderen na, geblokkeerd, laatste export), betalingen via Mollie, eenmalige e-maillinks (alleen hash; aanmeldgegevens versleuteld), e-mailwachtrij, platformbeheerders (eigen accounts, versleuteld TOTP-geheim) en hun audit-log, tijdelijke toegang voor ondersteuning, periodieke taken met slot |
| `POS_invoices`, `POS_invoice_counters`, facturatiegegevens op `POS_subscriptions` | 2026_11_25_000001 | Sprint 11: facturen en creditnota's met nummering zonder gaten per jaar (unieke sleutel jaar + volgnummer, teller met rijslot), één per Mollie-betaling (uniek), één creditnota per factuur (uniek), CHECK op teken en totaal; momentopname verkoper/klant in JSON; **geen foreign key naar de organisatie** (bij verwijderen wordt `organization_id` NULL, de factuur blijft 7 jaar) |
| `POS_members`, `POS_member_token_movements`, `POS_member_fees`; `member_id` op `POS_orders`, `POS_tickets`, `POS_ticket_payments`; `POS_products.is_membership`; ledeninstellingen op `POS_organizations`; recht `members.register` | 2026_11_26_000001 | Sprint 12: leden (lidnummer uniek per vereniging, lid tot, status, kaartcode als hash + versleuteld, saldo in vakjes met CHECK ≥ 0), logboek van het saldo (append-only), lidgeld met de vorige en nieuwe "lid tot" (om terug te draaien) |
| rechten | 2026_11_21_000014 | `payments.take`, `orders.discount`, `payments.refund`, `cash.drawer`, `reports.view`, `reports.close_day` op standaardrollen |

Belangrijkste garanties (afgedwongen door de database, getest):
- samengestelde foreign keys `(organization_id, x_id)`: koppelingen tussen organisaties zijn onmogelijk;
- CHECK-constraints op statussen, types, rolcodes en de auto-lock-tijd;
- e-mailadres globaal uniek (meerdere gebruikers zonder e-mail toegestaan);
- geen harde deletes van vestigingen; personeel, toestellen en catalogusonderdelen alleen als ze
  nooit gebruikt werden (Sprint 13), anders `archived_at` (verborgen). Een harde delete die toch
  op een foreign key botst, valt terug op verbergen.

### Sprint 13: functies en verbergen

| Kolom | Tabel | Betekenis |
|---|---|---|
| `feature_tokens`, `feature_members`, `feature_events`, `feature_stock` | `POS_organizations` | Functie aan (1) of uit (0). Standaard 1; bij de migratie krijgen bestaande verenigingen drankkaart en ledenbeheer 0. Ledenprijzen: het bestaande `member_prices_enabled`. |
| `archived_at` | `POS_users`, `POS_devices`, `POS_categories`, `POS_modifier_groups`, `POS_production_areas` | Verborgen (verwijderd met geschiedenis). Producten gebruiken het bestaande `status = 'archived'`. |

Een uitgezette functie wist niets: de gegevens komen terug als ze weer aan gaat.

### Sprint 14: delen van een tafel en bestellen via QR

| Tabel / kolom | Betekenis |
|---|---|
| `POS_orders.table_part` (A–D), `label` | Deel van een gesplitste tafel en naam van de rekening (na 30 dagen gewist). Unieke sleutel `(open_table_id, table_part)`: max. 1 open bestelling per tafel en deel. |
| `POS_tables.qr_token_hash`, `qr_token_encrypted`, `qr_enabled` | QR-code: SHA-256 om op te zoeken, versleuteld (app-sleutel) om opnieuw af te drukken; nooit in de export. |
| `POS_locations.qr_*` | QR aan, bevestigen verplicht, alleen met open kassa, maximumbedrag. |
| `POS_products.on_qr_menu` | Op het QR-menu (drankkaart en lidgeld nooit). |
| `POS_guest_orders`, `POS_guest_order_lines` | QR-bestelling: status `pending`/`accepted`/`rejected`/`expired`, verwijzing naar bestelling en verzending, ingekort IP-adres (30 dagen). |
| `POS_subscriptions.module_qr*` | Module genomen, bruikbaar tot (na opzeggen), prijs, gratis. |
| `POS_qr_points` (Sprint 15) | QR-punt zonder tafel: naam, vestiging, code (hash + versleuteld), aan/uit, eventueel evenement. |
| `POS_organizations.is_demo` (Sprint 15) | Demovereniging van de startpagina: geen gebruikers, QR-bestellingen gesimuleerd, dagelijks gewist. |
| `POS_guest_orders.point_id`, `guest_name` (Sprint 15) | Een QR-bestelling hoort bij een tafel óf een punt (CHECK); voornaam om af te roepen, na 30 dagen gewist. |

Eerste organisatie aanmaken: `php scripts/bootstrap-organization.php` (zie `DEPLOYMENT.md`).
Wachtwoord vergeten zonder SSH: `php scripts/reset-password.php` → SQL voor phpMyAdmin.
Alle gegenereerde scripts beginnen met `SET NAMES utf8mb4` en `SET time_zone = '+00:00'`, zodat
de tekenset en tijdzone van de phpMyAdmin-verbinding geen rol spelen.

Ontwerpprincipes voor volgende sprints:

- Primaire sleutels: `BIGINT UNSIGNED AUTO_INCREMENT`; voor objecten die toestellen offline
  aanmaken (bestellingen, regels) een extra UUID (Sprint 3).
- Bedragen: `BIGINT` in eurocent; btw-tarief en -bedrag **op de regel bewaard** (Sprint 3).
  Btw-bedrag uit een prijs incl. btw: `round(bruto × tarief / (1 + tarief))`, half naar boven, in
  gehele centen (`App\Modules\Catalog\Vat`). **Per btw-label op ticketniveau** (E10, Sprint 4);
  in GKS 2.0-modus berekent de FDM de btw.
- Btw-tarieven wijzigen **alleen via een migratie** (nieuwe rij met nieuwe `valid_from`), nooit door
  een bestaande rij aan te passen.
- Financiële records zijn **append-only**; correcties via tegenboekingen (creditticket); hashketen in
  het financiële journaal (`POS_fiscal_journal`, Sprint 4).
- Indexen op elke foreign key en op polling-cursors.

### Sprint 16: hardware en printen zonder pc

- Platformbreed (geen `organization_id`): `POS_hw_products` (catalogus, label, partnerlink, foto
  als MEDIUMBLOB), `POS_hw_bundles` (`kind` sale/rental, prijs, borg, verzending),
  `POS_hw_bundle_items`, `POS_hw_units` (stuk per serienummer, staat), `POS_hw_requests`
  (aanvragen via de website; ingekort IP-adres; na een jaar gewist).
- Per organisatie (samengestelde FK `(organization_id, id)`): `POS_hw_orders` +
  `POS_hw_order_lines` (momentopname van naam en prijs), `POS_hw_rentals` (do → ma, status,
  borg, schade, `checklist` en `prepared` als JSON) + `POS_hw_rental_units`. Mee in export en
  verwijderen; een organisatie met een lopende bestelling of huur kan niet verwijderd worden.
- `POS_invoice_lines`: echte factuurregels (hardware). Abonnementsfacturen blijven één omschrijving.
- `POS_printers`: `driver` `bridge` of `epson_sdp`; `address` mag leeg zijn (zonder pc);
  `sdp_token_hash` (uniek, nooit in de export).
- Beschikbaarheid bij huren: de stuks worden met `SELECT … FOR UPDATE` vergrendeld, zodat twee
  gelijktijdige boekingen nooit hetzelfde stuk krijgen.

### Sprint 17: meerdere vestigingen

- `POS_subscriptions`: `location_price_cents` (toeslag per extra actieve vestiging, incl. btw),
  `locations_complimentary` (extra vestigingen gratis), `max_locations` (NULL = `MAX_LOCATIONS`,
  standaard 10).
- `POS_locations.closed_at`: een gesloten vestiging (`status = 'closed'`) blijft bestaan
  (tickets, Z, journaal) en is alleen nog te lezen. De rechten in een gesloten vestiging worden
  in `AccessRepository::locationsForUser` beperkt tot `backoffice.access`, `reports.view`,
  `audit.view` en `organization.manage`.
- Maandprijs = `price_cents` + (actieve vestigingen − 1) × `location_price_cents` +
  `module_qr_price_cents` × max(1, actieve vestigingen met QR-bestellen) (als de module genomen is).

### Sprint 18: snelheid

- `POS_order_lines`: indexen `ix_pos_order_lines_created (organization_id, created_at)` en
  `ix_pos_order_lines_voided (organization_id, voided_at)` (favorieten, X-rapport, activiteit).
- Queries op `POS_ticket_lines` die per bestelregel zoeken, gebruiken
  `FORCE INDEX (ix_pos_ticket_lines_order_line)`: zonder die hint koos MariaDB soms de index op
  ticket en las het honderden keren meer rijen.
- Taak `db.analyze` (wekelijks, 02–07 u Brussel): `ANALYZE TABLE` op `POS_orders`,
  `POS_order_lines`, `POS_order_sends`, `POS_tickets`, `POS_ticket_lines`, `POS_ticket_vat`,
  `POS_ticket_payments`, `POS_fiscal_journal`, `POS_stock_movements`, `POS_audit_log`.
- Geen nieuwe tabellen of kolommen. PIN-blokkades en de dagmelding gebruiken de audit-log
  (`auth.pin.locked`, `auth.pin.unlocked`, `auth.login.locked`).

### Sprint 19: dagtabel

- `POS_daily_sales` (PK `organization_id, location_id, business_date`): per vestiging en
  bedrijfsdag `sale_count`, `gross_cents`, `discount_cents`, `sales_cents`, `refund_count`,
  `refunds_cents`, `rounding_cents`, `tips_cents`, `prepaid_cents`, `void_count`, `voids_cents`,
  `computed_at`.
- `POS_daily_product_sales`: per dag, product en variantnaam `quantity` en `total_cents`
  (index op `organization_id, location_id, business_date`).
- Alleen dagen tot en met het laatste Z-rapport van de vestiging. Na een Z is de dag gesloten
  (`409 day_closed` bij afrekenen; Z kan alleen zonder open bestellingen), dus deze rijen
  veranderen niet meer. Dagen zonder verkoop krijgen geen rij, behalve de laatste dag van een
  stuk (grens).
- Vullen: `DailySales::refresh` (per 31 dagen, de vestiging vergrendeld met `FOR UPDATE`), na
  elke Z en via taak `daily.sales` (elk uur, ± 6 stukken). Lezen: `DailySales::days/totals/
  productRows` = tabel tot de grens + live berekening daarna.
- In export/verwijderen per organisatie (`OrganizationData`) en in de nulstelling van
  proefgegevens. De tabel mag altijd leeggemaakt worden: hij vult zich opnieuw.

### Sprint 20: back-ups en bewaking

- `POS_backups`: één rij per back-up: `status` (`running`, `done`, `failed`), `trigger_type`
  (`auto`, `manual`), `platform_user_id`, `file_name` (uniek), `state` (JSON met tabellenlijst,
  huidige tabel en laatste sleutel zolang hij loopt), `table_count`, `row_count`, `size_bytes`,
  `sha256`, `error_code`, `started_at`, `updated_at`, `finished_at`, `removed_at` (bestand
  opgeruimd). Het bestand zelf staat in `storage/backups/`.
- De back-up leest elke tabel `POS_…` in stukken van 1 000 rijen in volgorde van de primaire
  sleutel (keyset, ook samengestelde sleutels via `(a, b) > (?, ?)`, nooit `OFFSET`). Een tabel
  zonder primaire sleutel doet de back-up mislukken (alle tabellen `POS_…` hebben er een).
  `POS_backups` zelf: alleen de structuur.
- `POS_error_events`: per `fingerprint` (sha1 van soort, klasse, bestand:regel en route) de
  tellers `occurrences` en `notified_count`, `first_seen_at`, `last_seen_at` en de laatste
  referentie. Geen foutboodschap, invoer of gebruikers-id.
- Beide tabellen horen bij het platform, niet bij een organisatie: ze zitten niet in de export
  of het verwijderen per organisatie.
- Markeringen in `POS_task_runs`: `backup`, `monitor.digest` en `monitor.backup_alert` (laatste
  back-upmelding, hoogstens één per dag).

### Sprint 21A: offline verkopen

- `POS_tickets`: `offline_ref` (voorlopig nummer van het toestel, bv. `T2-0007`), `sold_at`
  (echt tijdstip van de offline verkoop; `issued_at` = wanneer de server het boekte) en
  `offline_flags` (komma-gescheiden markeringen). Leeg bij gewone tickets. Index
  `(organization_id, offline_ref)`.
- `POS_offline_issues`: één rij per doorgestuurde handeling (`op_type` `send` of `pay`) met een
  markering (`status` `flagged`: geboekt) of die niet geboekt kon worden (`rejected`: het pakket
  van het toestel staat in `payload`, zodat niets verloren gaat). `op_uuid` (= `batch_uuid` of
  `ticket_uuid`) is uniek: opnieuw doorsturen maakt geen tweede rij. `details` (JSON) zegt wat er
  anders was. `resolved_at`, `resolved_by_user_id`, `resolution_note` bij **Nagekeken**.
- Markeringen: `price_changed`, `unavailable`, `table_conflict`, `order_closed`, `double_paid`,
  `late`, `no_drawer`, `clock`, `staff_inactive`, `permission`, `amount_mismatch`, `rejected`.
- Een offline bestelling op een intussen bezette tafel wordt een extra rekening (deel A–D) met
  een vaste vervangende `uuid` (`OfflineSyncService::alias`, sha256, versie 8): latere rondes van
  dezelfde offline rekening volgen die.
- `POS_offline_issues` hoort bij de organisatie: in `OrganizationData::TABLES` (export,
  verwijderen) en in de nulstelling van proefgegevens.

### Sprint 21B: wachtrij per toestel

- `POS_devices.offline_pending` (aantal offline handelingen die nog op het toestel wachten) en
  `offline_pending_since` (oudste, volgens het toestel). De kassa stuurt dat bij elke aanvraag mee
  (kop `X-Offline-Pending: aantal;unix-seconden`); de server schrijft alleen bij een verandering.
  Het X-rapport en de dagafsluiting lezen het, samen met `last_seen_at`.
- Geen PIN-gegevens in de database: de offline-gegevens staan alleen op het toestel (IndexedDB).

### Sprint 23: waarborgen en leeggoed

- **Waarborgartikels**: `POS_products.is_deposit = 1`.
  - Een verkoop is een gewone bestel- en ticketregel met `POS_order_lines.is_deposit = 1`.
  - Dat geld komt binnen, maar is geen omzet. Rapporten, X/Z en de dagtabel
    (`POS_daily_sales.deposit_cents`) houden het apart.
- **Koppeling**: `POS_product_variants.deposit_variant_id` × `deposit_qty` (1–100).
  - Samengestelde foreign key binnen de organisatie.
  - De kassa en het QR-menu zetten die waarborgregel mee op de rekening.
- **Teruggave en afboeken**: `POS_deposit_returns` (kop, `kind` = `return` of `write_off`) en
  `POS_deposit_return_lines` (per artikel, met momentopname van naam en prijs).
  - Nooit als negatieve ticketregel: tickets blijven ≥ 0.
  - CHECK's:
    - `return`: cash + vakjeswaarde = bedrag;
    - `write_off`: geen cash en geen vakjes;
    - lid en vakjes samen.
  - `uuid` uniek: een tweede poging van het toestel geeft dezelfde teruggave terug.
  - Cash = ladebeweging `deposit_return` (≤ 0).
  - Vakjes = `POS_member_token_movements.kind = 'deposit'`.
  - Zonder internet: `offline_ref`, en `occurred_at` is het echte tijdstip.
- **Leeggoed bij de drankenhandel**:
  - `POS_suppliers`;
  - `POS_supplier_empties`, met `direction` `in` (vol ontvangen) of `out` (leeg terug), aantal en
    waarborg per stuk.

  Het saldo per leverancier en artikel mag niet negatief worden (gecontroleerd in de service,
  met een slot op de leverancier).
- Alle nieuwe tabellen hebben `organization_id` en staan in `OrganizationData::TABLES` en
  `TrialResetSql`.

### Sprint 24: jaaroverzicht

- `POS_organizations.fiscal_year_start_month` (1–12, standaard 1). Boekjaar *J* loopt van
  J-maand-01 tot een jaar later min één dag. Het label is "2026" of "2026-2027".
- `POS_categories.annual_heading`:
  - NULL = standaard;
  - anders een ontvangstrubriek: `membership`, `donations`, `subsidies`, `other_income`.
- `POS_cash_categories.annual_heading`: NULL of een van de 7 rubrieken. Daarbij komen ook
  `goods`, `salaries` en `other_expenses`.
- Een rubriek die niet bij de richting past (bv. een uitgaverubriek bij kasboek *in*) telt als
  andere ontvangsten of andere uitgaven.
- Het jaaroverzicht leest alleen bestaande tabellen: tickets, kasboek, evenementkosten,
  drankkaart, waarborgen, leden en lades. Het schrijft niets behalve de audit.

## Nulstelling na het proefdraaien (eenmalig)

`php scripts/reset-proef.php [JJJJ-MM-DD]` maakt een script voor phpMyAdmin
(`App\Modules\Organization\TrialResetSql`).
- Het wist de transactietabellen (`TrialResetSql::tables()`) in een volgorde die de foreign keys
  respecteert, binnen één transactie.
- Het zet de voorraadstand op 0 en schrijft `trial.reset` in de audit-log.
- Drie beveiligingen via tijdelijke tabellen met een CHECK-constraint: geldige laatste proefdag,
  geen tickets of Z-rapporten na die dag, en de migratie van de live-sprint aanwezig. Een
  weigering stopt phpMyAdmin vóór er iets gewist is.
- Evenementen, prijslijsten, facturen van evenementen en kascategorieën blijven behouden (instellingen).
- Het script werkt op de **hele database** (één organisatie).

## Gegevens per organisatie (Sprint 10)

`App\Modules\Organization\OrganizationData` kent alle tabellen met `organization_id`
(`OrganizationData::TABLES`; een test faalt als een nieuwe tabel ontbreekt).
- **Export** (Beheer → Abonnement → Alles exporteren): per tabel JSON Lines in een ZIP, zonder
  wachtwoord-/PIN-hashes, sleutels, tweestapsverificatie, herstelcodes en e-mailteksten. Gestreamd
  (niet-gebufferde query) zodat grote tabellen het geheugen niet vullen.
- **Nulstelling** per organisatie: dezelfde tabellen als `TrialResetSql`, gefilterd op de
  organisatie (tellers via de vestigingen). Alleen de eigenaar, met export < 24 uur, de naam en
  het wachtwoord; geweigerd voor btw-plichtige organisaties (bewaarplicht).
- **Verwijderen** (platformbeheer): na opzegging en `delete_after`, of een nooit betaalde proef
  die proef + 14 + 90 dagen voorbij is; nooit een gratis organisatie. Binnen één transactie,
  tijdelijk zonder controle van foreign keys (de samengestelde sleutels sluiten verwijzingen naar
  andere organisaties uit). Het spoor blijft in `POS_platform_audit`. Facturen blijven bewaard
  (Sprint 11): `organization_id` wordt NULL.


## Back-ups

- one.com maakt **dagelijks** back-ups en bewaart ze **7 dagen**. Een fout die later dan een
  week ontdekt wordt, is daarmee niet meer te herstellen; en het is geen archief.
- Daarom, naast de one.com-back-ups:
  1. eigen export via phpMyAdmin **vóór elke migratie of update**;
  2. een **wekelijkse** export die **buiten one.com** bewaard wordt (versleuteld, bv. op een
     NAS of versleutelde cloudopslag), met minstens enkele maanden historiek;
  3. periodiek een **terugzettest** op de lokale MariaDB.
- Zonder cron en SSH gebeurt de wekelijkse export voorlopig handmatig. Een in-app
  exportfunctie voor beheerders (gestreamd, binnen 128 MB/30 s) wordt ontworpen samen met de
  financiële tabellen.
- De fiscale bewaarplicht (zie hieronder) wordt **niet** door back-ups gedekt: financiële
  gegevens blijven in de database staan (append-only) en worden periodiek gearchiveerd naar
  een exportformaat dat buiten de hosting bewaard wordt.
- Fiscale bewaarplicht (7 jaar voor boekhoudkundige stukken; GKS-gegevens volgens de regels
  van de FOD Financiën) — zie `COMPLIANCE.md`.
