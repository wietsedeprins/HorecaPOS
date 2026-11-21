# Datamodelvoorstel Sprint 2 — catalogus (producten, prijzen, btw, extra's, allergenen)

- Status: **GOEDGEKEURD** (C1–C9 akkoord, 2026-11-21). Geïmplementeerd in de migraties `2026_11_21_000001`–`000006`.
- Datum: 2026-11-21
- Doelplatform: MariaDB 10.11 (one.com Beginner), InnoDB, utf8mb4_unicode_ci
- Alle tabellen met voorvoegsel `POS_`; conventies zoals in Sprint 1 (`docs/datamodel/sprint-1-voorstel.md` § 2):
  `BIGINT`-id's, `organization_id` + samengestelde foreign keys, UTC-tijden, geen harde deletes.

Elke keuze die jouw beslissing vraagt, staat in § 9 (C1–C9) met een aanbeveling.

**Geverifieerd op MariaDB 10.11** (wegwerpdatabase, 2026-11-21). De database weigert:
- een subcategorie onder een categorie van een andere zaak (samengestelde FK op zichzelf);
- een ongeldige kleur, `max_select < min_select`, een negatieve prijs, een dubbele PLU en btw-label `E`.

Meerdere varianten zonder PLU zijn wel toegestaan. Het opzoeken van het btw-percentage op
datum werkt ook over een (fictieve) tariefwijziging heen.

---

## 1. Doel van Sprint 2

1. De uitbater beheert in `/beheer` een **catalogus**: categorieën, producten, varianten
   (bv. glas/fles, klein/groot), prijzen en extra's (bv. cuisson, saus, extra kaas).
2. Elk product heeft een **btw-categorie voor ter plaatse en voor meenemen**; het juiste
   tarief wordt bij de verkoop op basis van de datum bepaald.
3. **Allergenen** (de 14 wettelijke EU-allergenen) per product en per extra.
4. Per vestiging kan een product **uitverkocht** gezet worden of een **andere prijs** krijgen.
5. Kassatoestellen kunnen de catalogus **goedkoop ophalen en cachen** (belangrijk met 4 PHP-processen).

Buiten scope: het kassascherm zelf (Sprint 3), menuformules/combo's, voorraad, productfoto's,
happy-hourprijzen, leeggoed/statiegeld.

---

## 2. Btw in de Belgische horeca (ontwerpkeuze)

- Belgische geregistreerde kassasystemen gebruiken **btw-labels**: **A = 21 %**, **B = 12 %**,
  **C = 6 %**, **D = 0 %**. We gebruiken dezelfde labels, zodat tickets later rechtstreeks op
  de GKS-vereisten aansluiten.
- Een product krijgt **twee labels**: één voor **ter plaatse** en één voor **meenemen**.
  Typische (te verifiëren) combinaties:

  | Soort | Ter plaatse | Meenemen |
  |---|---|---|
  | Maaltijd / gerecht | B (12 %) | C (6 %) |
  | Frisdrank, water, koffie | A (21 %) | C (6 %) |
  | Alcoholische drank | A (21 %) | A (21 %) |

- Het **percentage per label** staat in een tabel met geldigheidsperiode. Wijzigt de wet, dan
  voegen we een nieuwe rij toe met een nieuwe begindatum; oude tickets blijven correct.
- Prijzen zijn **inclusief btw** (consumentenprijs), in **eurocent**. Het btw-bedrag wordt bij
  de verkoop berekend en, samen met het toegepaste percentage, **op de ticketregel bewaard**
  (Sprint 3). Afrondingsregels (per regel of per ticket) worden nog geverifieerd met de
  GKS-specificatie (zie `COMPLIANCE.md`).
- **De tarieven moeten door je boekhouder bevestigd worden** vóór de kassa in gebruik gaat.

---

## 3. Overzicht (ERD)

```mermaid
erDiagram
    POS_tax_rates }o--|| TAX_LABEL : "label A-D"
    POS_organizations ||--o{ POS_categories : heeft
    POS_organizations ||--o{ POS_production_areas : heeft
    POS_categories ||--o{ POS_products : bevat
    POS_production_areas |o--o{ POS_products : "maakt (bar/keuken)"
    POS_products ||--|{ POS_product_variants : "verkocht als"
    POS_products ||--o{ POS_product_allergens : bevat
    POS_products ||--o{ POS_product_modifier_groups : biedt
    POS_modifier_groups ||--o{ POS_product_modifier_groups : "gekoppeld aan"
    POS_modifier_groups ||--|{ POS_modifiers : bevat
    POS_modifiers ||--o{ POS_modifier_allergens : bevat
    POS_product_variants ||--o{ POS_variant_location_settings : "per vestiging"
    POS_locations ||--o{ POS_variant_location_settings : "prijs/uitverkocht"
```

