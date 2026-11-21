# Datamodelvoorstel Sprint 3 — zaalplan, bestellen, keuken/bar en tweestapsverificatie (MFA)

- Status: **GOEDGEKEURD** (D1–D12 akkoord, 2026-11-21). Geïmplementeerd in de migraties `2026_11_21_000007`–`000010`.
- Datum: 2026-11-21
- Doelplatform: MariaDB 10.11 (one.com Beginner: 4 PHP-processen, 128 MB, geen cron), InnoDB, utf8mb4
- Alle tabellen met voorvoegsel `POS_`; conventies zoals in Sprint 1 en 2 (BIGINT-id's,
  `organization_id` + samengestelde foreign keys, UTC-tijden, geen harde deletes, bedragen in eurocent).

Beslissingen staan in § 10 (D1–D12) met een aanbeveling.

**Geverifieerd op MariaDB 10.11** (wegwerpdatabase, 2026-11-21):
- maximaal één open bestelling per tafel, afgedwongen door de database (berekende kolom + unieke
  sleutel); na afsluiten is de tafel weer vrij; toogbestellingen zonder tafel onbeperkt;
- een bestelling of verzending met dezelfde UUID kan geen tweede keer opgeslagen worden (idempotentie);
- dagelijkse volgnummers via een tellerrij zonder racecondities;
- versleutelen van het MFA-geheim met libsodium (sleutel afgeleid van `APP_KEY`).

---

## 1. Doel van Sprint 3

1. **Zaalplan**: zones (Zaal, Terras, …) en tafels per vestiging.
2. **Bestellen op de kassa/tablet**: tafel kiezen (of toog/meenemen), producten en varianten
   aantikken, extra's kiezen (min/max uit Sprint 2), opmerking ("zonder ui"), gangen.
3. **Versturen** naar keuken en bar: elke afdeling ziet alleen haar eigen regels op een
   **keuken-/barscherm (KDS)**, met status *nieuw → in bereiding → klaar*.
4. **Correcties**: een verstuurde regel kan alleen geannuleerd worden (met reden, recht en audit),
   nooit stil verwijderd — voorbereiding op het GKS.
5. **Tafel verplaatsen** en bestellingen **overzetten** naar een andere tafel.
6. **Tweestapsverificatie (MFA, TOTP)** voor de back-office, verplicht voor eigenaars en managers.

Buiten scope (Sprint 4–5): afrekenen, betalingen, rekening splitsen, kortingen, kasladesessies,
Z-rapport, bonprinters, volledige offline-modus.

---

## 2. Bestellen: de stroom

```
Tablet/kassa (aangemeld met PIN)
  ├─ kiest tafel 12  ──────────────►  GET  /api/v1/pos/tables          (status per tafel)
  ├─ tikt producten aan (lokaal, nog niets op de server = "klad")
  └─ "Versturen"  ─────────────────►  POST /api/v1/pos/orders/{uuid}/sends   (Idempotency: send-UUID)
                                         │  één transactie:
                                         │  - bestelling aanmaken indien nieuw (UUID van het toestel)
                                         │  - regels + extra's opslaan met prijs-/btw-momentopname
                                         │  - per afdeling een "verzending" (keukenbon)
                                         │  - gebeurtenissen in POS_order_events
                                         ▼
Keukenscherm (KDS, afdeling Keuken)  ◄──  GET /api/v1/kds?after=<event-id>   (elke 3 s, 304 als niets nieuws)
  └─ "In bereiding" / "Klaar"  ────►  POST /api/v1/kds/sends/{id}/status
```

Waarom de regels pas bij **Versturen** naar de server gaan:
- minder verzoeken (belangrijk met 4 PHP-processen);
- alles wat op de server staat, is "echt" besteld: niets wordt achteraf stil verwijderd (GKS);
- een verzending heeft een **UUID van het toestel**: valt de verbinding weg en verstuurt het
  toestel opnieuw, dan maakt de server geen dubbele bestelling (idempotent).

---

## 3. Zaalplan

