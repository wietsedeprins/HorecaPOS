# Datamodelvoorstel Sprint 1 — organisaties, gebruikers, rollen, apparaten, audit

- Status: **GOEDGEKEURD** (B1–B9 akkoord). Aanvulling van de opdrachtgever: alle tabellen krijgen
  het voorvoegsel `POS_` (bv. `POS_users`). Geïmplementeerd in de migraties 000002–000006.
- Datum: 2026-11-11
- Doelplatform: MariaDB 10.11 (one.com Beginner), InnoDB, utf8mb4_unicode_ci

Dit document beschrijft de tabellen voor Sprint 1 in detail, plus een korte schets van latere
modules om te controleren dat de sleutels en conventies nu al kloppen. Elke keuze die
jouw beslissing vraagt, staat in § 9 met een aanbeveling.

---

## 1. Doel van Sprint 1

1. Een organisatie (de uitbater) met één of meer vestigingen (locations).
2. Beheerders loggen in met e-mail + wachtwoord (back-office).
3. Kassatoestellen worden **gekoppeld** door een beheerder; daarna meldt personeel zich op
   dat toestel aan met **naam-tegel + PIN**.
4. Rollen en rechten per vestiging bepalen wat iemand mag.
5. Alle gevoelige acties komen in een **audit-log**.
6. Bescherming tegen brute force (rate limiting) zonder Redis en zonder cron.

Buiten scope: producten, bestellingen, betalingen, printers (latere sprints).

---

## 2. Conventies (gelden voor alle tabellen)

| Onderwerp | Conventie | Reden |
|---|---|---|
| Primaire sleutel | `id BIGINT UNSIGNED AUTO_INCREMENT` | Snel, compact, leesbaar in phpMyAdmin |
| Tenant | `organization_id` op elke functionele tabel | Multi-tenant SaaS later zonder herontwerp |
| Unieke sleutels | Altijd inclusief `organization_id` (behalve e-mail, zie § 9 B2) | Geen botsingen tussen klanten |
| Tijden | `DATETIME(3)` in **UTC** (`created_at`, `updated_at`) | Ondubbelzinnig; weergave in Europe/Brussels |
| Status | `VARCHAR(16)` + `CHECK (status IN (...))` | Uitbreidbaar zonder ENUM-ALTER; MariaDB 10.11 dwingt CHECK af |
| Booleans | `TINYINT(1) NOT NULL DEFAULT 0` | Standaard MySQL/MariaDB |
| Verwijderen | **Geen** harde deletes voor gebruikers, vestigingen, apparaten; `status` + `*_at` | Financiële records verwijzen er later naar; audit blijft kloppen |
| Foreign keys | Altijd, `ON DELETE RESTRICT`, `ON UPDATE RESTRICT` | Integriteit afgedwongen door de database |
| Tenant-consistentie | Koppeltabellen dragen `organization_id` en gebruiken **samengestelde FK's** `(organization_id, x_id)` | De database maakt het onmogelijk om een gebruiker van klant A aan een vestiging van klant B te koppelen |
| Engine/charset | `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` | Zie `DATABASE.md` |
| Geheimen | Alleen hashes in de database; nooit wachtwoorden, PIN's of tokens in leesbare vorm | — |

**Geverifieerd op MariaDB 10.11** (wegwerpdatabase, 2026-11-11): de database weigert een
koppeling tussen een gebruiker en een vestiging van een andere organisatie (samengestelde FK),
ook als het `organization_id` vervalst wordt. Ze weigert ook een ongeldige status (CHECK),
ongeldige JSON en een dubbel e-mailadres. Meerdere gebruikers zonder e-mail (NULL) zijn wel
toegestaan.

---

## 3. Overzicht (ERD)

```mermaid
erDiagram
    organizations ||--o{ locations : heeft
    organizations ||--o{ users : heeft
    organizations ||--o{ roles : definieert
    roles ||--o{ role_permissions : bevat
    users ||--o{ user_location_roles : krijgt
    locations ||--o{ user_location_roles : in
    roles ||--o{ user_location_roles : als
    locations ||--o{ devices : heeft
    organizations ||--o{ audit_log : registreert
    users |o--o{ audit_log : actor
    devices |o--o{ audit_log : via
```