---

## 4. Tabellen

### 4.1 `POS_tax_rates` — btw-percentages per label (referentiedata, niet per klant)

| Kolom | Type | Opmerking |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| country_code | CHAR(2) | `BE` |
| label | CHAR(1) | `A`, `B`, `C`, `D` |
| rate_basis_points | SMALLINT UNSIGNED | 2100 = 21,00 % (geen floats) |
| valid_from | DATE | Begindatum (inclusief) |
| valid_until | DATE NULL | Einddatum (exclusief); NULL = lopend |
| description | VARCHAR(100) | bv. "Normaal tarief" |

Unieke sleutel: `(country_code, label, valid_from)`. CHECK: label `A`–`D`, percentage 0–10000.
Wordt gevuld via een migratie (A 21 %, B 12 %, C 6 %, D 0 %), niet via de back-office: een
tariefwijziging is een wetswijziging en hoort gecontroleerd en gedocumenteerd te gebeuren.

### 4.2 `POS_production_areas` — waar een product bereid wordt

| Kolom | Type | Opmerking |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| organization_id | BIGINT UNSIGNED | |
| name | VARCHAR(50) | bv. "Bar", "Keuken", "Dessert" |
| sort_order | SMALLINT | |
| is_active | TINYINT(1) | |
| created_at, updated_at | DATETIME(3) | |

Unieke sleutels: `(organization_id, name)`, `(organization_id, id)`.
Nodig voor Sprint 3 (keukenscherm per afdeling) en Sprint 5 (welke printer).

### 4.3 `POS_categories`

| Kolom | Type | Opmerking |
|---|---|---|
| id | BIGINT UNSIGNED PK | |
| organization_id | BIGINT UNSIGNED | |
| parent_id | BIGINT UNSIGNED NULL | Eén niveau subcategorie (bv. Dranken → Bieren); FK `(organization_id, parent_id)` |
| name | VARCHAR(60) | |
| color | CHAR(7) | Knopkleur op de kassa, `#RRGGBB` (CHECK) |
| sort_order | SMALLINT | |
| is_active | TINYINT(1) | |
| created_at, updated_at | DATETIME(3) | |

Unieke sleutel: `(organization_id, id)`. De code staat maximaal één niveau diepte toe.

### 4.4 `POS_products`

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED | nee | |
| category_id | BIGINT UNSIGNED | nee | FK `(organization_id, category_id)` |
| production_area_id | BIGINT UNSIGNED | ja | NULL = geen bereiding (bv. snoep aan de toog) |
| name | VARCHAR(100) | nee | Volledige naam ("Spaghetti bolognese") |
| button_label | VARCHAR(30) | ja | Korte naam op kassaknop/bon ("Spag. bolo") |
| description | VARCHAR(500) | ja | |
| tax_label_eat_in | CHAR(1) | nee | `A`–`D` |
| tax_label_take_away | CHAR(1) | nee | `A`–`D` |
| color | CHAR(7) | ja | NULL = kleur van de categorie |
| sort_order | SMALLINT | nee | |
| status | VARCHAR(16) | nee | `active`, `archived` |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutels: `(organization_id, id)`. Index: `(organization_id, category_id, status, sort_order)`.
Geen DELETE: een product dat ooit verkocht is, wordt **gearchiveerd** (tickets verwijzen ernaar).

### 4.5 `POS_product_variants` — het verkoopbare item met prijs

Elk product heeft **minstens één variant**. Bij een product zonder keuze is er één variant
zonder naam; de kassa toont dan geen keuzescherm (zie C1).

| Kolom | Type | Null | Opmerking |
|---|---|---|---|
| id | BIGINT UNSIGNED PK | | |
| organization_id | BIGINT UNSIGNED | nee | |
| product_id | BIGINT UNSIGNED | nee | FK `(organization_id, product_id)` |
| name | VARCHAR(40) | ja | "Glas", "Fles", "Groot"; NULL bij enige variant |
| price_cents | BIGINT | nee | Prijs **incl. btw**, ter plaatse. CHECK ≥ 0 |
| take_away_price_cents | BIGINT | ja | NULL = zelfde prijs als ter plaatse (C4) |
| plu | VARCHAR(20) | ja | Optionele code/barcode; uniek per organisatie |
| sort_order | SMALLINT | nee | |
| status | VARCHAR(16) | nee | `active`, `archived` |
| created_at, updated_at | DATETIME(3) | nee | |

Unieke sleutels: `(organization_id, id)`, `(organization_id, plu)`.
Prijswijzigingen komen in de audit-log (oude en nieuwe prijs). Een aparte prijshistoriek is
niet nodig: elke ticketregel bewaart later de prijs op het moment van verkoop.

### 4.6 `POS_variant_location_settings` — per vestiging

