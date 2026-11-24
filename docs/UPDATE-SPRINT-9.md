# Update Sprint 9 (functies voor verenigingen): stappenplan

Duur: ongeveer 20 minuten, plus de tijd om je producten in te stellen. Je gegevens blijven
behouden.

## Wat er verandert

- **Drankkaart met vakjes**
  - Je kiest de waarde van één vakje, bv. € 1,00.
  - Per product stel je in hoeveel vakjes het kost, bv. pils = 2.
  - Op de kassa verschijnt bij het afrekenen de knop **Drankkaart · 4 vakjes**. Die betaalt
    precies de producten met vakjes; de rest betaal je cash of met de kaart.
  - Een product **Drankkaart** (bv. "Drankkaart 20 vakjes € 20") is **voorverkoop**: het geld
    komt binnen, maar telt niet als omzet. De omzet telt pas als er met vakjes betaald wordt.
    Zo telt niets dubbel, in het Z-rapport, de rapporten, het dagboek en het evenementrapport.
- **Evenementen** (Beheer → Vereniging → Evenementen), voor een fuif, festival, drink,
  teambuilding, kwis …
  - Een eigen prijslijst, en producten die alleen tijdens evenementen te koop zijn (bv.
    spaghetti op het eetfestijn).
  - **Actief zetten op de kassa**:
    - de kassa's tonen 🎉 en de naam van het evenement;
    - ze gebruiken de prijzen van het evenement;
    - uitgaven uit de lade tellen als kost van het evenement.
  - **Kosten**: uitgaven uit de lade en facturen die je buiten de kassa betaalde.
  - **Rapport**: omzet, kosten en **resultaat**, per product en per betaalwijze. Ook als CSV.
- **Ledenprijzen** (staan standaard uit)
  - Per product een ledenprijs.
  - Op de kassa de knop **Lid** in de bestelling. Die geldt voor regels die je daarna verstuurt.
  - Tijdens een evenement gaat de evenementprijs voor.
- **Vrijwilligers**
  - **Op de kassa**: Menu ☰ → **Vrijwilliger toevoegen**, met een naam en een PIN. Dat kan
    alleen wie personeel mag beheren, bv. de penningmeester.
  - De vrijwilliger kan bedienen en afrekenen **tot en met de gekozen dag**, tot het wisseluur
    (05:00). Daarna kan die persoon zich niet meer aanmelden.
  - **In Beheer → Personeel**: de knop **Geldig tot** zet of verwijdert de einddatum.
  - **Aanwezigheden** (Beheer → Vereniging): wie stond wanneer aan de kassa, afgeleid uit
    aanmelden, bestellen en afrekenen.
- **Kasboek** (Beheer → Vereniging → Kasboek)
  - Bij **Storten** en **Opnemen** op de kassa kies je een **categorie**: aankopen, storting naar
    de bank, wisselgeld van de bank, onkostenvergoeding, andere. Je kunt zelf categorieën
    toevoegen.
  - Per maand zie je per lade: beginbedrag, cash verkoop, geld in en uit, verwacht, geteld en
    **kasverschil**, plus een overzicht per categorie. Ook als CSV.
- Nieuw recht **club.manage** ("Evenementen, drankkaarten, kascategorieën en vrijwilligers
  beheren"), voor eigenaar en manager.

## Voorwaarde

De live-sprint staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **25**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `10-migraties-sprint-9.sql`.
- phpMyAdmin en Cyberduck, zoals bij de vorige updates.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `10-migraties-sprint-9.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **26**.

### Stap 3: Bestanden
Pak de release-zip uit op je computer. Upload met Cyberduck **alleen** de mappen `app`,
`config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies
**Overschrijven**). **Niet**: `.env` en `storage`.

Daarna:
- `https://pos.omewiet.be/api/health` toont `"status":"ok"`;
- **herlaad de kassa op elk toestel**;
- meld je opnieuw aan in Beheer, zodat het nieuwe recht meetelt.

---

## Deel B: instellen

### Stap 4: Drankkaart en ledenprijzen
**Beheer → Vereniging → Drankkaart en ledenprijzen**:
1. Vink **Drankkaart met vakjes gebruiken** aan en vul de waarde van een vakje in: **1,00**.
2. Ledenprijzen: alleen aanvinken als je ze gebruikt.
3. **Bewaren**.

### Stap 5: Producten
**Beheer → Catalogus → Bewerken** bij elk product:
- **Vakjes (drankkaart)**: hoeveel vakjes het kost (bv. pils 2, wijn 3). Leeg = niet met de
  drankkaart te betalen.
- **Ledenprijs**: alleen als ledenprijzen aan staan.
- Maak een product **Drankkaart** (bv. categorie "Kaarten", prijs € 20) en vink
  **Dit is een drankkaart** aan.
- Producten die alleen op een evenement verkocht worden: vink **Alleen te koop tijdens een
  evenement** aan.

### Stap 6: Een evenement
**Beheer → Vereniging → Evenementen → + Nieuw evenement**:
1. Vul de naam en de datum in.
2. In **Prijslijst van dit evenement**:
   - vink de producten aan die een eigen prijs hebben (en vul die in);
   - vink de producten aan die alleen tijdens evenementen te koop zijn.

   **Prijslijst bewaren**.
3. Op de dag zelf: **Actief zetten op de kassa**. Na afloop: **Stoppen op de kassa**.
4. Facturen die je buiten de kassa betaalde: **+ Kost**.

### Stap 7: Proef
1. Verkoop een drankkaart (cash). In het Z-rapport staat "Voorverkoop drankkaart".
2. Bestel 2 pils en een croque, en reken af met **Drankkaart · 4 vakjes** en de rest cash.
3. Menu ☰ → **Kassalade → Opnemen**: kies een categorie, bv. *Aankopen*.
4. Menu ☰ → **Vrijwilliger toevoegen**: maak een vrijwilliger met een PIN en meld je met die
   persoon aan.
5. Kijk in Beheer → Vereniging naar het **rapport van het evenement**, het **kasboek** en de
   **aanwezigheden**.

---

## Goed om te weten

- **Nulstelling** (live-sprint): wist ook de drankkaartbetalingen en de kasbewegingen. De
  evenementen zelf, hun prijslijsten, facturen en de kascategorieën blijven.
- Een evenement met tickets kan niet verwijderd worden, alleen gestopt.
- Een vrijwilliger die verlopen is, staat in Personeel als *verlopen*. Met **Geldig tot** kun je
  de einddatum verlengen.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| Tabblad Vereniging ontbreekt | Stap 3 opnieuw, dan uit- en weer aanmelden in Beheer. |
| Geen knop Drankkaart bij het afrekenen | Stap 4: drankkaart aan? Stap 5: hebben de producten vakjes? Kassa herladen. |
| "Niets op dit ticket kan met een drankkaart betaald worden" | Geen enkel gekozen product heeft vakjes, of het is de drankkaart zelf. |
| Evenementprijzen niet op de kassa | Staat het evenement op **actief**? Kassa herladen. |
| Spaghetti (enz.) niet te koop | "Alleen tijdens een evenement" staat aan, maar het product staat niet op de prijslijst van het actieve evenement. |
| Vrijwilliger kan zich niet aanmelden | De einddatum is voorbij: Beheer → Personeel → **Geldig tot**. |
