# Update Sprint 8 (rapporten, boekhouding, archief, voorraad, activiteit): stappenplan

Duur: ongeveer 30 minuten, plus de tijd voor een eerste telling van je voorraad. Je gegevens
blijven behouden.

## Wat er verandert

Beheer krijgt drie nieuwe tabbladen. Het tabblad "Kassa" heet nu **"Kassa (X/Z)"**.

- **Rapporten**:
  - netto omzet, tickets, gemiddeld ticket, kortingen, terugbetalingen, fooien en annuleringen;
  - telkens vergeleken met de vorige periode van dezelfde lengte;
  - per product, per uur en weekdag, per medewerker, per betaalwijze en per btw-tarief;
  - elk rapport ook als **CSV voor Excel**.
- **Boekhouding & archief** (onder Rapporten):
  - een **dagboek** per bedrijfsdag (omzet per btw-tarief, betaalwijzen, fooien, afronding);
  - een **detailexport** per ticketregel;
  - een **archief-ZIP** per maand of per jaar, voor de bewaarplicht van 7 jaar.
- **Activiteit: wie deed wat**:
  - per tafel wie ze opende, wie bestelde en wie afrekende;
  - alle handelingen (bestellen, annuleren, afrekenen, kassalade, aanmelden), te filteren op
    medewerker, tafel en soort;
  - met **Details** zie je de volledige tijdlijn van een tafel.
- **Voorraad** voor alle producten:
  - verkoop gaat eraf bij **versturen**, een annulering zet terug;
  - je geeft **leveringen**, **tellingen** en **correcties** in;
  - per variant stel je het verbruik in, bv. Huiswijn: *fles = 1, glas = 0,2*;
  - met een **minimum** krijg je een melding in Beheer en op de kassa;
  - optioneel zet de kassa een product **automatisch op uitverkocht** bij 0.

Wie mag wat:
- Rapporten, boekhouding, archief en activiteit: wie *rapporten bekijken* mag (eigenaar,
  manager).
- Voorraad wijzigen: het nieuwe recht *voorraad beheren* (eigenaar, manager).

## Voorwaarden

De update van Sprint 7 is geïnstalleerd. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **23**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `08-migraties-sprint-8.sql`.
- phpMyAdmin en Cyberduck, zoals bij de vorige updates.

---

## Deel A: de server bijwerken

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `08-migraties-sprint-8.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **24**.

### Stap 3: Bestanden
Pak de release-zip uit op je computer. Upload met Cyberduck **alleen** de mappen `app`,
`config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies
**Overschrijven**). **Niet**: `.env` en `storage`.

Daarna:
- `https://pos.omewiet.be/api/health` toont `"status":"ok"`;
- herlaad de kassa op elk toestel (sluiten en opnieuw openen).

---

## Deel B: in gebruik nemen

### Stap 4: Rapporten bekijken
**Beheer → Rapporten**:
1. Kies een periode, bv. *Deze maand*. Je ziet de tegels en, bij *Tijd*, de grafieken.
2. Tik **CSV (Excel)** en open het bestand in Excel: kolommen gescheiden, bedragen met een komma.

### Stap 5: Voorraad starten
Na de update staan alle producten op **0**. Zodra er verkocht wordt, worden ze negatief
(*nog niet geteld*). Dat is geen fout. Zo begin je:

1. **Beheer → Voorraad → Instellen** bij de producten die je wilt opvolgen:
   - de **eenheid** (stuk, fles, vat, kg …);
   - een **minimum** (leeg = geen melding);
   - **automatisch uitverkocht** ja of nee;
   - bij producten met varianten: het **verbruik per variant** (bv. glas = 0,2 fles).
2. Tel na sluitingstijd en geef per product **Telling** in. De stand wordt dan exact.
3. Bij elke levering: **+ Levering**, met eventueel de leverancier als opmerking.
4. Gebroken of weggegeven: **Correctie** met een negatief getal en een reden (verplicht).

Met **Bewegingen** zie je per product wie wat deed, op welk toestel.

### Stap 6: Wie deed wat
**Beheer → Activiteit**:
1. **Wie bediende welke tafel**: kies de dagen. Per tafel zie je wie ze opende, wie bestelde en
   wie afrekende. Tik **Details** voor de tijdlijn.
2. **Alle handelingen**: filter bv. op een medewerker, op tafel *4* of op *Annuleringen*.

### Stap 7: Archief, elke maand
Begin elke maand:
1. **Beheer → Rapporten → Boekhouding & archief**.
2. Download het archief van de **vorige maand**.
3. Bewaar het op **twee plaatsen buiten de hosting**, bv. een externe schijf én een clouddienst.

De back-ups van one.com blijven maar 7 dagen, en de bewaarplicht is 7 jaar.

Zolang de vorige maand niet gedownload is, toont Beheer een herinnering. In het archief staat
`CONTROLE.txt`. Daar moet **"Journaalcontrole: OK"** staan. Staat er *BROKEN*, laat het dan
meteen weten: dan is er iets in de kassagegevens gewijzigd.

Voor je boekhouder: het **dagboek** (CSV) van de maand, eventueel met de detailexport.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up van stap 1 is je vangnet. |
| Tabbladen Rapporten, Activiteit of Voorraad ontbreken | Stap 3 opnieuw, dan Beheer herladen. Of je account mag geen rapporten bekijken. |
| "Periode te lang" | Kies maximaal 13 maanden. |
| Voorraad negatief | Nog niet geteld: geef een **Telling** in. |
| Product staat onverwacht op uitverkocht | Automatisch uitverkocht staat aan en de stand is 0: geef een levering of telling in. |
| Excel toont alles in één kolom | Open het bestand via *Gegevens → Uit tekst/CSV* en kies het scheidingsteken *puntkomma*. |
