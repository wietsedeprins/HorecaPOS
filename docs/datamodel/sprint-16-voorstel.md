# Sprint 16: Hardware (aanraden, verkopen, verhuren) en printen zonder pc: voorstel

Status: **goedgekeurd (2026-12-02)**, met deze antwoorden:
1. 16A en 16B **samen** in één sprint;
2. geen voorkeur voor een webwinkel: het veld blijft algemeen (elke link);
3. verhuur standaard **van donderdag tot maandag**;
4. via de website zonder account **alleen een aanvraag** (we nemen contact op);
5. **alleen Epson** (Server Direct Print); Star CloudPRNT niet;
6. de uitbater doet zelf de echte test met een TM-m30III.

Gevraagd:
- de drie manieren om hardware aan te bieden, allemaal: **A** aanraden met links,
  **B** zelf verkopen (pakketten), **C** verhuren voor evenementen;
- **beide manieren van printen**: via een pc (print-bridge, zoals nu) én rechtstreeks zonder pc,
  afhankelijk van de printer;
- het aanbod past zich aan aan de **huidige hardware** van de vereniging;
- zichtbaar in **Beheer** én op de **publieke website** (NL, FR, EN).

---

## V1. De hardwarecatalogus (platformbeheer)

Eén lijst voor alle verenigingen, beheerd in **Platformbeheer → Hardware**:

| Veld | Voorbeeld |
|---|---|
| Naam, categorie | Epson TM-m30III, *bonprinter* |
| Korte uitleg (NL, FR, EN) | "Compacte bonprinter voor de toog, LAN en wifi" |
| Foto | geüpload in platformbeheer (staat op de eigen server) |
| Label | **Getest** (door ons, met datum), **Compatibel** (zou moeten werken), **Niet ondersteund** |
| Kan zonder pc printen | ja / nee (zie V6) |
| A · Link | link naar een webwinkel (partnerlink) |
| B · Verkoopprijs | € incl. btw, of leeg = niet te koop |
| C · Verhuur | deel van een huurpakket (zie V5) |

Categorieën: kassa (tablet), bediening (gsm), houder, bonprinter, keukenprinter, mobiele printer,
keukenscherm, print-bridge, kassalade, betaalterminal, scanner, internet (4G-router),
accessoires.

Startinhoud (zoals eerder voorgesteld): iPad en Galaxy Tab A9+, Galaxy Tab Active5, XCover7,
Epson TM-m30III, TM-T20III/IV, TM-U220, TM-P20(II) (**getest**), Raspberry Pi 5,
kassalade RJ11, SumUp Solo, Mollie-terminal, QR-scanner, 4G-router. Alles behalve de TM-P20 krijgt
"Compatibel" tot het echt getest is.

## V2. Advies op maat (Beheer)

**Beheer → Toestellen → Hardware** toont dezelfde catalogus, met bovenaan **"Advies voor jouw
zaak"**, berekend uit wat er al is:

| Wat HorecaPOS ziet | Advies |
|---|---|
| geen bonprinter | "Een bonprinter aan de toog: tickets en keukenbonnen" + aanraders |
| printers via een print-bridge (pc) | "Met een printer die zonder pc kan (bv. TM-m30III) heb je geen pc meer nodig" |
| een printer die zonder pc kan, maar via de bridge loopt | "Je printer kan zonder pc: zet *Rechtstreeks* aan" (knop naar Printers) |
| keuken-afdeling zonder printer of keukenscherm | keukenprinter of keukenscherm |
| geen betaalterminal | SumUp Solo of Mollie-terminal |
| ledenbeheer aan, toestellen zijn iPhone/iPad | QR-scanner (iPhone kan niet scannen in de browser) |
| er komt een evenement aan (komende 30 dagen) | "Huur de evenementenkoffer" (C), met beschikbaarheid |
| QR-bestellen aan, geen tafelstandaards | accessoires |

Het advies is informatie: er wordt niets automatisch besteld.

## V3. A · Aanraden met links

- Op elke productkaart: **"Bekijk bij [winkel]"**, een partnerlink (`rel="sponsored noopener"`),
  met een zichtbare melding: *"Koop je via deze link, dan krijgt HorecaPOS een kleine vergoeding.
  Jij betaalt niets extra."*
- Geen trackers of scripts van de winkel op onze pagina's: alleen een gewone link.
- In platformbeheer: per product de link en de winkel.

## V4. B · Zelf verkopen (pakketten)