### 3.1 `POS_floor_areas` — zones

| Kolom | Type | Opmerking |
|---|---|---|
| id, organization_id | | |
| location_id | BIGINT UNSIGNED | FK `(organization_id, location_id)` |
| name | VARCHAR(40) | "Zaal", "Terras", "Toog" |
| sort_order, is_active, created_at, updated_at | | |

### 3.2 `POS_tables`

| Kolom | Type | Opmerking |
|---|---|---|
| id, organization_id | | |
| location_id | BIGINT UNSIGNED | |
| floor_area_id | BIGINT UNSIGNED | FK `(organization_id, floor_area_id)` |
| name | VARCHAR(20) | "12", "T3", "Bar 1" — uniek per vestiging |
| seats | TINYINT UNSIGNED | Standaard aantal plaatsen |
| pos_x, pos_y, width, height | SMALLINT UNSIGNED NULL | Positie op een raster (voor een latere sleep-editor; nu optioneel) |
| sort_order, is_active, created_at, updated_at | | |

---

## 4. Bestellingen

### 4.1 `POS_orders`

| Kolom | Type | Opmerking |
|---|---|---|
| id | BIGINT UNSIGNED PK | intern |
| uuid | BINARY(16) UNIQUE | Aangemaakt door het toestel (UUIDv7) → idempotent, later offline |
| organization_id, location_id | | |
| business_date | DATE | Bedrijfsdag (zie D4: dag wisselt om bv. 05:00, niet om middernacht) |
| order_number | INT UNSIGNED | Volgnummer per vestiging per bedrijfsdag (1, 2, 3 …) voor keukenbon en KDS |
| order_type | VARCHAR(16) | `table`, `counter` (toog), `take_away` |
| service_mode | VARCHAR(16) | `eat_in` of `take_away` → bepaalt het btw-label |
| table_id | BIGINT UNSIGNED NULL | Bij `table` |
| open_table_id | berekende kolom | = table_id zolang status `open` → **UNIQUE**: max. 1 open bestelling per tafel |
| covers | TINYINT UNSIGNED NULL | Aantal gasten |
| status | VARCHAR(16) | `open`, `closed` (afgerekend, Sprint 4), `cancelled` |
| note | VARCHAR(200) NULL | |
| opened_by_user_id, opened_by_device_id | | |
| opened_at, closed_at, updated_at | DATETIME(3) | |

Unieke sleutels: `uuid`, `(location_id, business_date, order_number)`, `open_table_id`.

### 4.2 `POS_order_counters` — volgnummers zonder race

| Kolom | Type |
|---|---|
| location_id, business_date | PK |
| last_number | INT UNSIGNED |

Ophogen met `UPDATE … SET last_number = LAST_INSERT_ID(last_number + 1)` in dezelfde transactie.

### 4.3 `POS_order_sends` — één verzending (keukenbon) per afdeling

| Kolom | Type | Opmerking |
|---|---|---|
| id, organization_id | | |
| uuid | BINARY(16) UNIQUE | Idempotentiesleutel van het toestel (per druk op Versturen) |
| order_id | BIGINT UNSIGNED | |
| production_area_id | BIGINT UNSIGNED NULL | Bar, Keuken, … (NULL = geen bereiding, verschijnt op geen KDS) |
| sequence | SMALLINT UNSIGNED | 1e, 2e, … verzending van deze bestelling |
| course | TINYINT UNSIGNED NULL | Gang (1 voorgerecht, 2 hoofdgerecht, 3 dessert), zie D7 |
| status | VARCHAR(16) | `new`, `in_progress`, `ready`, `served` |
| sent_by_user_id, sent_by_device_id, sent_at | | |
| status_changed_at, status_changed_by_user_id | | |

Eén druk op Versturen = één `uuid` op het toestel; de server splitst per afdeling in meerdere
verzendingen (de idempotentiesleutel staat dan op de "batch", zie D6).

### 4.4 `POS_order_lines` — append-only

