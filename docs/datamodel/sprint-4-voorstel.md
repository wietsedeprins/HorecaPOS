# Datamodelvoorstel Sprint 4 — afrekenen, kassalade, rapporten en financieel journaal

- Status: **GOEDGEKEURD** (2026-11-21): E1–E12 en E14 volgens aanbeveling; **E13 gewijzigd: bonbreedte 58 mm**.
- Antwoorden uitbater (voorlopig, boekhouder volgt): GKS-plicht nog niet van toepassing; alle
  producten voorlopig op btw 0 % (label D); fooi voorlopig volledig los van de fiscale regels;
  cash-afronding op 5 cent klopt.
- Datum: 2026-11-21
- Conventies zoals Sprint 1–3: voorvoegsel `POS_`, `organization_id` + samengestelde FK's,
  bedragen in eurocent (incl. btw), UTC-tijden, append-only voor alles wat financieel is.

Beslissingen staan in § 11 (E1–E14) met een aanbeveling.

**Geverifieerd op MariaDB 10.11** (wegwerpdatabase): maximaal één open kassalade per toestel
(door de database afgedwongen) en een hashketen die een stille wijziging van een eerder ticket
meteen aantoont ("BREUK bij seq 3").

---

## 1. Wettelijk kader — wat er veranderd is (onderzocht op 2026-11-21)

> Geen juridisch advies; alles hieronder moet je boekhouder bevestigen.

- **GKS 2.0** (nieuw geregistreerd kassasysteem): verplicht vanaf **1 juli 2026** voor horecazaken
  die onder de GKS-plicht vallen; bestaande kassa's schakelen gefaseerd over (afhankelijk van de
  aankoopdatum van de huidige kassa: uiterlijk 1 juli 2027, 1 juli 2028 of 1 januari 2029).
- In GKS 2.0 **berekent de fiscale datamodule (FDM) de btw**, niet meer de kassa; de FDM is via
  internet verbonden met de cloud van de FOD Financiën en elk btw-kasticket krijgt een **QR-code**.
- **Zowel de kassasoftware als de FDM moeten GKS 2.0-gecertificeerd zijn.** Er bestaan
  certificatiedocumenten voor POS en FDM en een API "FDM – FinCloud" (geregistreerdkassasysteem.be).
- **Btw 2026**: bronnen spreken elkaar tegen over wijzigingen per 1 maart 2026 (o.a. meeneemmaaltijden
  6 % → 12 % en niet-alcoholische dranken ter plaatse 21 % → 12 %, volgens andere bronnen uitgesteld).
  Ons model vangt dit op (labels per product + tarieven met datum), maar **welk label bij welk product
  hoort, moet je boekhouder nu vastleggen**.

**Gevolg voor HorecaPOS**: zolang HorecaPOS niet zelf GKS 2.0-gecertificeerd is en niet gekoppeld
is aan een gecertificeerde FDM, mag het **niet als wettelijke kassa** gebruikt worden in een
GKS-plichtige zaak. Sprint 4 bouwt het afrekenen zó dat een FDM later kan aansluiten (§ 8), en
zet tot dan op elk ticket duidelijk **"GEEN GELDIG BTW-KASTICKET"**.

---

## 2. Doel van Sprint 4

1. **Rekening** tonen (pro forma) en **afrekenen**: cash (met wisselgeld en afronding op 5 cent),
   kaart (losse terminal, handmatig bevestigd), bon/voucher, overige.
2. **Splitsen** per product (aparte tickets) en **gedeeld betalen** (meerdere betalingen op één ticket).
3. **Tafels samenvoegen**: één ticket voor meerdere bestellingen.
4. **Kortingen** op regel of ticket (% of bedrag), met reden en managergoedkeuring.
5. **Kassalade**: openen met wisselgeld, stortingen/opnames met reden, sluiten met telling en verschil.
6. **X-rapport** (tussentijds) en **Z-rapport** (dagafsluiting, doorlopend genummerd, onveranderlijk).
7. **Terugbetaling** (creditticket) met verwijzing naar het oorspronkelijke ticket.
8. **Financieel journaal** met hashketen: elke ticket-, lade- en rapportgebeurtenis, onwijzigbaar.

Buiten scope: betaalterminalkoppeling (Sprint 7), bonprinter (Sprint 5), GKS-certificering (eigen traject).

---

## 3. Afrekenstroom