- **Pakketten** in platformbeheer, bv. *Toogpakket* (tablet + houder + TM-m30III, ingesteld),
  *Keukenpakket*, *Bridgepakket* (Raspberry Pi, kant-en-klaar).
- **Bestellen** in Beheer (alleen de eigenaar) of via de website (vraagt een account, of maakt een
  aanvraag zonder account).
- **Betalen** met een eenmalige Mollie-betaling (Bancontact, kaart, overschrijving), of op factuur
  voor wie al klant is. Factuur via de bestaande facturatie, **met regels per product** (de
  factuur krijgt echte factuurregels in plaats van één omschrijving).
- **Kant-en-klaar**: in platformbeheer zie je de bestelling; bij een printer of bridge maak je met
  één klik het toestel aan bij de vereniging (printer + koppelcode), zodat het na het uitpakken
  meteen werkt.
- **Status** voor de klant: besteld → betaald → verzonden (met verzendnummer) → geleverd; e-mail
  bij elke stap. Annuleren zolang niet verzonden.
- Verzenden of afhalen (keuze per pakket), verzendkosten in platformbeheer.

## V5. C · Verhuur voor evenementen

- **Huurpakketten** (bv. *Evenementenkoffer*: 2 tablets met houder, TM-m30III, 4G-router,
  powerbanks) met een **voorraad**: elk stuk met een serienummer, zodat je weet welke koffer
  waar is.
- **Reserveren** in Beheer (of via de website): periode (vrijdag–maandag standaard),
  beschikbaarheid in een kalender, prijs per weekend/dag, **borg**.
- **Betalen**: huurprijs + borg via Mollie. De borg wordt teruggestort (Mollie-terugbetaling) na
  de controle bij het terugbrengen; schade kan ervan afgetrokken worden, met een reden.
- **Kant-en-klaar**: tijdens de huurperiode hangen de tablets en de printer automatisch aan de
  vereniging (tijdelijk gekoppeld; na de huur automatisch ontkoppeld en gewist).
- **Platformbeheer**: kalender, ophalen/terugbrengen met een controlelijst per stuk (alles terug?
  schade?), notities, borg terugstorten.
- Herinneringsmails: 3 dagen voor het ophalen, de dag van het terugbrengen.

## V6. Printen: via een pc of zonder pc

Per printer kies je in **Beheer → Toestellen → Printers**:

| Manier | Hoe | Voor wie |
|---|---|---|
| **Via een pc (print-bridge)** | zoals nu: een pc, laptop of Raspberry Pi in de zaak haalt de bonnen op | elke ESC/POS-netwerkprinter (TM-T20, TM-U220, TM-P20 …) |
| **Rechtstreeks (zonder pc)** | de printer haalt zelf de bonnen op bij de server via internet (**Epson Server Direct Print** of **Star CloudPRNT**) | printers die dat kunnen: Epson TM-m30III, TM-T88VII …; Star TSP143IV, mC-Print3 … |

- HorecaPOS toont bij het toevoegen welke manier de gekozen printer kan (uit de catalogus).
- Rechtstreeks: HorecaPOS geeft een **adres met een geheime sleutel** om in de printer in te
  stellen (via de webpagina van de printer). Geen pc, geen open poorten in de zaak.
- Dezelfde betrouwbaarheid als nu: minstens één keer geprint, opnieuw proberen, reserveprinter,
  "printer reageert niet".
- Star CloudPRNT maakt ook **Star-printers** bruikbaar (vandaag niet ondersteund).
- **Belasting op de hosting**: een printer vraagt elke 5 seconden of er iets is (0,2 vragen/s per
  printer). Bij one.com (± 3 vragen/s per IP) zijn een paar printers geen probleem; bij veel
  verenigingen hoort dit bij de verhuis naar eigen hosting.
- **Raspberry Pi**: een installatiescript (`scripts/pi-setup.sh`) en een gids om de print-bridge
  als dienst op een Pi te draaien (start vanzelf na een stroomonderbreking). Voor pakketten (B)
  en verhuur (C) installeren we die vooraf.

## V7. Publieke website (NL, FR, EN)

- Nieuwe pagina **/hardware** (en `/fr/hardware`, `/en/hardware`), in dezelfde stijl als de
  startpagina, met een link in het menu:
  - per categorie de aanraders, met label (getest/compatibel) en "kan zonder pc";
  - per product de knoppen die van toepassing zijn: **Bekijk bij [winkel]** (A),
    **Bestellen** (B), **Huren** (C);
  - de evenementenkoffer met beschikbaarheid per weekend (zonder namen van andere klanten);
  - "Welke hardware heb ik nodig?": 3 vragen (aantal toestellen, keuken ja/nee, evenementen)
    → een voorstel.