| Kolom | Type | Opmerking |
|---|---|---|
| id, organization_id | | |
| uuid | BINARY(16) UNIQUE | Van het toestel |
| order_id, send_id | | |
| variant_id | BIGINT UNSIGNED | Verwijzing naar de catalogus (Sprint 2) |
| product_name, variant_name | VARCHAR | **Momentopname** (de catalogus kan later wijzigen) |
| quantity | SMALLINT UNSIGNED | ≥ 1 |
| unit_price_cents | BIGINT | Prijs incl. btw op het moment van bestellen (vestigingsprijs, ter plaatse/meenemen) |
| modifiers_price_cents | BIGINT | Som van de meerprijzen per stuk |
| tax_label | CHAR(1) | A–D volgens `service_mode` |
| tax_rate_basis_points | SMALLINT UNSIGNED | Momentopname van het tarief |
| note | VARCHAR(120) NULL | "zonder ui", "allergie noten" |
| voided_at, voided_by_user_id, void_reason | | Annulering (nooit DELETE) |
| created_at | DATETIME(3) | |

Een verstuurde regel wordt **nooit gewijzigd of verwijderd**. Minder nodig? → de regel annuleren
(met reden) en eventueel een nieuwe regel versturen. Het btw-bedrag wordt definitief berekend bij
het afrekenen (Sprint 4), op basis van deze momentopnames.

### 4.5 `POS_order_line_modifiers`

| Kolom | Type |
|---|---|
| organization_id, line_id, modifier_id | samengestelde FK's |
| name | VARCHAR(60) — momentopname |
| price_delta_cents | BIGINT — momentopname |

### 4.6 `POS_order_events` — gebeurtenissen (polling-cursor en journaal)

| Kolom | Type | Opmerking |
|---|---|---|
| id | BIGINT UNSIGNED PK | Oplopend: **cursor voor KDS en tablets** |
| organization_id, location_id | | |
| order_id, send_id, line_id | NULL | waarop de gebeurtenis slaat |
| type | VARCHAR(32) | `order.opened`, `send.created`, `send.status`, `line.voided`, `order.moved`, `order.cancelled` |
| actor_user_id, actor_device_id | | |
| payload | JSON NULL | kleine, niet-gevoelige details |
| created_at | DATETIME(3) | |

Index `(location_id, id)`. Een KDS vraagt "alles na gebeurtenis 1234" — één snelle indexquery;
niets nieuws → `304 Not Modified`. Append-only; wordt in Sprint 4 aangevuld met de hashketen van
het financiële journaal.

---

## 5. Keuken- en barscherm (KDS)

- Een KDS-toestel (type `kds` uit Sprint 1) toont de verzendingen van **één of meer afdelingen**.
  Nieuwe kolom `POS_devices.production_area_ids` of koppeltabel `POS_device_production_areas` (D8).
- Kaartje per verzending: tafel/volgnummer, tijd sinds verzending, regels met aantal, variant,
  extra's, opmerking, en geannuleerde regels doorgestreept.
- Knoppen: **In bereiding** → **Klaar**. "Klaar" geeft een melding op de tablets van de bediening
  (via dezelfde gebeurtenissen-polling).
- Polling elke 3 s met `If-None-Match`; bij 503/508 (procesgrens) wacht het scherm langer.

---

## 6. Tafels op de kassa

- Overzicht per zone met kleur per status: **vrij**, **bezet** (open bestelling), **klaar om op te
  dienen** (een verzending staat op *klaar*). Bedrag en tijd sinds openen.
- **Tafel overzetten**: een open bestelling naar een vrije tafel (gebeurtenis `order.moved`).
- **Samenvoegen** van tafels en **splitsen**: Sprint 4 (hoort bij afrekenen).

---

## 7. Rechten (aanvulling)

| Recht | owner | manager | waiter | bar | kitchen |
|---|:-:|:-:|:-:|:-:|:-:|
| `orders.create` (bestellen en versturen, tafel overzetten) | ✔ | ✔ | ✔ | ✔ | |
| `orders.void` (verstuurde regel annuleren, bestelling annuleren) | ✔ | ✔ | | | |
| `kds.bump` (status op het keukenscherm wijzigen) | ✔ | ✔ | | ✔ | ✔ |
| `floor.manage` (zones en tafels beheren) | ✔ | ✔ | | | |

