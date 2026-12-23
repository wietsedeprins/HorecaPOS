# Kiosk: zelf bestellen en betalen

Met een kiosk bestellen en betalen klanten zelf, aan een zuil met een groot aanraakscherm. Ze
kiezen **hier opeten** of **meenemen**, stellen hun bestelling samen en betalen met kaart of gsm
op de betaalterminal naast het scherm. Pas **na** de betaling gaat de bestelling naar keuken en
bar. De klant krijgt een bon met zijn **bestelnummer**.

Dit is een **extra module**: een vast bedrag **per kiosk per maand** bovenop het abonnement. Je
ziet de prijs in Beheer → Toestellen voordat je een kiosk toevoegt, en in Beheer → Instellingen →
**Abonnement**.

## Wat je nodig hebt

- een Raspberry Pi 5 (4 GB) met een aanraakscherm (bv. 27", staand);
- een betaalterminal (SumUp of Mollie) die je **alleen** voor de kiosk gebruikt;
- een bonprinter bij de kiosk (voor de klantenbon met het nummer);
- een stabiele internetverbinding (bij voorkeur met een kabel).

## Instellen

1. **Producten**: open in Verkoop → Catalogus elk product dat op de kiosk mag, en vink
   **Op de kiosk** aan. Voeg een **foto** toe (JPEG, PNG of WebP, max. 500 kB): dat verkoopt
   beter.
2. **Alcohol**: vink bij elk product met alcohol **Bevat alcohol** aan. Die producten kunnen
   **nooit** op de kiosk: een kiosk kan de leeftijd niet nakijken. Klanten bestellen ze aan de
   toog. Ook drankkaarten, lidgeld en losse waarborgen staan nooit op de kiosk; een waarborg die
   aan een drank hangt (bv. een beker) komt wel vanzelf mee.
3. **Toestel**: Beheer → Toestellen → **Toestel toevoegen** → type **Kiosk** → *Koppelcode maken*.
4. **Terminal**: Beheer → Toestellen → **Betaalterminal** → hang een terminal aan de kiosk.
   Zonder terminal toont de kiosk "Tijdelijk gesloten".
5. **Printer**: Beheer → Toestellen → **Printers** → bij *Bonprinter per toestel* de printer van de
   kiosk kiezen.
6. **Raspberry Pi**: zet het installatiescript op de Pi en start het (zie *docs/KIOSK.md*). Na het
   opnieuw opstarten tik je op **Koppelen** en geef je de code in.

## In gebruik

- **Tijdelijk sluiten** (bv. de keuken is dicht): Beheer → Toestellen → **Kiosk sluiten**. De kiosk
  toont "Tijdelijk gesloten — bestel aan de toog". Opnieuw openen met **Kiosk openen**.
- **Maximum per bestelling** (standaard € 150): Beheer → Toestellen → **Maximum**.
- **Uitverkocht** zet je zoals altijd aan de kassa of in de catalogus; de kiosk volgt binnen de
  minuut.
- Na **90 seconden** zonder aanraking gaat de kiosk terug naar het begin.
- Na de **dagafsluiting (Z)** neemt de kiosk geen bestellingen meer aan tot de volgende
  bedrijfsdag.

## Als het misloopt

- **Betaling geweigerd of geannuleerd**: er gaat niets naar de keuken. De klant kan opnieuw
  proberen.
- **Betaald, maar de kiosk valt weg** (stroom, internet): de server werkt de bestelling binnen de
  minuut zelf af. Ze komt in de keuken en op een ticket zoals altijd.
- **Betaald, maar het lukt niet automatisch** (bv. net uitverkocht): de kiosk zegt "Ga met dit
  scherm naar de toog". Aan de kassa staat de betaling bij **Betaald zonder ticket**: reken de
  bestelling daar af, of betaal terug.
- **Terugbetalen** gebeurt altijd aan de kassa, nooit aan de kiosk.

In de rapporten staat de kiosk als verkoper **"Kiosk <naam>"**. Die technische medewerker zie je
niet in Team en kan nergens aanmelden.