- Bestellen of huren vraagt aanmelden (bestaande klant) of een **aanvraag** met e-mailadres (we
  nemen contact op). Geen account maken via deze pagina.

## V8. Datamodel (samengevat)

| Tabel | Wat |
|---|---|
| `POS_hw_products` | catalogus (platform): naam, categorie, teksten NL/FR/EN, foto, label, kan zonder pc, partnerlink, verkoopprijs |
| `POS_hw_bundles`, `POS_hw_bundle_items` | pakketten (verkoop) en huurpakketten |
| `POS_hw_units` | voorraad per stuk (serienummer, staat: beschikbaar, verhuurd, onderhoud, verkocht) |
| `POS_hw_orders`, `POS_hw_order_lines` | bestellingen (B): vereniging of aanvraag, status, adres, verzending, Mollie-betaling |
| `POS_hw_rentals` | reserveringen (C): periode, pakket, stuks, prijs, borg, status, controlelijst, schade |
| `POS_hw_requests` | aanvragen via de website zonder account (e-mail, vraag; na 1 jaar gewist) |
| `POS_printers` | + `driver` `epson_sdp` / `star_cloudprnt`, geheime sleutel (hash), laatst gezien |
| `POS_invoice_lines` | factuurregels (product, aantal, prijs, btw) |

## V9. Wat vooraf nodig is (B en C)

Zoals bij het abonnement: **B en C staan uit** tot alles in orde is
(`HARDWARE_SALES_ENABLED`, `HARDWARE_RENTAL_ENABLED` in `.env`). A kan meteen.

- de **onderneming** (verkoop en verhuur met btw: 21 %);
- een **partnerprogramma** van een webwinkel (A) of een **distributeur** (B);
- **algemene voorwaarden** voor verkoop en verhuur, en de **herroepingstermijn** van 14 dagen als
  de koper een consument is (laat een jurist dit nakijken, zoals de andere teksten);
- **wettelijke garantie** (2 jaar) bij verkoop; voor elektronica de regels rond **Recupel**
  (meestal geregeld als je bij een Belgische distributeur koopt; laat nakijken);
- een **verzekering** voor de verhuurde stuks.

## Testplan (samengevat)

- PHPUnit: catalogus en labels; advies op maat per situatie; partnerlinks (`sponsored`, geen
  scripts); bestelling (status, Mollie, factuurregels, annuleren); verhuur (geen dubbele
  boeking van een stuk, borg terug, schade); Epson Server Direct Print en Star CloudPRNT met een
  nagebootste printer (ophalen, bevestigen, opnieuw, verkeerde sleutel); isolatie tussen
  verenigingen; B en C uit = geweigerd.
- Browser: /hardware in drie talen, advies in Beheer, bestellen en reserveren, printer
  "Rechtstreeks" instellen.
- **Niet te testen zonder het toestel**: een echte TM-m30III of Star-printer met Server Direct
  Print/CloudPRNT. Die test moet bij jou gebeuren (of na aankoop van één toestel).

## Voorstel: in twee delen

Dit is veel voor één sprint. Ik stel voor:
- **16A**: catalogus, advies op maat, publieke pagina /hardware (NL/FR/EN), A (links), printen
  zonder pc (Epson en Star), Raspberry Pi-script.
- **16B**: B (verkoop, bestellingen, factuurregels) en C (verhuur, voorraad, borg), standaard uit.

## Vragen aan jou

1. **Twee delen** (16A en daarna 16B) goed?
2. **Webwinkel voor A**: heb je een voorkeur (bv. een grote Belgische of Nederlandse webwinkel met
   een partnerprogramma)? Zonder keuze maak ik het veld algemeen (elke link).
3. **Verhuur**: standaardperiode vrijdag–maandag en een borg (bv. € 250 per koffer)? Prijzen vul
   je zelf in platformbeheer in.
4. **Bestellen zonder account** via de website: alleen een **aanvraag** (we nemen contact op), of
   ook meteen betalen?
5. **Star-printers** ook ondersteunen (CloudPRNT), of eerst alleen Epson?
6. Heb je (of koop je) één **TM-m30III** om printen zonder pc echt te testen?