Annuleren door iemand zonder `orders.void`: de kassa vraagt om **managergoedkeuring** (een manager geeft
de eigen PIN in op hetzelfde toestel; beide personen komen in de audit) — zie D9.

---

## 8. Tweestapsverificatie (MFA)

### 8.1 Werking

- Standaard **TOTP** (RFC 6238): 6 cijfers, elke 30 s nieuw, met een app zoals Google
  Authenticator, Microsoft Authenticator, 1Password of de ingebouwde codes van iOS/macOS
  (Instellingen → Wachtwoorden).
- **Aanmelden in de back-office** = e-mail + wachtwoord → daarna de 6-cijferige code.
  Tot de code juist is, is de sessie "half aangemeld" en kan ze niets anders (5 minuten geldig).
- **Instellen**: QR-code scannen (of de sleutel overtikken), één code ter bevestiging ingeven,
  daarna krijg je **10 herstelcodes** (eenmalig te gebruiken als je toestel kwijt is). Ze worden één
  keer getoond; bewaar ze in je wachtwoordbeheerder.
- **Verplicht** voor iedereen met back-office-toegang (D10): wie zich aanmeldt zonder MFA, moet het
  eerst instellen voordat iets anders werkt.
- **Kassa-PIN valt niet onder MFA**: een gekoppeld toestel + PIN zijn al twee factoren (iets wat je
  hebt + iets wat je weet), en snel wisselen van medewerker moet mogelijk blijven.

### 8.2 Beveiliging

- Het TOTP-geheim wordt **versleuteld** opgeslagen (libsodium `secretbox`, sleutel afgeleid van
  `APP_KEY` met HKDF). Een gelekte database alleen is dus niet genoeg om codes te maken.
- Herstelcodes: alleen een hash (HMAC-SHA256 met `APP_KEY`) wordt bewaard.
- Elke code kan maar **één keer** gebruikt worden (bescherming tegen hergebruik); ±1 tijdstap
  speling (30 s) voor een licht afwijkende klok.
- Rate limiting: 5 foute codes per gebruiker per 15 minuten → 15 minuten blokkade + audit.
- Instellen, uitschakelen, herstelcode gebruikt, reset door een eigenaar: allemaal in de audit-log.
- **Kwijt + geen herstelcodes**: een eigenaar kan MFA van een manager resetten; voor de eigenaar
  zelf maakt een lokaal script SQL voor phpMyAdmin (zoals `reset-password.php`).

### 8.3 Tabellen

**`POS_user_mfa`**

| Kolom | Type | Opmerking |
|---|---|---|
| user_id | BIGINT UNSIGNED PK | FK `(organization_id, user_id)` |
| organization_id | | |
| secret_encrypted | VARBINARY(128) | nonce + versleuteld geheim |
| confirmed_at | DATETIME(3) NULL | NULL = instelling nog niet bevestigd |
| last_used_step | BIGINT UNSIGNED NULL | Laatst gebruikte tijdstap (geen hergebruik) |
| created_at, updated_at | | |

**`POS_user_recovery_codes`**

| Kolom | Type |
|---|---|
| id, organization_id, user_id | |
| code_hash | CHAR(64) UNIQUE |
| used_at | DATETIME(3) NULL |
| created_at | |

`APP_KEY` wordt hiermee nog belangrijker: zonder sleutel werken PIN's én MFA niet meer (herstel:
MFA opnieuw instellen via het resetscript). Dit komt in het stappenplan.

---

## 9. Capaciteit (4 PHP-processen)

| Verzoek | Frequentie | Kost |
|---|---|---|
| KDS-polling (2 schermen) | elke 3 s | 1 indexquery; meestal `304` |
| Tafeloverzicht (3 tablets) | elke 5 s, alleen als het scherm open is | 1–2 queries; `304` bij geen wijziging |
| Versturen | per bestelronde | 1 transactie, ~10–30 ms |

