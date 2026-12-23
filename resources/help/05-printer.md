# Printer en bonnen

HorecaPOS draait online; een printer in je zaal is niet rechtstreeks bereikbaar. Daarom zet je op
een pc in de zaal de **print-bridge** aan: een klein programma dat de bonnen ophaalt en naar de
printer stuurt.

1. Beheer → **Printers** → printer toevoegen (bonprinter met netwerk, 58 of 80 mm).
2. Koppel een pc als *print-bridge* (Beheer → Toestellen) en start daar de print-bridge.
3. Kies welke afdeling (bar, keuken) naar welke printer gaat.
4. Druk een **testbon** af.

## Als de printer niet drukt

- De bestelling staat ook op het **keukenscherm**, als je dat gebruikt.
- Is er een **reserveprinter** ingesteld, dan neemt die over.
- Staat de pc met de print-bridge aan? Papier op? Printer aan?
- Beheer → Toestellen → **Printers** toont per printer of hij bereikbaar is. Met print-bridge 1.1
  of nieuwer zie je daar ook **Papier op** of **Papier bijna op** (als de printer dat meldt; een
  printer via ePOS-Print of Server Direct Print meldt alleen of hij bereikbaar is).
- Later opnieuw afdrukken: Menu ☰ → **Tickets** → ticket → Afdrukken.

## Zonder pc: Epson met Server Direct Print

Een Epson die **Server Direct Print** kent (bv. de **TM-m30III**) haalt de bonnen zelf op via
internet. Dan hoeft er geen pc of print-bridge aan te staan.

1. Beheer → Toestellen → **Printers** → printer toevoegen → bij *Hoe drukt deze printer af?* kies
   **Zonder pc**.
2. Je krijgt één keer een **adres** met een geheime sleutel. Kopieer het.
3. Open de instellingen van de printer in een browser (het IP-adres staat op het blad dat de printer
   afdrukt als je hem aanzet met de FEED-knop ingedrukt). Zet **Server Direct Print** aan, plak het
   adres bij *URL* en kies een interval van 5 seconden.
4. Druk een **testbon** af.

Adres kwijt of gelekt? Druk bij de printer op **Nieuwe sleutel**: het oude adres werkt dan meteen
niet meer. Zet het nieuwe in de printer.

## Een Raspberry Pi als print-bridge

Heb je een printer zonder Server Direct Print en geen pc die altijd aan staat? Een Raspberry Pi
(klein, zuinig, stil) kan de print-bridge draaien. Zie Beheer → Toestellen → **Hardware** of vraag
het ons.