Daarnaast: `auth_throttle` (technisch, zonder FK's).

---

## 4. Tabellen

### 4.1 `organizations` — de uitbater / klant

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| name | VARCHAR(150) | nee | Handelsnaam |
| legal_name | VARCHAR(200) | ja | Juridische naam (facturen, GKS) |
| vat_number | VARCHAR(20) | ja | Ondernemings-/btw-nummer, genormaliseerd `BE0123456789` |
| country_code | CHAR(2) | nee | Standaard `BE` |
| default_locale | VARCHAR(10) | nee | `nl_BE` (later `fr_BE`) |
| timezone | VARCHAR(64) | nee | `Europe/Brussels` |
| status | VARCHAR(16) | nee | `active`, `suspended` |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutel: geen (btw-nummer kan pas later verplicht worden). Index: `status`.

### 4.2 `locations` — vestiging

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED FK | nee | |
| name | VARCHAR(150) | nee | bv. "Café De Hoek" |
| street, postal_code, city | VARCHAR(150/10/100) | ja | Adres (tickets, GKS) |
| establishment_number | VARCHAR(20) | ja | Vestigingseenheidsnummer (KBO) — waarschijnlijk nodig voor GKS |
| timezone | VARCHAR(64) | nee | Overschrijft organisatie indien nodig |
| currency | CHAR(3) | nee | `EUR` |
| staff_auto_lock_seconds | SMALLINT UNSIGNED | nee | Standaard 60: kassa vergrendelt na inactiviteit |
| status | VARCHAR(16) | nee | `active`, `closed` |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutels: `(organization_id, id)` (doel van samengestelde FK's), `(organization_id, name)`.

### 4.3 `users` — personeel en beheerders

Eén tabel voor iedereen. Wie een e-mail + wachtwoord heeft, kan in de back-office; wie een PIN
heeft, kan op een kassatoestel. Een eigenaar heeft meestal beide.

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED FK | nee | |
| display_name | VARCHAR(50) | nee | Naam op de tegel, bv. "Sarah V." |
| full_name | VARCHAR(150) | ja | Volledige naam (alleen als nodig) |
| email | VARCHAR(191) | ja | Alleen voor back-office-login; **uniek** (zie § 9 B2) |
| password_hash | VARCHAR(255) | ja | Argon2id; NULL = geen back-office-toegang |
| password_changed_at | DATETIME(3) | ja | |
| pin_hash | VARCHAR(255) | ja | Argon2id over HMAC(pepper, PIN); NULL = geen kassatoegang |
| pin_changed_at | DATETIME(3) | ja | |
| session_version | INT UNSIGNED | nee | +1 bij uitschakelen, wachtwoord-/PIN-wijziging → alle sessies vervallen |
| status | VARCHAR(16) | nee | `active`, `disabled`, `anonymized` |
| last_login_at | DATETIME(3) | ja | |
| disabled_at | DATETIME(3) | ja | |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutels: `(organization_id, id)`, `email` (NULL toegestaan, meerdere NULL's mogen).
Index: `(organization_id, status)`.

**Vertrek van een medewerker (GDPR)**: geen DELETE. Status `anonymized`: `display_name` →
"Ex-medewerker #id", `full_name`, `email`, `password_hash`, `pin_hash` → NULL. Het `id` blijft
zodat oude tickets en de audit-log blijven kloppen.

### 4.4 `roles` — rollen per organisatie

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED FK | nee | |
| code | VARCHAR(32) | nee | `owner`, `manager`, `waiter`, `bar`, `kitchen` of eigen code |
| name | VARCHAR(64) | nee | Weergavenaam, bv. "Zaalverantwoordelijke" |
| is_system | TINYINT(1) | nee | 1 = sjabloonrol; code niet wijzigbaar, `owner` niet verwijderbaar |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutels: `(organization_id, code)`, `(organization_id, id)`.

### 4.5 `role_permissions`

| Kolom | Type | Opmerking |
|---|---|---|
| role_id | BIGINT UNSIGNED FK | |
| permission | VARCHAR(64) | Code uit de **permissiecatalogus in de code** (§ 5) |

PK: `(role_id, permission)`.

Waarom permissies in code en niet in een tabel? Een recht heeft pas betekenis als de code het
controleert; ze horen dus samen te veranderen. Rollen (en welke rechten ze bundelen) zijn wél
data, zodat de uitbater ze kan aanpassen.

### 4.6 `user_location_roles` — wie mag wat, waar

| Kolom | Type | Opmerking |
|---|---|---|
| organization_id | BIGINT UNSIGNED | Voor de samengestelde FK's |
| user_id | BIGINT UNSIGNED | FK `(organization_id, user_id)` → `users(organization_id, id)` |
| location_id | BIGINT UNSIGNED | FK `(organization_id, location_id)` → `locations(organization_id, id)` |
| role_id | BIGINT UNSIGNED | FK `(organization_id, role_id)` → `roles(organization_id, id)` |
| created_at | DATETIME(3) | |
| created_by_user_id | BIGINT UNSIGNED NULL | |

PK: `(user_id, location_id)` → **één rol per persoon per vestiging** (zie § 9 B3).
Index: `(location_id, role_id)` (tegels op een toestel tonen).

Een eigenaar krijgt de rol `owner` op elke vestiging; bij een nieuwe vestiging wordt dat
automatisch toegevoegd.

### 4.7 `devices` — gekoppelde toestellen

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED | nee | |
| location_id | BIGINT UNSIGNED | nee | FK `(organization_id, location_id)` |
| name | VARCHAR(64) | nee | "Kassa toog", "Tablet terras", "KDS keuken" |
| type | VARCHAR(16) | nee | `pos`, `tablet`, `handheld`, `kds`, `print_bridge` |
| status | VARCHAR(16) | nee | `pending` (wacht op koppeling), `active`, `revoked` |
| pairing_code_hash | CHAR(64) | ja | SHA-256 van eenmalige code; NULL na koppeling |
| pairing_expires_at | DATETIME(3) | ja | Code 10 minuten geldig |
| token_hash | CHAR(64) | ja | SHA-256 van het apparaattoken (256 bit willekeurig) |
| token_rotated_at | DATETIME(3) | ja | |
| paired_at | DATETIME(3) | ja | |
| paired_by_user_id | BIGINT UNSIGNED | ja | |
| last_seen_at | DATETIME(3) | ja | Max. 1 update per minuut (bespaart schrijfacties) |
| revoked_at | DATETIME(3) | ja | |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutels: `token_hash`, `(organization_id, id)`. Index: `(location_id, status)`.

Tokens hebben 256 bit entropie, dus een snelle SHA-256 volstaat; een trage hash zoals bij
wachtwoorden is niet nodig. Het token staat in een `HttpOnly; Secure; SameSite=Strict`-cookie
op het toestel.

### 4.8 `audit_log` — append-only

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED | nee | |
| location_id | BIGINT UNSIGNED | ja | |
| occurred_at | DATETIME(3) | nee | UTC |
| actor_user_id | BIGINT UNSIGNED | ja | NULL = systeem of niet-aangemelde poging |
| actor_device_id | BIGINT UNSIGNED | ja | |
| action | VARCHAR(64) | nee | bv. `auth.login.succeeded`, `auth.pin.failed`, `user.role.changed`, `device.paired`, `device.revoked` |
| subject_type | VARCHAR(32) | ja | `user`, `device`, `role`, `location` |
| subject_id | BIGINT UNSIGNED | ja | |
| details | JSON | ja | Alleen niet-gevoelige context (oude/nieuwe rol, …); **nooit** wachtwoorden, PIN's, tokens |

Indexen: `(organization_id, occurred_at)`, `(organization_id, actor_user_id, occurred_at)`,
`(subject_type, subject_id)`.
Geen UPDATE of DELETE in de code. FK's naar `organizations`, met `actor_*` als gewone
kolommen (geen FK), zodat de log nooit een andere verwijdering blokkeert.

Op gedeelde hosting kunnen we geen aparte databasegebruiker zonder UPDATE-rechten maken.
"Append-only" wordt dus afgedwongen in de code en met tests. Voor het **financiële journaal**
(Sprint 4) komt er bovendien een hashketen (elke rij bevat de hash van de vorige), zodat
manipulatie aantoonbaar is. Dat is waarschijnlijk ook een GKS-vereiste.

### 4.9 `auth_throttle` — rate limiting zonder Redis

| Kolom | Type | Opmerking |
|---|---|---|
| throttle_key | CHAR(64) PK | SHA-256 van bv. `login:email:<email>`, `login:ip:<ip>`, `pin:<device>:<user>` |
| attempts | SMALLINT UNSIGNED | Mislukte pogingen in het venster |
| window_started_at | DATETIME(3) | |
| locked_until | DATETIME(3) NULL | |
| updated_at | DATETIME(3) | Voor opruiming |

IP-adressen en e-mailadressen staan er alleen gehasht in. Opruiming verloopt opportunistisch
(geen cron): rijen ouder dan 24 u worden bij een login verwijderd. Voorgestelde limieten:

| Wat | Limiet | Gevolg |
|---|---|---|
| E-mail + wachtwoord, per e-mail | 5 mislukt / 15 min | 15 min geblokkeerd + audit |
| Per IP (alle logins) | 30 mislukt / 15 min | 15 min geblokkeerd |
| PIN, per gebruiker per toestel | 5 mislukt / 5 min | 5 min geblokkeerd + audit (manager ziet het) |

---

## 5. Permissiecatalogus (in code) en standaardrollen

Sprint 1 (nu nodig):

| Permissie | owner | manager | waiter | bar | kitchen |
|---|:-:|:-:|:-:|:-:|:-:|
| `organization.manage` (gegevens uitbater, vestigingen) | ✔ | | | | |
| `users.view` | ✔ | ✔ | | | |
| `users.manage` (aanmaken, PIN resetten, uitschakelen) | ✔ | ✔¹ | | | |
| `roles.manage` | ✔ | | | | |
| `devices.manage` (koppelen, intrekken) | ✔ | ✔ | | | |
| `audit.view` | ✔ | ✔ | | | |
| `backoffice.access` | ✔ | ✔ | | | |
| `pos.access` (aanmelden op kassa) | ✔ | ✔ | ✔ | ✔ | |
| `kds.access` | ✔ | ✔ | | ✔ | ✔ |

¹ Een manager kan geen eigenaar aanmaken of wijzigen, en geen rol toekennen met meer rechten
dan de manager zelf heeft (geen privilege-escalatie).

Later toe te voegen (ter info): `catalog.manage`, `orders.create`, `orders.void_after_send`,
`orders.discount`, `payments.take`, `payments.refund`, `cash.drawer_open_no_sale`,
`shift.close` (Z-rapport), `reports.view`.

---

## 6. Authenticatiestromen

**Back-office (beheer)**
1. E-mail + wachtwoord → throttle-check → `password_verify`.
2. Sessie-ID vernieuwen en `user_id` + `session_version` in de sessie bewaren.
3. Bij elk verzoek: gebruiker opnieuw laden (1 geïndexeerde query). Verschilt
   `session_version` of is de status niet `active`, dan volgt meteen afmelding.

**Toestel koppelen**
1. Beheerder maakt in de back-office een toestel aan → krijgt een code van 8 tekens
   (zonder verwarrende tekens zoals 0/O, 1/I), 10 minuten geldig.
2. Op het toestel: `https://pos.omewiet.be/koppelen` → code invoeren → de server zet het
   apparaattoken als cookie en de status wordt `active`. De code is daarna ongeldig.
3. Intrekken door een beheerder → het token werkt meteen niet meer.

**Personeel op een toestel**
1. Het toestel toont tegels van iedereen met `pos.access` op die vestiging.
2. Tegel + PIN → throttle-check → verificatie → staff-sessie (sessie-ID vernieuwd).
3. Automatische vergrendeling na `staff_auto_lock_seconds` inactiviteit; wisselen van
   gebruiker = opnieuw tegel + PIN.

**Eerste eigenaar en wachtwoordherstel zonder SSH**
Er komt geen publieke installatiepagina. In de plaats komt het lokale script
`php scripts/bootstrap-organization.php`: dat vraagt organisatie, vestiging, naam, e-mail en
wachtwoord (verborgen invoer), hasht lokaal en geeft **SQL** terug om in phpMyAdmin uit te
voeren. Hetzelfde principe geldt voor een vergeten eigenaarswachtwoord
(`scripts/reset-password.php` → één `UPDATE`). Er gaat dus nooit een wachtwoord over het net
of door phpMyAdmin, alleen een hash.

---

## 7. Hashing, aangepast aan het hostingprofiel

Gemeten in de lokale container (one.com is waarschijnlijk trager):

| Instelling | Geheugen | Tijd |
|---|---|---|
| PHP-standaard Argon2id (64 MiB, t=4) | 64 MiB | ~210 ms |
| **Voorstel: Argon2id 19 MiB, t=2, p=1** (OWASP-minimum) | 19 MiB | ~30 ms |
| bcrypt cost 11 | < 1 MiB | ~120 ms |

De PHP-standaard is te zwaar voor 4 processen met 128 MB, zeker omdat personeel vaak wisselt.
Voorstel: Argon2id 19 MiB / t=2 voor wachtwoorden **en** PIN's. Bestaande hashes worden
automatisch herhasht bij aanmelding als de parameters later wijzigen (`needsRehash`).

**PIN's** (4–6 cijfers) hebben weinig entropie: wie de database steelt, kraakt elke PIN in
seconden, wat de hash ook is. Daarom:
- een PIN werkt alleen op een **gekoppeld toestel** en met rate limiting;
- de PIN wordt vóór het hashen gecombineerd met een **pepper**: een geheime sleutel
  (`APP_KEY`) die alleen in `.env` staat, niet in de database. Een gelekte database alleen is
  dan niet genoeg. `APP_KEY` wordt lokaal gegenereerd (`php scripts/generate-key.php`) en via
  SFTP in `.env` op de server gezet. Verlies van de sleutel betekent alle PIN's opnieuw
  instellen; wachtwoorden blijven werken.

---

## 8. Schets van latere modules (ter controle, niet voor Sprint 1)

| Sprint | Tabellen (voorlopig) | Opmerking voor de sleutels |
|---|---|---|
| 2 Catalogus | `tax_rates` (met geldigheidsperiode), `categories`, `products`, `product_variants`, `modifier_groups`, `modifiers`, `allergens`, `product_allergens` | Prijzen in eurocent `BIGINT`; btw per regel bewaard |
| 3 Zaal & bestellen | `floor_areas`, `tables`, `orders`, `order_lines`, `kds_tickets` | `orders`/`order_lines` krijgen een **UUID** (`uuid BINARY(16)` of MariaDB-type `UUID`) omdat toestellen ze offline kunnen aanmaken; monotone cursor voor polling |
| 4 Afrekenen | `payments`, `cash_sessions`, `cash_movements`, `fiscal_journal` (hashketen) | Append-only; doorlopende nummering per vestiging |
| 5 Printen | `printers`, `print_jobs` | Zie `PRINTERS.md` |
| later | `settings` (org/vestiging, sleutel-waarde) | Wordt pas ingevoerd als er meer dan een handvol instellingen zijn |

Conclusie: de conventies van § 2 (BIGINT-id's, `organization_id`, samengestelde FK's, UTC,
geen harde deletes) zijn compatibel met deze modules. UUID's alleen waar offline aanmaak nodig is.

---

## 9. Beslissingen die jouw akkoord vragen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| B1 | Aanmelden op de kassa | **Naam-tegel + PIN** (1 hashcontrole, ~30 ms) | Alleen PIN intikken: dan moet de server de PIN tegen *alle* gebruikers testen (n × 30 ms) en mogen PIN's niet dubbel voorkomen, wat zelf een lek is ("die PIN is al in gebruik") |
| B2 | Gebruikers en organisaties | **Gebruiker hoort bij één organisatie; e-mail globaal uniek** (inloggen = e-mail → organisatie) | Eén account voor meerdere organisaties (boekhouder, keten): flexibeler maar complexer; kan later met een koppeltabel |
| B3 | Rollen | **Eén rol per persoon per vestiging** | Meerdere rollen tegelijk (rechten = unie); zelden nodig |
| B4 | Sleutels | **BIGINT nu; UUID alleen voor offline-objecten (Sprint 3)** | Overal UUID: minder leesbaar in phpMyAdmin, grotere indexen |
| B5 | PIN-lengte en pepper | **4–6 cijfers, pepper via `APP_KEY` in `.env`** | Zonder pepper: eenvoudiger, maar een gelekte database onthult alle PIN's |
| B6 | Sessies | **PHP-bestandssessies in `storage/sessions` + `session_version`-controle per verzoek** | Database-sessies: overzicht van alle sessies, maar meer schrijfacties en vergrendelingsproblemen |
| B7 | Tweestapsverificatie (TOTP) voor eigenaars | **In een latere sprint, verplicht vóór ingebruikname** | Al in Sprint 1 (+ ~1 dag werk) |
| B8 | Wachtwoordherstel per e-mail | **Nog niet**: eigenaar reset personeel; eigenaar zelf via lokaal script + phpMyAdmin | Herstel per e-mail: vereist dat het pakket mail kan versturen (te verifiëren) |
| B9 | Auto-vergrendeling kassa | **60 s, instelbaar per vestiging** | Andere standaard |

---

## 10. Wat er na goedkeuring gebouwd wordt (rest van Sprint 1)

1. Migraties `2026_11_xx_*`: organizations, locations, users, roles, role_permissions,
   user_location_roles, devices, audit_log, auth_throttle (lokaal getest, met
   phpMyAdmin-script).
2. Scripts: `generate-key.php`, `bootstrap-organization.php`, `reset-password.php` (alleen CLI,
   leveren SQL).
3. Code: PasswordHasher (aangepaste parameters + pepper), authenticatie (back-office, toestel,
   PIN), `RequireUser`/`RequireDevice`/`RequirePermission`-middleware, rate limiter, audit-logger,
   sessies sluiten na lezen.
4. API `/api/v1/auth/*`, `/api/v1/devices/*`, `/api/v1/users/*` en minimale schermen:
   back-office-login, gebruikersbeheer, toestel koppelen, PIN-scherm.
5. Tests: per permissie × rol, tenant-isolatie (cross-tenant moet falen), rate limiting,
   sessie-invalidatie, geen geheimen in logs/audit.
