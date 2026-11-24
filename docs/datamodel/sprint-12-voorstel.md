# Sprint 12: ledenbeheer: voorstel

Status: **goedgekeurd (2026-11-24) en uitgevoerd**: Q1–Q7 (ook Q4, Q5 en Q6). Vragen 2–6 niet
beantwoord; uitgevoerd volgens het voorstel: seizoen tot 31/08 (in te stellen; lidgeld in de
laatste 60 dagen telt voor het volgende seizoen), anonieme knop blijft tenzij "lid kiezen
verplicht", bewaartermijn 2 jaar, geen verbruik per lid, papieren en digitale drankkaart naast
elkaar. Update-gids: `docs/UPDATE-SPRINT-12.md`.

Doel: leden bij naam kennen in plaats van met één knop "Lid". Daarmee:
- geldt de ledenprijs alleen voor wie echt lid is;
- kan het lidgeld via de kassa;
- heeft de vereniging een eigen ledenlijst.

## 1. Waar we staan (Sprint 9)

- Per product bestaat een **ledenprijs**. Op de kassa zet de knop **Lid** de bestelling op
  ledenprijs, zonder te weten wie het lid is.
- De **drankkaart** is van papier. De kassa telt vakjes per betaling, maar houdt geen saldo bij
  per persoon.

## 2. Voorstel

### Q1. Leden (`POS_members`)
- **Gegevens per lid**:
  - lidnummer (uniek per vereniging, automatisch of zelf gekozen);
  - voornaam en naam;
  - optioneel: e-mail, telefoon, geboortejaar (voor jeugdleden) en notitie;
  - lid sinds, **lid tot** (vervaldatum), status (actief, verlopen, uitgeschreven).
- **Zo weinig mogelijk persoonsgegevens**: geen adres en geen rijksregisternummer.
  - De vereniging is verantwoordelijk voor deze gegevens. De verwerkersovereenkomst dekt dit al.
  - De privacyverklaring krijgt een zin over leden.
- **Uitschrijven** gebeurt door te **anonimiseren**, zoals bij personeel. Oude tickets blijven
  kloppen, maar de naam verdwijnt.
  - Na een **bewaartermijn** (voorstel: 2 jaar na de vervaldatum) gebeurt dat automatisch,
    met de periodieke taken.

### Q2. Beheer → Vereniging → Leden
- Een lijst met zoeken en een filter (actief, verloopt binnen 30 dagen, verlopen).
- Leden toevoegen, wijzigen en uitschrijven.
- **CSV importeren** (bv. uit je huidige Excel-lijst), met eerst een voorbeeld van wat er
  ingelezen wordt, en **CSV exporteren**.
- Alles met de audit-log en het recht `club.manage`.

### Q3. Op de kassa: lid kiezen
- **Lid** opent een **zoekvak** op naam of lidnummer. Je ziet "Jan P. · nr 42 · lid tot
  31/08/2027".
- **Ledenprijs** geldt alleen voor een lid met een geldige vervaldatum. Een verlopen lid krijgt
  een melding: "Lidgeld vervallen sinds …".
- Het lid wordt aan de bestelling en het ticket gehangen. Op het **gedrukte ticket** staat
  alleen het lidnummer, geen naam.
- **Instelling** "Lid kiezen verplicht voor ledenprijs" (aan of uit). Staat ze uit, dan blijft
  de anonieme knop van Sprint 9 bestaan voor wie geen ledenlijst bijhoudt.

### Q4. Lidkaart met QR-code (optioneel)
- Per lid een **lidkaart om af te drukken** (bankkaartformaat, of 10 per A4), met naam, nummer,
  vervaldatum en een **QR-code**.
- De QR-code bevat een willekeurige code en **niet** het lidnummer. Een verloren kaart vervang
  je door een nieuwe code.
- **Scannen** met de camera van de tablet:
  - werkt in Chrome op Android;
  - op iPhone en iPad kan dat de browser **niet** zonder extra bibliotheek. Daar blijft zoeken
    op naam of nummer;
  - een USB-scanner die als toetsenbord werkt, kan overal.

### Q5. Lidgeld via de kassa (optioneel)
- Een product van het soort **Lidmaatschap** (bv. "Lidgeld seizoen 2026-2027 € 25").
- Bij het afrekenen kies je het lid, of je maakt een nieuw lid aan met naam en nummer. Na
  betaling wordt **lid tot** automatisch de **einddatum van het seizoen**, die je instelt (bv.
  31 augustus).
- In de rapporten staat het lidgeld als **aparte categorie**, gescheiden van de drankomzet.

### Q6. Digitale drankkaart per lid (optioneel, het grootste stuk)
- In plaats van de papieren kaart koopt het lid **vakjes op zijn naam**. Bij het afrekenen met
  *Drankkaart* gaan de vakjes van het **saldo** van het lid af.
- **Boekhouding** zoals nu: de verkoop is voorverkoop en de omzet telt bij het gebruik. Het
  openstaande saldo van alle leden is een **schuld** van de vereniging en staat apart in de
  rapporten.
- **Te beslissen**:
  - mag het saldo negatief worden (nee, voorstel);
  - vervallen vakjes (nee, voorstel);
  - terugbetalen van een saldo (alleen door de manager, met een reden).
- De **papieren kaart** blijft mogelijk naast de digitale.

### Q7. Rapporten
- **Ledenlijst met vervaldatums**, en een lijst "verloopt binnen 30 dagen".
- **Aantal leden** per maand en **lidgeld** per seizoen.
- **Verbruik aan ledenprijs** per maand, als totaal. Er komt bewust **geen overzicht per lid**
  van wat iemand dronk. Dat is gevoeliger dan nodig; zie vraag 5.

## 3. Tests

- PHPUnit voor:
  - de ledenprijs alleen bij een geldig lid;
  - de import (fouten en dubbels);
  - het anonimiseren en de bewaartermijn;
  - het lidgeld dat de vervaldatum verlengt;
  - het saldo dat nooit negatief wordt, ook als twee kassa's tegelijk met hetzelfde saldo
    betalen;
  - de isolatie tussen verenigingen (de bestaande test over alle routes pikt de nieuwe routes
    automatisch op).
- Een e2e-test in Chromium op tablet en gsm.

## 4. Vragen

1. **Welke onderdelen wil je?** Q1–Q3 en Q7 zijn de basis. Q4 (lidkaart en QR), Q5 (lidgeld)
   en Q6 (digitale drankkaart) zijn elk optioneel.
2. **Seizoen**: wanneer loopt een lidmaatschap af? Op een vaste datum (bv. 31 augustus), een
   kalenderjaar, of 12 maanden na betaling?
3. **Ledenprijs**: moet het lid altijd gekozen worden, of mag de anonieme knop "Lid" blijven?
4. **Bewaartermijn** na het einde van het lidmaatschap: is 2 jaar goed?
5. **Verbruik per lid**: liever niet, tenzij je er een duidelijke reden voor hebt (bv. een
   jaarlijkse terugbetaling aan trouwe leden).
6. **Q6**: als je de digitale drankkaart wilt, verdwijnt de papieren kaart dan helemaal, of
   blijven ze allebei?
