# Datamodelvoorstel Sprint 5: printen (keukenbonnen, kastickets, kassalade)

- Status: **GOEDGEKEURD** (2026-11-22): F1–F13 volgens aanbeveling.
- Inventaris van de uitbater: 
  - Epson **TM-P20**, via wifi, 58 mm, geen snijder, vaste IP-adressen;
  - een pc die altijd aan staat;
  - een kassalade "aan de kassa".
- Uitwerking van F1:
  - bridge met twee leveringen: TCP 9100 (`raw`) en Epson ePOS-Print (`epos`);
  - geen cloud-driver (de TM-P20 ondersteunt geen Server Direct Print/CloudPRNT);
  - migratie `2026_11_22_000001`.
- Datum: 2026-11-21.
- Conventies blijven zoals in Sprint 1–4:
  - voorvoegsel `POS_`;
  - `organization_id` met samengestelde FK's;
  - UTC-tijden;
  - geen geheimen in de database (alleen hashes).
- Beslissingen: § 10 (F1–F13), telkens met een aanbeveling.
- **Wat ik van jou nodig heb vóór de bouw: § 1 (welke printers je hebt).**

---

## 1. Eerst: inventaris (bepaalt welke "driver" we eerst bouwen)

| # | Vraag | Waarom |
|---|---|---|
| 1 | Merk en **exact model** van elke printer (kassa, bar, keuken). Bv. "Epson TM-m30III", "Star TSP143IV", "Epson TM-T20III". | Sommige modellen halen zelf jobs op (§ 3B), andere hebben een lokaal toestel nodig (§ 3A). |
| 2 | Aansluiting: netwerkkabel, wifi, USB of Bluetooth? | USB/Bluetooth werkt alleen via een lokaal toestel. |
| 3 | Papierbreedte (58 of 80 mm) per printer, en een snijder ja/nee. | Opmaak (32 of 48 tekens per regel), knippen. |
| 4 | Is er een **kassalade**, en aan welke printer hangt ze (RJ11-kabel)? | De lade gaat open via de printer. |
| 5 | Staat er in de zaak een toestel dat **altijd aan** is (pc, Mac mini, Raspberry Pi)? | Nodig voor § 3A. |
| 6 | Hebben de printers een vast IP-adres (of een DHCP-reservatie in de router)? | § 3A stuurt naar een IP-adres. |
| 7 | Nog geen printers, of overweeg je nieuwe? | Dan raad ik een model aan dat zelf jobs ophaalt (§ 3B): geen extra toestel. |

---

## 2. Het probleem

HorecaPOS draait bij one.com, de printers staan in het netwerk van de zaak. De webserver kan de
printers niet bereiken, en dat mag ook niet (geen poorten openzetten). **Iets in de zaak moet de
jobs ophalen**: de printer zelf (§ 3B) of een klein programma op een lokaal toestel (§ 3A). Daarnaast
blijft de bestaande optie bestaan: afdrukken vanuit de browser (§ 3C).

Alle drie werken met **uitgaande HTTPS-verzoeken naar pos.omewiet.be**. Dat past bij de hosting:
- geen achtergrondprocessen, geen cron en geen WebSocket op de server;
- de printer of het lokale programma vraagt elke paar seconden "is er iets voor mij?".

## 3. Drie manieren om te printen ("drivers")

### A. Lokale print-bridge, voor bestaande netwerkprinters (ESC/POS, poort 9100)

- Eén klein programma op een toestel in de zaak haalt de jobs van **alle** printers op. Elke 2 s
  vraagt het één keer, voor alle printers samen.
- Het stuurt de bytes naar elke printer via TCP 9100 en meldt daarna "gelukt" of "fout".
- Het werkt met bijna elke bonprinter (Epson TM-, Star in ESC/POS-modus, Bixolon, enz.).
- **Techniek (F3):**
  - één PHP-bestand zonder extra pakketten;
  - draait op een Raspberry Pi, Linux, Mac of Windows waarop PHP staat;
  - start automatisch bij het opstarten (systemd of launchd);
  - meldt zich aan met een koppelcode, zoals een tablet.

### B. Printers die zelf jobs ophalen (geen extra toestel)

- **Star CloudPRNT** (bv. mC-Print3, TSP143IV): de printer stuurt elke paar seconden een
  "poll" naar onze URL, haalt de job op en bevestigt die.
- **Epson Server Direct Print** (bv. TM-m30III, TM-T88VII): de printer vraagt periodiek onze
  URL en krijgt een ePOS-Print-XML-document terug.