```
Tafel 3 (open bestelling)
  ├─ "Rekening"  → pro-forma-ticket (genummerd, in journaal; geen betaling)      [GKS-stijl]
  ├─ "Afrekenen" → kies regels (alles / selectie = splitsen) + eventuele korting
  │                → betalingen toevoegen tot het saldo 0 is (cash/kaart/bon, fooi apart)
  │                → ticket uitgegeven: nummer, btw per label, betalingen, journaal, lade
  └─ alle regels betaald → bestelling gesloten → tafel vrij
```

Wat al verstuurd en niet geannuleerd is, moet afgerekend worden; een bestelling kan pas sluiten
als elke regel volledig betaald (of geannuleerd) is.

---

## 4. Tickets

### 4.1 `POS_tickets`

| Kolom | Type | Opmerking |
|---|---|---|
| id, uuid (BINARY(16), idempotentie), organization_id, location_id | | |
| business_date | DATE | Bedrijfsdag (zelfde regel als bestellingen) |
| ticket_type | VARCHAR(16) | `sale`, `refund`, `proforma` |
| number | INT UNSIGNED | **Doorlopend per vestiging en type, zonder gaten** |
| refund_of_ticket_id | NULL | Bij terugbetaling |
| gross_cents, discount_cents, tip_cents, rounding_cents | BIGINT | Totaal incl. btw, korting, fooi, cash-afronding |
| cash_session_id | NULL | Kassalade waarin de betaling viel |
| issued_by_user_id, issued_by_device_id, issued_at | | |
| fiscal_mode | VARCHAR(16) | `none` (geen GKS) of later `gks2` |
| fiscal_reference, fiscal_signature, fiscal_qr | NULL | Ingevuld door een gecertificeerde FDM (§ 8) |

Uniek: `uuid`, `(location_id, ticket_type, number)`. Nooit UPDATE of DELETE na uitgifte.

### 4.2 `POS_ticket_lines`

| Kolom | Opmerking |
|---|---|
| ticket_id, order_line_id | Welke bestelregel (en dus welke bestelling) |
| quantity | Deel van de regel (splitsen: 2 van de 4 pintjes) |
| product_name, variant_name, modifiers_text | Momentopname |
| unit_gross_cents, line_gross_cents, discount_cents | |
| tax_label, tax_rate_basis_points | Overgenomen van de bestelregel |

Een bestelregel is betaald als de som van de verkochte hoeveelheden (min terugbetalingen) gelijk
is aan de bestelde hoeveelheid. Daarmee kan één ticket regels uit **meerdere bestellingen** bevatten
(samenvoegen) en één bestelling over **meerdere tickets** verdeeld worden (splitsen).

### 4.3 `POS_ticket_vat` — btw-overzicht per label

| label | rate_basis_points | gross_cents | net_cents | vat_cents |

Btw per label op ticketniveau: `round(bruto × tarief / (1 + tarief))`, half naar boven (zie E10).
Een ticketkorting wordt naar rato over de labels verdeeld (grootste rest krijgt de restcent).

### 4.4 `POS_ticket_payments`

| Kolom | Opmerking |
|---|---|
| method | `cash`, `card`, `voucher`, `other` |
| amount_cents | Bedrag dat op het ticket wordt toegerekend |
| tendered_cents, change_cents | Cash: gegeven en terug |
| tip_cents | Fooi (buiten omzet en btw — te bevestigen) |
| reference | Bv. laatste 4 cijfers / terminalticketnummer (nooit volledige kaartgegevens) |

---

## 5. Kassalade (`POS_cash_sessions`, `POS_cash_movements`)

- Eén open lade per toestel (database-sleutel, zoals bij tafels). Openen met **beginsaldo**.
- Bewegingen: `opening_float`, `cash_sale`, `cash_refund`, `paid_in`, `paid_out`, `closing_count` —
  met reden en wie; append-only.
- Sluiten: getelde kas ingeven (per munt/biljet of totaal) → **verwacht vs. geteld → verschil**,
  in het journaal en in het Z-rapport.
- Lade zonder verkoop openen (bv. wisselgeld) = beweging + audit, recht `cash.drawer`.

---

## 6. Rapporten

- **X-rapport**: momentopname van de lopende bedrijfsdag (omzet per btw-label, per betaalwijze,
  kortingen, annuleringen, terugbetalingen, fooien, lades); verandert niets.
- **Z-rapport** (`POS_z_reports`): sluit de bedrijfsdag af per vestiging, **doorlopend genummerd**,
  met dezelfde totalen + tellers (eerste/laatste ticketnummer), opgeslagen als onveranderlijke
  momentopname en in het journaal. Na een Z kunnen op die bedrijfsdag geen tickets meer bijkomen.
  Voorwaarden: geen open lades, geen open bestellingen van die dag (of bewust overgedragen).

