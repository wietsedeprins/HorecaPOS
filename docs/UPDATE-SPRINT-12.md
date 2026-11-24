# Update Sprint 12 (ledenbeheer): stappenplan

Duur: ongeveer 15 minuten, plus de tijd om je ledenlijst in te lezen. Je gegevens blijven
behouden. **Zonder dat je iets instelt, verandert er aan de kassa niets**: de knop "Lid" werkt
zoals vroeger.

## Wat er verandert

- **Beheer → Vereniging → Leden**:
  - de ledenlijst, met zoeken op naam of lidnummer en filters (geldig, verloopt binnen 30
    dagen, verlopen);
  - leden toevoegen en wijzigen;
  - **CSV importeren**: je Excel-lijst, met eerst een voorbeeld;
  - **CSV exporteren**;
  - **lidkaarten afdrukken** met een QR-code, op bankkaartformaat;
  - een **overzicht**: aantallen, lidgeld per seizoen, verkoop aan ledenprijs, openstaand saldo.
- **Aan de kassa** opent de knop **Lid** een zoekvak.
  - **Lid kiezen**: op naam, op lidnummer of door de lidkaart te scannen.
  - **Ledenprijs**: geldt alleen als het lidgeld betaald is.
  - **Nieuw lid**: aan te maken door de eigenaar en managers (nieuw recht *Nieuwe leden
    aanmaken aan de kassa*).
  - **Op het ticket**: alleen het lidnummer.
- **Lidgeld via de kassa**: een product met *Dit is lidgeld*. Na betaling is het lid in orde tot
  het einde van het seizoen (standaard 31 augustus).
- **Digitale drankkaart** (aan te zetten):
  - een drankkaart die je aan een lid verkoopt, komt als vakjes op zijn saldo;
  - bij het afrekenen betaal je met **Saldo …**;
  - de papieren drankkaart blijft ook bestaan.
- **Privacy**:
  - zo weinig mogelijk gegevens;
  - na 2 jaar zonder lidmaatschap worden leden vanzelf geanonimiseerd;
  - er is geen overzicht van wat een lid dronk.

## Voorwaarde

Sprint 11 staat online. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **28**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `13-migraties-sprint-12.sql`.
- phpMyAdmin en Cyberduck.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `13-migraties-sprint-12.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT COUNT(*) FROM POS_members;
```

Verwacht: **29** en **0**.

### Stap 3: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

Daarna:
- **herlaad de kassa op elk toestel**;
- meld je opnieuw aan in Beheer, zodat het nieuwe recht meetelt.

---

## Deel B: instellen (alleen wat je wilt gebruiken)

### Stap 4: Seizoen en keuzes
In **Beheer → Vereniging → Leden**:
1. **Einde seizoen**: bv. `31/08`. Lidgeld dat in de laatste 60 dagen van een seizoen betaald
   wordt, telt voor het volgende seizoen.
2. **Ledenprijs alleen met een gekozen lid**: aanvinken als je de anonieme knop niet meer wilt.
3. **Digitale drankkaart**: aanvinken als drankkaarten op het saldo van het lid moeten komen.
4. **Bewaren**.

### Stap 5: Je ledenlijst
**CSV importeren**:
1. Sla je Excel-lijst op als CSV.
2. De kopregel moet minstens *voornaam* en *naam* bevatten. Kan er ook in: *lidnummer*,
   *e-mail*, *telefoon*, *geboortejaar*, *lid tot* (bv. 31/08/2027).
3. Je ziet eerst een **voorbeeld** en eventuele fouten. Pas als er geen fouten meer zijn, verschijnt
   **Inlezen**.

### Stap 6: Lidgeld
**Beheer → Catalogus** → nieuw product, bv. "Lidgeld 2026-2027", € 25 → vink **Dit is lidgeld**
aan.

### Stap 7: Lidkaarten (optioneel)
Vink in de ledenlijst de leden aan → **Lidkaarten afdrukken** → **Afdrukken**. Knip uit en
plastificeer eventueel. Een verloren kaart: **Wijzigen** → **Nieuwe lidkaart**; de oude werkt
dan niet meer.

**Scannen aan de kassa**:
- Op een **Android-tablet of -gsm met Chrome**: knop **📷 Lidkaart scannen**.
- Op een **iPhone of iPad** kan de browser niet scannen. Zoek daar op naam of nummer, of gebruik
  een **USB-scanner**: die typt de code in het zoekvak.

### Stap 8: Proef
1. Kassa: kies een tafel → **Lid** → zoek een lid → kies. De knop toont nu "👤 Jan P.".
2. Pils: de **ledenprijs** verschijnt (als het lid in orde is).
3. Digitale drankkaart aan? Verkoop een drankkaart aan dat lid: het saldo stijgt. Reken een
   volgende pils af met **Saldo …**.
4. Verkoop het **lidgeld** aan een nieuw lid (**+ Nieuw lid** in het zoekvak).
5. Bekijk het **overzicht** onderaan in Beheer → Vereniging → Leden.

---

## Goed om te weten

- Het **saldo** is geld van het lid. Het kan nooit onder nul. Correcties (bv. een papieren kaart
  omzetten, of saldo cash teruggeven) doe je in Beheer → Leden → **Saldo** → **Correctie**, altijd
  met een reden.
- Een lid met saldo kan niet geanonimiseerd worden: eerst het saldo op nul zetten.
- **Terugbetalen** aan de kassa (creditticket):
  - lidgeld: de vervaldatum gaat terug;
  - een drankkaart op het saldo: de vakjes gaan eraf;
  - vakjes die van het saldo betaald werden: die komen terug.
- **Nulstelling** (proef wissen): wist ook het saldo-logboek en zet alle saldo's op 0. De leden
  zelf blijven.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| Tabblad Leden ontbreekt | Stap 3 opnieuw, herladen. |
| Geen knop "Lid" aan de kassa | Zet ledenprijzen, de digitale drankkaart of een lidgeld-product aan, en herlaad de kassa. |
| "+ Nieuw lid" ontbreekt | Alleen eigenaar en managers. Meld je opnieuw aan op de kassa. Of geef de rol het recht in Beheer → Rollen. |
| Lid krijgt geen ledenprijs | "Lid tot" is voorbij: lidgeld laten betalen of de datum aanpassen. |
| Knop "Saldo …" grijs | Te weinig vakjes op het saldo, of er staat al een drankkaartbetaling op het ticket. |
| Scannen werkt niet | Alleen Chrome op Android; de camera moet toegelaten zijn. Zoek anders op naam of nummer. |