Geschat < 3 verzoeken/s met gemiddeld < 50 ms → ruim onder de grens. Een belastingstest op de
echte server hoort bij de afronding van deze sprint (D12).

---

## 10. Beslissingen die jouw akkoord vragen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| D1 | Wanneer komen regels op de server? | **Pas bij "Versturen"** (klad blijft op het toestel); verstuurde regels zijn definitief | Elke tik meteen opslaan (meer verzoeken, regels moeten verwijderbaar zijn) |
| D2 | Open bestellingen per tafel | **Maximaal één** (door de database afgedwongen) | Meerdere per tafel (bv. per persoon); kan later via splitsen in Sprint 4 |
| D3 | Toog en meenemen | **Bestelling zonder tafel** (`counter` / `take_away`) met volgnummer | Altijd een (virtuele) tafel |
| D4 | Bedrijfsdag | **Instelbaar wisseluur per vestiging, standaard 05:00** (een nacht na middernacht hoort bij de vorige dag) | Kalenderdag (middernacht) |
| D5 | Btw-moment | **Label en tarief als momentopname per regel bij bestellen**; definitieve btw-berekening bij afrekenen | Alles pas bij afrekenen bepalen |
| D6 | Dubbel versturen bij slechte verbinding | **UUID per druk op Versturen (idempotentie)** | Geen bescherming (risico op dubbele bonnen) |
| D7 | Gangen | **Optioneel gangnummer per verzending** ("eerst voorgerechten, hoofdgerecht later afroepen") | Geen gangen in Sprint 3 |
| D8 | Welke afdelingen toont een KDS? | **Per toestel instelbaar (één of meer afdelingen)** | Eén vaste afdeling per toestel |
| D9 | Annuleren zonder recht | **Managergoedkeuring met manager-PIN op hetzelfde toestel** | Alleen wie zelf het recht heeft |
| D10 | Wie moet MFA gebruiken? | **Iedereen met back-office-toegang (eigenaar én manager), verplicht** | Alleen eigenaars verplicht, managers optioneel |
| D11 | QR-code voor MFA | **Kleine PHP-bibliotheek die lokaal een SVG maakt (`chillerlan/php-qrcode`, MIT)** — eerste runtime-afhankelijkheid, met `composer audit` in CI | Geen QR: alleen de sleutel overtikken |
| D12 | Belastingstest | **Ja, op pos.omewiet.be buiten de openingsuren, met een script dat 5 toestellen nabootst** | Overslaan |

Daarnaast ter info (geen keuze): "browser 30 dagen onthouden" voor MFA bied ik **niet** aan;
de back-office-sessie blijft maximaal 12 uur geldig, daarna opnieuw wachtwoord + code.

---

## 11. Na goedkeuring (rest van Sprint 3)

1. **MFA eerst** (klein en onafhankelijk): migratie, TOTP met RFC 6238-testvectoren, versleuteling,
   herstelcodes, inlogstroom, instellen/uitschakelen/reset in `/beheer`, resetscript.
2. Migraties zaalplan, bestellingen, verzendingen, regels, gebeurtenissen, tellers, nieuwe rechten.
3. Module `Orders` en `Kds`: versturen (transactie + idempotentie), annuleren, overzetten, polling met cursor.
4. Schermen: tafeloverzicht en bestelscherm op `/kassa`, keukenscherm `/kds`, zaalplanbeheer in `/beheer`.
5. Tests: idempotentie (dubbel versturen), één open bestelling per tafel, volgnummers, bedrijfsdag
   rond 05:00, annuleren met/zonder recht, tenant-isolatie, KDS per afdeling, TOTP en herstelcodes,
   MFA-blokkade, sessie "half aangemeld" kan niets.
6. Update-kit met alleen de nieuwe migraties + stappenplan (inclusief MFA instellen bij de eerste
   aanmelding na de update).