---

## 7. Financieel journaal (`POS_fiscal_journal`)

| Kolom | Opmerking |
|---|---|
| location_id, seq | Doorlopend per vestiging, zonder gaten (uniek) |
| type | `ticket.sale`, `ticket.refund`, `ticket.proforma`, `drawer.opened`, `drawer.movement`, `drawer.closed`, `report.z`, … |
| payload | Canonieke JSON van de gebeurtenis (bedragen, labels, nummers) |
| prev_hash, hash | `hash = SHA-256(prev_hash | vestiging | seq | type | payload)` |
| created_at | |

Een **controle in beheer** herberekent de keten en toont "intact" of de eerste breuk. Samen met
dagelijkse/wekelijkse exports maakt dit stille manipulatie aantoonbaar — ook als iemand
rechtstreeks in phpMyAdmin iets zou aanpassen.

---

## 8. Voorbereiding GKS 2.0 (`FiscalDevice`)

- In de code komt een interface `FiscalDevice` met één implementatie nu: **`NoFiscalDevice`**
  (modus `none`): btw berekent HorecaPOS zelf, en elk ticket vermeldt **"GEEN GELDIG BTW-KASTICKET —
  HorecaPOS is (nog) niet GKS-gecertificeerd"**.
- Later: een adapter voor een **gecertificeerde FDM** (volgens hun API; uitgaand HTTPS is
  toegestaan op one.com). Die geeft btw-bedragen, handtekening en QR-code terug, die we in de
  ticketvelden `fiscal_*` opslaan en tonen.
- Per vestiging een instelling `fiscal_mode`; overschakelen naar `gks2` kan pas na certificering.
- **Certificering van HorecaPOS** is een apart traject (specificaties FOD, test door een erkend
  labo, kosten en doorlooptijd) — zie E1.

---

## 9. Rechten (aanvulling)

| Recht | owner | manager | waiter | bar | kitchen |
|---|:-:|:-:|:-:|:-:|:-:|
| `payments.take` (rekening, afrekenen, splitsen, samenvoegen) | ✔ | ✔ | ✔ | ✔ | |
| `orders.discount` (korting zonder goedkeuring) | ✔ | ✔ | | | |
| `payments.refund` (terugbetaling) | ✔ | ✔ | | | |
| `cash.drawer` (lade openen/sluiten, storten/opnemen, openen zonder verkoop) | ✔ | ✔ | | ✔ | |
| `reports.view` (X-rapport, overzichten) | ✔ | ✔ | | | |
| `reports.close_day` (Z-rapport) | ✔ | ✔ | | | |

Korting of terugbetaling door iemand zonder recht: **managergoedkeuring met PIN** (zoals annuleren).

---

## 10. Schermen

- **Kassa/tablet**: knop **Rekening** en **Afrekenen** in de bestelling; afrekenscherm met
  regelselectie (splitsen), korting, betaalknoppen (cash met snelbedragen en wisselgeld, kaart,
  bon), "gelijk verdelen over N personen" (meerdere betalingen), ticket tonen/afdrukken.
  Lade openen/sluiten op het toestel; tafels samenvoegen.
- **Ticket**: schermweergave + afdrukken via de browser (58 mm-bonopmaak) tot de bonprinter er is.
- **Beheer**: tickets zoeken en bekijken, X/Z-rapporten, Z-rapport afdrukken/exporteren (CSV),
  journaalcontrole.

---