- Elke printer krijgt een **eigen geheim**. In de database staat alleen de hash.

### C. Browser (bestaat al, blijft als terugvaloptie)

Het printvenster van de tablet of kassa, voor 58 of 80 mm. Handig als er (nog) geen bonprinter is.

## 4. Wat wordt er geprint?

| Soort | Wanneer | Waar |
|---|---|---|
| **Keukenbon / barbon** | Automatisch bij **Versturen**, per afdeling en gang. Er komt één bon per verzending, zoals op het keukenscherm. | Printer van de afdeling (Bar, Keuken). Per afdeling kies je: alleen scherm, alleen printer, of beide (F4). |
| **Annulering** | Als een verstuurde regel geannuleerd wordt. | Zelfde printer, met **ANNULERING** in groot. |
| **Kasticket / creditticket / pro forma** | Op verzoek (knop) of automatisch na afrekenen, instelbaar per toestel (F5). | Bonprinter van het toestel. |
| **X- en Z-rapport** | Knop **Afdrukken**. | Bonprinter van het toestel. |
| **Kassalade openen** | Bij een cashbetaling of cashterugbetaling, en bij **Lade openen zonder verkoop** (F6). | De printer waaraan de lade hangt. |
| **Herdruk** | Knop bij een ticket of keukenbon. | Met **KOPIE** bovenaan; herdrukken staan in de audit-log. |

## 5. Opmaak

- **De server maakt de printbytes** (F2), niet de bridge en niet de browser. Zo staat de opmaak op
  één plaats, is ze testbaar, en blijft de bridge een eenvoudige doorgeefluik.
- Per printer een profiel:
  - papier 58 mm = 32 tekens, 80 mm = 48 tekens;
  - tekenset met €-teken (CP858);
  - snijder ja/nee;
  - lade ja/nee.
- **Keukenbon**:
  - tafel en bestelnummer in dubbele grootte, tijd, gang, afdeling;
  - regels groot, extra's en opmerkingen eronder;
  - "Bediend door";
  - jobnummer onderaan.
- **Kasticket**: dezelfde inhoud als de huidige 58 mm-schermbon, met "GEEN GELDIG
  BTW-KASTICKET" zolang er geen GKS-certificering is. Een logo komt later (F13).

## 6. Betrouwbaarheid

- **Minstens één keer geprint** (F7):
  - een job wordt "geclaimd" met een termijn van 30 s;
  - komt er geen bevestiging, dan gaat hij terug in de wachtrij;
  - bij twijfel drukt de printer liever een tweede keer dan niet.
  - Elke bon draagt een **jobnummer**, zodat een dubbele bon herkenbaar is.
- **Printer offline** (F8):
  - de kassa en het keukenscherm tonen "Printer Keuken reageert niet" (laatst gezien > 30 s);
  - na 2 minuten zonder succes gaat de job naar een **reserveprinter**, als die ingesteld is;
  - anders blijft hij wachten, met een knop **Opnieuw** en een knop om naar een andere printer te sturen.
- Het keukenscherm blijft gewoon werken, ook als de printer stuk is.

## 7. Datamodel

### `POS_printers`

| Kolom | Opmerking |
|---|---|
| id, organization_id, location_id, name | Bv. "Bonprinter toog" |
| driver | `bridge`, `star_cloudprnt`, `epson_sdp` |
| paper_width_mm | 58 of 80 |
| has_cutter, has_drawer | |
| address | Alleen bij `bridge`: IP:poort in het lokale netwerk (bv. 192.168.1.50:9100) |
| bridge_device_id | Welke bridge deze printer bedient (een toestel van het nieuwe type `print_bridge`) |
| secret_hash | Alleen bij een cloudprinter: hash van het printergeheim |
| fallback_printer_id | Reserveprinter (optioneel) |
| last_seen_at, last_status | Voor "printer reageert niet" |
| is_active | |

### `POS_print_routes`

- `production_area_id` → printer, met de modus `screen`, `printer` of `both`.
- `device_id` → bonprinter van dat toestel, met de instelling "ticket automatisch afdrukken" (ja/nee).

### `POS_print_jobs`

| Kolom | Opmerking |
|---|---|
| id, uuid, organization_id, location_id, printer_id | |
| type | `kitchen`, `void`, `receipt`, `report`, `drawer` |
| source_type, source_id | Bv. `order_send` 12, `ticket` 40, `z_report` 3 |
| is_copy | Herdruk |
| content | De printbytes (base64) of ePOS-XML, gemaakt bij het aanmaken van de job |
| status | `pending`, `claimed`, `printed`, `failed`, `cancelled` |
| attempts, claimed_until, claimed_by, printed_at, error | |
| created_by_user_id, created_at | |