| Kolom | Type | Opmerking |
|---|---|---|
| organization_id | BIGINT UNSIGNED | |
| variant_id | BIGINT UNSIGNED | FK `(organization_id, variant_id)` |
| location_id | BIGINT UNSIGNED | FK `(organization_id, location_id)` |
| price_cents | BIGINT NULL | Afwijkende prijs voor deze vestiging; NULL = standaard |
| is_available | TINYINT(1) | 0 = **uitverkocht** (snel aan/uit vanaf de kassa) |
| updated_at | DATETIME(3) | |
| updated_by_user_id | BIGINT UNSIGNED NULL | |

PK: `(variant_id, location_id)`. Geen rij = standaardprijs en beschikbaar.

### 4.7 Extra's: `POS_modifier_groups`, `POS_modifiers`, `POS_product_modifier_groups`

**`POS_modifier_groups`** — een vraag of keuzelijst ("Cuisson", "Saus", "Extra's")

| Kolom | Type | Opmerking |
|---|---|---|
| id, organization_id | | |
| name | VARCHAR(60) | Interne naam ("Cuisson steak") |
| prompt | VARCHAR(60) NULL | Vraag op de kassa ("Hoe gebakken?") |
| min_select | TINYINT UNSIGNED | 0 = optioneel, 1 = verplicht één keuze |
| max_select | TINYINT UNSIGNED | 1 = één keuze, >1 = meerdere; CHECK `max ≥ min ≥ 0`, `max ≥ 1` |
| sort_order, is_active, created_at, updated_at | | |

**`POS_modifiers`** — de keuzes binnen een groep

| Kolom | Type | Opmerking |
|---|---|---|
| id, organization_id | | |
| group_id | BIGINT UNSIGNED | FK `(organization_id, group_id)` |
| name | VARCHAR(60) | "Saignant", "Extra kaas" |
| price_delta_cents | BIGINT | Meerprijs incl. btw (0 toegestaan; negatief niet, CHECK ≥ 0) |
| sort_order, status (`active`/`archived`), created_at, updated_at | | |

Btw van een extra = btw van het product waarbij het hoort (bijkomend bij de hoofdzaak).

**`POS_product_modifier_groups`** — welke groepen bij welk product

| Kolom | Type |
|---|---|
| organization_id, product_id, group_id | samengestelde FK's |
| sort_order | SMALLINT |

PK: `(product_id, group_id)`. Eén groep kan bij veel producten horen (bv. "Saus" bij alle frieten).

### 4.8 Allergenen: `POS_product_allergens`, `POS_modifier_allergens`

De lijst van **14 EU-allergenen** (verordening 1169/2011) staat in de code, net als de rechten:
`gluten`, `crustaceans`, `eggs`, `fish`, `peanuts`, `soy`, `milk`, `nuts`, `celery`,
`mustard`, `sesame`, `sulphites`, `lupin`, `molluscs` (met Nederlandse en Franse benamingen).

| Kolom | Type | Opmerking |
|---|---|---|
| organization_id, product_id (of modifier_id) | | samengestelde FK |
| allergen | VARCHAR(16) | code uit de lijst |
| level | VARCHAR(16) | `contains` (bevat) of `may_contain` (kan sporen bevatten) |

PK: `(product_id, allergen)` resp. `(modifier_id, allergen)`.
Een gekozen extra voegt zijn allergenen toe aan die van het product (bv. "extra kaas" → melk).

### 4.9 Catalogusversie voor toestellen

Nieuwe kolom **`POS_organizations.catalog_version INT UNSIGNED`** (+1 bij elke wijziging).
Toestellen halen de catalogus één keer op (`GET /api/v1/catalog`) en vragen daarna alleen
"is er iets veranderd?" met `If-None-Match`; het antwoord is dan `304 Not Modified` zonder
databasewerk behalve één kleine query. Dat spaart de 4 PHP-processen.

---

## 5. Rechten (aanvulling op de catalogus van Sprint 1)

