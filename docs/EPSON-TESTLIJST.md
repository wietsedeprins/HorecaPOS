# Testlijst: Epson-bonprinter zonder pc (Server Direct Print)

Sprint 16 bouwde "printen zonder pc". Het is getest met een **nagebootste printer** (de tests sturen
dezelfde aanvragen als een Epson), **niet** met een echte Epson. Deze lijst is om dat op een echte
printer na te gaan, bij voorkeur een TM-m30III, vóór je erop rekent tijdens een drukke avond.

Duid elk punt aan en noteer wat je zag. Lukt iets niet, noteer dan de foutcode of het bericht (zie
onderaan) en stuur het door.

## Wat je nodig hebt

- De printer op het netwerk van de zaal (kabel of wifi), met papier.
- Een pc, laptop of gsm op hetzelfde netwerk (alleen voor de instellingen van de printer).
- Een beheeraccount op HorecaPOS (pos.omewiet.be) en een gekoppelde kassa.

## A. Voorbereiden

- [ ] 1. Printer aan met de **FEED**-knop ingedrukt: hij drukt een statusblad af. Noteer het
      **IP-adres** en de **firmwareversie**.
- [ ] 2. Open `http://<IP-adres>` in een browser. De instellingenpagina van de printer opent
      (standaardaanmelding staat in de Epson-handleiding of op het blad; wijzig die meteen).
- [ ] 3. Controleer onder *Date and Time* dat de **klok** juist staat (een verkeerde klok doet
      HTTPS mislukken).

## B. Printer aanmaken in HorecaPOS

- [ ] 4. Beheer → Toestellen → **Printers** → printer toevoegen → *Hoe drukt deze printer af?*
      → **Zonder pc**. Kies de juiste papierbreedte (80 mm voor de TM-m30III).
- [ ] 5. Je krijgt één keer een **adres** (`https://…/api/v1/print/sdp/E…`). Kopieer het. Plak het
      nergens anders dan in de printer: wie het adres heeft, krijgt jullie bonnen.

## C. Server Direct Print instellen op de printer

- [ ] 6. Zet in de printerinstellingen **Server Direct Print** aan.
- [ ] 7. Plak het adres bij **URL** (Server 1). Interval: **5 seconden**.
- [ ] 8. Opslaan; de printer herstart mogelijk.
- [ ] 9. Na ± 10 seconden en opnieuw laden: in Beheer → Printers staat bij de printer **✓** met
      "net gezien" in plaats van "nog niet gezien". Zo niet: zie "Als het niet lukt".

## D. Afdrukken

- [ ] 10. **Testbon** bij de printer: komt binnen ± 10 seconden uit de printer.
- [ ] 11. Leestekens en tekens op de testbon kloppen: € , é è ë ç, naam van de vereniging.
- [ ] 12. Zet in Beheer bij *Afdelingen* de afdeling **Bar** op deze printer. Bestel aan de kassa
       een drankje en tik **Versturen**: de bestelbon komt uit de printer.
- [ ] 13. Reken af en tik **Ticket afdrukken**: het ticket is goed leesbaar, breedte klopt, het
       papier wordt afgesneden.
- [ ] 14. Vijf bestellingen snel na elkaar: alle vijf komen uit de printer, **elk één keer**, in
       de goede volgorde.

## E. Storingen

- [ ] 15. **Papier op** (of klep open): verstuur een bestelling. In Beheer staat **✗** met de melding
       van de printer. Papier terug: de bon komt alsnog uit, één keer.
- [ ] 16. **Netwerkkabel uit** (of wifi uit), verstuur een bestelling, wacht 1 minuut, kabel terug:
       de bon komt alsnog uit, één keer.
- [ ] 17. **Printer uit en aan**: hij pikt de wachtrij weer op zonder iets in te stellen.
- [ ] 18. (Als er een **reserveprinter** is ingesteld) Printer uit, bestelling versturen: na
       ± 2 minuten drukt de reserveprinter de bon.
- [ ] 19. **Nieuwe sleutel** in Beheer: de printer krijgt niets meer (oude adres werkt niet).
       Nieuw adres in de printer zetten: werkt weer.

## F. Na de test

- [ ] 20. Noteer printermodel, firmwareversie en welke punten niet lukten.
- [ ] 21. Verwijder de testbestellingen niet in de database: ze zijn gewoon proefgegevens en gaan
       weg met "Kassagegevens wissen" (Beheer → Instellingen → Abonnement), na een export.

## Als het niet lukt

| Wat je ziet | Wat je doet |
|---|---|
| Printer blijft op "nog niet gezien" | Adres volledig geplakt (begint met `https://`, eindigt op een lange code)? Heeft de printer internet (gateway/DNS ingevuld)? Klok juist? |
| Printerlog meldt een certificaatfout | De printer vertrouwt het certificaat van de site niet. Werk de **firmware** bij (nieuwere rootcertificaten) of importeer het rootcertificaat via de printerinstellingen. Noteer de exacte melding. |
| Printer bereikbaar, maar er komt niets uit | Staat de afdeling op deze printer? Is de printer actief? Zit er papier in? |
| Bon komt twee keer uit | Noteer tijd en ticketnummer en meld het: dat is een fout die we willen zien. |
| HTTP 429 in het printerlog | Te veel aanvragen met een fout adres. Wacht 15 minuten en zet het juiste adres in de printer. |
