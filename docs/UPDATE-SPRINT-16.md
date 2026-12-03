# Update Sprint 16 (hardware, printen zonder pc): stappenplan

Duur: ongeveer 15 minuten. Je gegevens blijven behouden. Aan de kassa verandert er niets.

## Wat er verandert

- **Printen zonder pc**: een Epson met **Server Direct Print** (bv. TM-m30III) haalt de bonnen
  zelf op via internet. Beheer → Toestellen → Printers → bij een printer kies je "via een pc" of
  "zonder pc". Bestaande printers blijven gewoon via de print-bridge werken.
- **Beheer → Toestellen → Hardware**: advies op maat (wat ontbreekt er bij jullie), aangeraden
  toestellen met label *getest / compatibel / niet ondersteund*, en (als je dat aanzet) kopen en
  huren.
- **Website `/hardware`** (ook `/fr/hardware` en `/en/hardware`): dezelfde lijst, een keuzehulp
  "Welke hardware heb ik nodig?" en een **aanvraagformulier** zonder account. Een aanvraag komt
  per e-mail bij platformbeheer.
- **Platformbeheer → Hardware**: aanvragen, bestellingen, verhuur, catalogus (met foto's),
  pakketten en voorraad.
- **Kopen en huren staan standaard UIT.** Je zet ze pas aan als je pakketten, prijzen en voorraad
  hebt (deel C).
- Huren is altijd van **donderdag tot maandag**.

## Voorwaarde

Sprint 15 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **32**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `17-migraties-sprint-16.sql`.
- phpMyAdmin en Cyberduck.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `17-migraties-sprint-16.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT COUNT(*) FROM POS_hw_products;
SELECT driver, COUNT(*) FROM POS_printers GROUP BY driver;
```

Verwacht: **33**, **15** (de startcatalogus) en al je printers met driver **bridge**.

### Stap 3: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

Open daarna `https://pos.omewiet.be/hardware`: je ziet de hardwarepagina.

---

## Deel B: de echte test met een Epson TM-m30III (zonder pc)

1. Sluit de printer aan op het netwerk (kabel of wifi) en zet hem aan.
2. Beheer → Toestellen → **Printers** → **+ Printer toevoegen** → *Hoe drukt deze printer af?* →
   **Zonder pc** → naam, papier 80 mm → **Toevoegen**.
3. Er verschijnt **één keer** een adres. Klik **Kopiëren**.
4. Zoek het IP-adres van de printer: zet hem uit, houd de **FEED**-knop ingedrukt en zet hem aan;
   hij drukt zijn instellingen af.
5. Open dat IP-adres in een browser op hetzelfde netwerk (bv. `http://192.168.1.60`). Meld aan
   (het standaardwachtwoord staat op een sticker of in de handleiding van de printer).
6. Zoek **Server Direct Print** (soms onder *Web Service Settings*):
   - aanzetten;
   - **URL**: plak het adres;
   - **interval**: 5 seconden;
   - bewaren (de printer herstart soms).
7. In Beheer → Printers: **Testbon**. Binnen enkele seconden komt de bon eruit en staat de
   printer op "✓ gezien".
8. Kies bij *Keuken- en barbonnen per afdeling* en *Bonprinter per kassatoestel* deze printer,
   en doe een proefbestelling.

Meld me wat je ziet (vooral als het niet lukt: de tekst bij *Status* in Beheer → Printers en wat
de printer eventueel afdrukt). Plak **nooit** het adres zelf: daar zit de geheime sleutel in.

## Deel C (optioneel): kopen en huren aanzetten

1. Platformbeheer → **Hardware**:
   - **+ Pakket**: naam, prijs incl. btw, verzendkosten, inhoud (aantal per toestel); voor
     huren ook de borg;
   - **+ Stuk** (alleen voor huren): elk verhuurtoestel met een eigen nummer.
2. Mollie moet live staan (dezelfde sleutel als de abonnementen).
3. `.env` (Cyberduck → rechtsklik → *Bewerken*), onderaan:

```
HARDWARE_SALES_ENABLED=true
HARDWARE_RENTAL_ENABLED=true
```

Eén van de twee kan ook. Facturen (met regels) komen alleen als de verkopersgegevens
(`INVOICE_SELLER_…`) ingevuld zijn, zoals bij het abonnement.

## Deel D (optioneel): Raspberry Pi als print-bridge

Voor printers zonder Server Direct Print (bv. TM-T20III, TM-U220) en zonder pc die altijd aan
staat:

1. Raspberry Pi OS Lite op een SD-kaart, netwerk aan.
2. Kopieer `scripts/pi-setup.sh` en `scripts/print-bridge.php` uit de release naar de Pi.
3. `sudo bash pi-setup.sh`
4. Beheer → Toestellen → toestel van type **Print-bridge** → koppelcode, dan op de Pi:
   `sudo -u horecapos php /opt/horecapos-bridge/print-bridge.php koppel https://pos.omewiet.be CODE`
5. `sudo systemctl restart horecapos-bridge`

---

## Goed om te weten

- De startcatalogus staat op **compatibel**. Na je eigen test zet je een toestel in
  platformbeheer op **getest** met de datum.
- Partnerlinks: vul bij een toestel de link en de naam van de webwinkel in. De pagina toont dan
  vanzelf de uitleg "Sommige links zijn partnerlinks …".
- Een organisatie met een lopende bestelling of huur kan niet verwijderd worden.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| De printer zonder pc blijft op "nog niet gezien" | Klopt de URL in de printer (helemaal, met `https://`)? Heeft de printer internet (DNS, gateway)? Interval ingesteld? |
| "Te veel pogingen" in het logboek van de printer | Een fout adres werd te vaak geprobeerd; na 15 minuten gaat het weer. Maak een nieuwe sleutel. |
| Geen tab "Hardware" in Beheer | Alleen voor wie toestellen of de organisatie beheert. Stap 3 opnieuw (`resources`, `public`). |
| Geen pakketten zichtbaar | Kopen/huren staan uit (deel C) of er zijn nog geen pakketten. |

Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de bestanden van de
vorige kit (zie `docs/TERUGVALPLAN.md`).