## 11. Beslissingen die jouw akkoord vragen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| E1 | GKS | **Nu modus `none` met vermelding "geen geldig btw-kasticket"; `FiscalDevice`-interface klaar voor een gecertificeerde FDM; certificering als apart traject na Sprint 5** | Nu al een FDM-leverancier kiezen en certificering starten |
| E2 | Rekening tonen | **Pro-forma als genummerd tickettype, in het journaal** (GKS-stijl) | Gewoon een overzicht zonder registratie |
| E3 | Splitsen | **Per product in aparte tickets + meerdere betalingen op één ticket ("gelijk verdelen")** | Alleen meerdere betalingen |
| E4 | Samenvoegen | **Eén ticket mag regels van meerdere bestellingen bevatten** | Regels fysiek naar één bestelling verplaatsen |
| E5 | Korting | **Op regel of ticket, % of bedrag, reden verplicht; zonder `orders.discount` managergoedkeuring** | Vrije korting voor iedereen |
| E6 | Betaalwijzen | **Cash, kaart (losse terminal, handmatig), bon/voucher, overige** — vaste lijst | Zelf instelbare lijst |
| E7 | Fooi | **Apart per betaling, buiten omzet en btw, apart in rapporten** (fiscale behandeling bevestigen) | Fooi als gewone regel |
| E8 | Kassalade | **Eén lade per kassatoestel; afrekenen op dat toestel vereist een open lade** | Lade los van toestellen / optioneel |
| E9 | Cash-afronding | **Totaal bij cashbetaling afronden op 5 cent** (Belgische regel, te bevestigen); kaart niet afronden | Niet afronden |
| E10 | Btw-berekening | **Per btw-label op ticketniveau** (in modus `none`); in GKS-modus neemt de FDM over | Per regel |
| E11 | Z-rapport | **Per vestiging per bedrijfsdag, doorlopend genummerd, onveranderlijk; vereist gesloten lades en afgewerkte bestellingen** | Z per lade |
| E12 | Journaal | **SHA-256-hashketen per vestiging + controle in beheer** | Alleen append-only zonder hashketen |
| E13 | Ticket tonen | ~~80 mm~~ → **Scherm + afdrukken via browser, 58 mm** (goedgekeurd), tot de bonprinter (Sprint 5) | Wachten op Sprint 5 |
| E14 | Terugbetaling | **Creditticket met verwijzing, volledig of per regel, recht `payments.refund` of managergoedkeuring; cash via de lade** | Alleen volledige terugbetaling |

**Ter bevestiging door de boekhouder (geen keuze voor mij):** GKS-plicht en overgangsdatum van je
zaak, btw-label per productsoort na de hervorming van 2026, behandeling van fooien, cash-afronding.

---

## 12. Na goedkeuring

1. Migraties: tickets, ticketregels, btw, betalingen, tellers, lades, bewegingen, Z-rapporten,
   journaal, `fiscal_mode` per vestiging, nieuwe rechten.
2. Modules `Payments`/`Cash`/`Reports`/`Fiscal`: afrekenen (idempotent, transactie), btw-verdeling,
   kortingen, afronding, lades, X/Z, journaal + controle, `NoFiscalDevice`.
3. Schermen kassa (afrekenen, splitsen, samenvoegen, lade, ticket) en beheer (tickets, rapporten, journaal).
4. Tests: btw-verdeling en restcenten, afronding, splitsen/samenvoegen tot de cent, nummering zonder
   gaten (ook bij gelijktijdig afrekenen), hashketen en manipulatiedetectie, Z blokkeert nadien,
   terugbetaling, rechten/goedkeuring, tenant-isolatie, upgradepad 1→4.
5. Update-kit met alleen de nieuwe migraties + stappenplan.

---

## Bronnen (geraadpleegd 2026-11-21)

- [GKS 2.0 verplicht vanaf 1 juli 2026 — geregistreerdkassasysteem.be](https://www.geregistreerdkassasysteem.be/nl/nieuws/het-nieuw-geregistreerd-kassasysteem-gks-20-wordt-verplicht-vanaf-1-juli-2026)
- [GKS 2.0 — geregistreerdkassasysteem.be](https://www.geregistreerdkassasysteem.be/nl/gks-20-1)
- [GKS 2.0 horeca: deadlines 2027 tot 2029 — Huis van de Horeca](https://www.huisvandehoreca.be/nl/kenniscentrum/blog/geregistreerd-kassasysteem-gks-horeca)
- [GKS 2.0: de witte kassa vernieuwt — Blog ITAA](https://www.blogitaa.be/2026/07/06/gks-2-0-de-witte-kassa-vernieuwt/)
- [Detailbeschrijving FDM (2024) — geregistreerdkassasysteem.be](https://www.geregistreerdkassasysteem.be/sites/default/files/public/content/download/files/DETAILBESCHRIJVING_FDM_NL_v1.0_20240805.pdf)
- [Nieuwe btw-tarieven vanaf 1 maart 2026 — DE&P](https://www.denp.be/nieuws/nieuwe-btw-tarieven-vanaf-1-maart-2026-herbekijk-nu-jouw-prijszetting)
- [Btw-wijzigingen vanaf 1 maart 2026 voor horeca — Meesters](https://www.meesters.be/nieuws/btw-wijzigingen-vanaf-1-maart-2026-voor-horeca-hotels-en-vrijetijdsbesteding)
- [BTW-hervorming maart 2026 — btw-calculator.be](https://btw-calculator.be/blog/btw-hervorming-maart-2026-alle-wijzigingen)