- Index op (printer_id, status) voor het ophalen.
- Afgedrukte jobs worden na 14 dagen opgeruimd (F11). Er is geen cron: dat gebeurt af en toe
  tijdens een gewoon verzoek, zoals het opruimen van de logboeken nu al.

### Rechten (F12)

- **`printers.manage`** (eigenaar, manager): printers en routes beheren, een bridge koppelen.
- Herdrukken kan met de bestaande rechten:
  - `payments.take` voor tickets;
  - `orders.create` voor keukenbonnen;
  - `reports.view` voor rapporten.

## 8. Belasting op de hosting

Vandaag zit een drukke dienst op ±1,3 verzoeken/s; de veilige grens is ±3 verzoeken/s per IP.

| Bron | Ritme | Extra verzoeken/s |
|---|---|---|
| Eén bridge (voor alle printers samen) | Elke 2 s | +0,5 |
| Of: drie cloudprinters | Elk om de 5 s | +0,6 |

Beide opties blijven onder de veilige grens. De bridge en de printers wachten automatisch langer
als de hosting vraagt om te wachten (429).

## 9. Testen

- **ESC/POS-uitvoer**: "gouden" bytevergelijkingen per bon en per papierbreedte (32/48 tekens),
  plus het €-teken en de snijder.
- **Bridge**: getest tegen een **nep-printer** (een lokaal TCP-programma dat de bytes opslaat),
  inclusief printer offline, time-out, opnieuw proberen en dubbele bevestiging.
- **CloudPRNT / Server Direct Print**: protocoltests volgens de specificaties van Star en Epson.
- **Niet hier testbaar**: echte printers. Na installatie volgt een testbon per printer, uitgevoerd
  door jou.

## 10. Beslissingen die jouw akkoord vragen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| F1 | Welke drivers eerst | **Bridge voor ESC/POS-netwerkprinters + de cloud-driver die bij jouw printers past** (na § 1); browser blijft | Alle drivers tegelijk |
| F2 | Waar ontstaat de opmaak | **Op de server** (printbytes per printerprofiel) | In de bridge |
| F3 | Bridge-techniek | **Eén PHP-bestand**, op een Raspberry Pi of een pc die altijd aan staat | Een programma (Go) zonder PHP |
| F4 | Keuken: scherm of printer | **Instelbaar per afdeling: scherm, printer of beide** | Altijd beide |
| F5 | Kasticket | **Per toestel: "automatisch afdrukken" aan of uit (standaard uit, knop Afdrukken)** | Altijd afdrukken |
| F6 | Kassalade | **Gaat open bij cash (betaling en terugbetaling) en bij "openen zonder verkoop"**, met audit | Alleen met een knop |
| F7 | Zekerheid | **Minstens één keer geprint, met jobnummer op de bon** | Hoogstens één keer (risico op een gemiste bon) |
| F8 | Printer offline | **Melding op kassa en keukenscherm; na 2 min naar de reserveprinter; knop Opnieuw** | Alleen melden |
| F9 | Aanmelding | **Bridge = toestel met koppelcode; cloudprinter = eigen geheim (hash)** | Eén gedeelde sleutel |
| F10 | Ritme | **Bridge elke 2 s, cloudprinter elke 5 s** | Sneller of trager |
| F11 | Bewaren | **Afgedrukte jobs 14 dagen**, de rest blijft in tickets en het journaal | 90 dagen |
| F12 | Rechten | **`printers.manage` voor eigenaar en manager**; herdruk met de bestaande rechten | Apart herdrukrecht |
| F13 | Logo | **Later**; nu een tekstkop (naam, adres, btw-nummer) | Logo nu al |

## Bronnen (geraadpleegd 2026-11-21)

- [Star CloudPRNT Protocol Guide (v2.5.2)](https://star-m.jp/products/s_print/sdk/StarCloudPRNT/manual/en/protocol-guide.html)
- [Star CloudPRNT: HTTP-methodes](https://star-m.jp/products/s_print/sdk/StarCloudPRNT/manual/en/protocol-reference/http-method-reference/index.html)
- [Epson ePOS-Print XML-referentie](https://download4.epson.biz/sec_pubs/pos/reference_en/epos_print/index.html)
- [Odoo-documentatie: Epson Server Direct Print instellen](https://www.odoo.com/documentation/master/applications/sales/point_of_sale/configuration/epson_server_direct_print.html)