| Recht | owner | manager | waiter | bar | kitchen |
|---|:-:|:-:|:-:|:-:|:-:|
| `catalog.manage` (producten, prijzen, extra's, allergenen, categorieën) | ✔ | ✔ | | | |
| `catalog.availability` (uitverkocht aan/uit vanaf de kassa) | ✔ | ✔ | | ✔ | ✔ |

Een migratie voegt deze rechten toe aan de bestaande standaardrollen van je zaak; eigen
aanpassingen aan rollen blijven behouden.

---

## 6. Schermen en API (na goedkeuring)

- `/beheer` → nieuw tabblad **Catalogus**: categorieën, producten (met varianten, prijzen,
  btw-labels, extra's, allergenen), extra-groepen, afdelingen (bar/keuken), uitverkocht per vestiging.
- API onder `/api/v1/catalog/...` (CRUD voor beheer) en `GET /api/v1/catalog` voor toestellen
  (alles in één antwoord, met `ETag`).
- Optioneel: **CSV-import** van een productlijst (handig voor de eerste invoer; zie C9).

---

## 7. Validatie en integriteit

- Bedragen altijd gehele eurocenten (`BIGINT`), nooit `DECIMAL`/`FLOAT` in de code.
- CHECK-constraints op labels (`A`–`D`), kleuren (`#RRGGBB`), statussen, `min/max_select`, prijzen ≥ 0.
- Samengestelde FK's: een product kan nooit in een categorie of afdeling van een andere zaak
  zitten, een extra-groep nooit bij een product van een andere zaak.
- Archiveren in plaats van verwijderen voor producten, varianten en extra's. Categorieën,
  afdelingen en extra-groepen zonder actieve inhoud mogen gedeactiveerd worden.
- Elke wijziging in de audit-log (`catalog.product.created`, `catalog.price.changed` met
  oud/nieuw bedrag, `catalog.availability.changed`, ...).

---

## 8. Wat later komt (en waarom het model het al toelaat)

| Later | Hoe het past |
|---|---|
| Kassascherm, bestellingen (Sprint 3) | Ticketregel verwijst naar `variant_id`, bewaart naam, prijs, btw-label en -percentage, gekozen extra's |
| Menuformules / combo's | Extra tabellen bovenop varianten; bestaande tabellen blijven |
| Happy hour / tijdsgebonden prijzen | Tabel met prijsregels per periode; `price_cents` blijft de basisprijs |
| Productfoto's | Kolom `image_path` + uploadmap in `storage/` (256 MB uploadlimiet volstaat) |
| Voorraad | Eigen module; koppeling op `variant_id` |
| Franstalige namen | Vertaaltabel per product/extra (kolommen blijven de standaardtaal) |

---

## 9. Beslissingen die jouw akkoord vragen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| C1 | Prijsmodel | **Elk product heeft minstens één variant; de prijs staat op de variant** (bestellingen verwijzen altijd naar een variant) | Prijs op het product, varianten optioneel: eenvoudiger voor wie geen varianten gebruikt, maar twee soorten verwijzingen in elke bestelling |
| C2 | Catalogus per zaak of per vestiging | **Eén catalogus per organisatie**, met per vestiging een afwijkende prijs en "uitverkocht" | Volledig aparte catalogus per vestiging |
| C3 | Btw | **Labels A/B/C/D zoals bij het GKS, percentages in een tabel met geldigheidsdatum, beheerd via migraties** | Btw-tarieven per zaak instelbaar in de back-office |
| C4 | Prijs meenemen | **Optionele aparte meeneemprijs per variant** (leeg = zelfde prijs) | Altijd dezelfde prijs |
| C5 | Afdelingen (bar/keuken) | **Tabel `POS_production_areas` per organisatie**, product kiest er één | Vaste waarden in de code |
| C6 | Allergenen | **14 EU-allergenen vast in de code, met "bevat" en "kan sporen bevatten", ook op extra's** | Vrije allergenenlijst per zaak |
| C7 | Rechten | **`catalog.manage` voor eigenaar en manager; `catalog.availability` ook voor bar en keuken** | Alleen eigenaar en manager |
| C8 | Productfoto's | **Niet in Sprint 2** (later, als de kassa ze toont) | Nu al uploaden |
| C9 | CSV-import van producten | **Ja, eenvoudige import (categorie, naam, variant, prijs, btw-labels) met voorbeeldbestand** | Alleen handmatige invoer |

Bijkomend te bevestigen (geen keuze, wel controle): de **btw-tarieven en de combinaties
ter plaatse/meenemen** in § 2, bij voorkeur door je boekhouder.

---

## 10. Na goedkeuring (rest van Sprint 2)

1. Migraties (allemaal met `POS_`): btw-tarieven, afdelingen, categorieën, producten, varianten,
   instellingen per vestiging, extra's, allergenen, `catalog_version`, nieuwe rechten.
2. Module `Catalog`: repositories, services met autorisatie en audit, API, prijslogica
   (welke prijs en welk btw-percentage gelden voor een variant, vestiging, datum, ter
   plaatse of meenemen), `ETag`-cache voor toestellen.
3. Tabblad **Catalogus** in `/beheer`; uitverkocht-knop op de kassa (voorbereiding Sprint 3).
4. Tests: btw-berekening per datum en label, prijsresolutie per vestiging, tenant-isolatie,
   rechten, archiveren, `304`-antwoorden, CSV-import met foute regels.
5. Nieuwe installatiekit met alleen de **nieuwe** migraties (`01-migraties-sprint-2.sql`) en een
   stappenplan om bij te werken zonder de bestaande gegevens te raken.
