# Live-sprint: HorecaPOS in gebruik nemen: stappenplan

Duur: de update zelf ongeveer 20 minuten. Daarna proefdraaien in drie fasen en, als je dat wilt,
een eenmalige nulstelling.

## Wat er verandert

- **Niet btw-plichtig (vereniging)** is nu de instelling voor jouw organisatie:
  - **catalogus:** geen btw-velden meer; elk product staat op 0 %;
  - **tickets** (scherm en printer):
    - geen btw;
    - bovenaan de **naam die jij kiest**;
    - onderaan *"Betalingsbewijs — [naam] is niet btw-plichtig"* in plaats van de GKS-tekst;
  - **Z-rapport:** geen btw;
  - **Rapporten:** geen tabblad Btw;
  - **dagboek:** omzet **per categorie** (bv. Dranken, Eten), ontvangsten per betaalwijze, fooien,
    afronding en Z-nummer; de detailexport zonder btw-kolommen.
- **Btw-plichtig** kan nog altijd, voor later. Dan werkt alles zoals vroeger. Tickets van vóór een
  wijziging blijven zoals ze waren.
- **Nieuw tabblad "Start"** in Beheer, het eerste tabblad:
  - een controlelijst met **groen** (in orde), **oranje** (nakijken) en **rood** (nodig);
  - de instellingen *Btw* en *Naam op het ticket*.

  Alleen de eigenaar kan die instellingen wijzigen. De penningmeester (manager) kan de lijst wel
  bekijken.
- **Nulstellingsscript** om de proefgegevens te wissen vóór de echte start.
- **Terugvalplan** om af te drukken: `TERUGVALPLAN.md`.

## Voorwaarde

Sprint 8 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **24**.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `09-migratie-live.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **25**.

Alle producten staan nu op 0 % en je organisatie op *niet btw-plichtig*. Bestaande (proef)tickets
blijven ongewijzigd.

### Stap 3: Bestanden
Pak de release-zip uit op je computer. Upload met Cyberduck **alleen** de mappen `app`,
`config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies
**Overschrijven**). **Niet**: `.env` en `storage`.

Daarna:
- `https://pos.omewiet.be/api/health` toont `"status":"ok"`;
- **herlaad de kassa op elk toestel** (sluiten en opnieuw openen).

### Stap 4: Start
Meld je aan in **Beheer**. Je komt op het tabblad **Start**.
1. Onderaan, bij **Naam op het ticket**: vul de naam in die op elk ticket moet komen
   (bv. de officiële naam van de vereniging) → **Bewaren**.
2. Loop de lijst door. Werk alles in het **rood** af. Bij **oranje** beslis je zelf:
   - *Printers: geen printers* is prima als je alleen met het keukenscherm werkt;
   - *Personeel met een PIN: zonder PIN* is prima voor wie niet aan de kassa staat (bv. de
     eigenaar).
3. Tik **Openen** naast een punt om naar het juiste tabblad te gaan.

---

## Deel B: proefdraaien

### Fase 1: droog oefenen (na sluitingstijd, met de vrijwilligers)
Laat iedereen één keer:
1. aanmelden met de eigen PIN;
2. een bestelling ingeven en versturen (keukenscherm of keukenbon);
3. afrekenen: cash, en kaart met een klein bedrag (bv. € 1);
4. één regel terugbetalen (Menu ☰ → Tickets → Terugbetalen).

De penningmeester:
1. sluit de lade (tellen);
2. maakt een **Z-rapport**.

Kijk daarna in Beheer → **Activiteit** (wie deed wat) en **Rapporten**.

Hang het **terugvalplan** aan de toog en vul de namen en telefoonnummers in.

### Belastingstest (buiten de openingsuren, vóór fase 2)
Zoals bij Sprint 3 (`UPDATE-SPRINT-3.md`, stap 8):
1. Beheer → Toestellen → nieuw toestel *Belastingstest*, type *Keuken-/barscherm* → noteer de
   code.
2. Start op je computer, in de uitgepakte map:

   ```bash
   bash scripts/loadtest.sh https://pos.omewiet.be ABCD-EFGH realistisch
   ```

   Vervang `ABCD-EFGH` door je code.
3. Trek het toestel *Belastingstest* daarna weer in.
4. Stuur mij de 4 regels onder "Resultaat". Ik kan deze test niet zelf op je server draaien.

### Fase 2: één rustige avond naast je huidige manier van werken
- Werk zoals altijd, en geef alles **ook** in HorecaPOS in.
- Vergelijk na de avond:
  - het **Z-rapport** met je kas;
  - de **kaartbetalingen** met SumUp.
- Noteer wat niet vlot liep. Ik bundel die opmerkingen in kleine updates.

### Fase 3: volledig in gebruik
Zodra fase 2 klopt. Houd het terugvalplan bij de hand.

---

## Deel C: nulstelling vóór de echte start (eenmalig, als je dat wilt)

Na het proefdraaien staan er proeftickets, Z-rapporten en voorraadbewegingen in de kassa. Met de
nulstelling begin je de echte start met **ticket 1** en **Z 1**.

**Wat blijft:**
- catalogus en prijzen;
- personeel, PIN's en rollen;
- zaalplan;
- toestellen, printers en betaalterminal;
- voorraadinstellingen;
- de audit-log.

**Wat verdwijnt:**
- alle bestellingen, tickets en betalingen;
- Z-rapporten en het journaal;
- kassalades;
- terminalbetalingen;
- printopdrachten;
- voorraadbewegingen. De voorraad gaat naar 0; geef daarna een telling in.

### Stap 1: Archief van de proefperiode
Beheer → Rapporten → **Boekhouding & archief** → *Jaar downloaden (ZIP)*. Bewaar het: het is het
bewijs van wat er gewist wordt.

### Stap 2: Back-up
phpMyAdmin → **Exporteren** (zoals in deel A).

### Stap 3: Het script invullen
1. Open `nulstelling-proefgegevens.sql` met een teksteditor (Kladblok of TextEdit).
2. Zoek de regel:

   ```sql
   SET @laatste_proefdag = 'JJJJ-MM-DD';
   ```

3. Vervang `JJJJ-MM-DD` door de **laatste dag van het proefdraaien**, bv. `2026-11-30`.
4. Bewaar het bestand.

### Stap 4: Uitvoeren
phpMyAdmin → **Importeren** → `nulstelling-proefgegevens.sql` → **Starten**.

- Gelukt: je ziet *"Nulstelling klaar: de kassa begint bij ticket 1."*
- Het script **weigert** (en wijzigt **niets**) met één van deze meldingen:

| Melding bevat | Betekenis |
|---|---|
| `STOP_vul_bovenaan_een_geldige_laatste_proefdag_in` | De datum is niet ingevuld, niet in de vorm 2026-11-30, of ligt in de toekomst. |
| `STOP_er_zijn_al_tickets_of_Z_rapporten_na_de_laatste_proefdag` | Er zijn al tickets van **na** die dag. Dat zijn echte gegevens: kijk de datum na. |
| `STOP_installeer_eerst_de_update_van_de_live_sprint` | Deel A is nog niet gedaan. |

### Stap 5: Na de nulstelling
1. Herlaad de kassa op elk toestel.
2. Kijk in **Catalogus** of er geen producten meer op *uitverkocht* staan door het proefdraaien.
3. Geef in **Voorraad** een telling in (als je de voorraad opvolgt).
4. Tabblad **Start** → *Gegevens in de kassa*: "Nog geen tickets".

---

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import van de update stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| Ticket toont nog btw | Kassa herladen. Oude tickets (van vóór de update) blijven zoals ze waren. |
| Tabblad Start ontbreekt | Stap 3 opnieuw, dan Beheer herladen. |
| Nulstelling geweigerd | Zie de tabel in deel C. Er is dan niets gewijzigd. |
| Toch terug naar btw-plichtig | Start → Btw → *Btw-plichtig* → Bewaren. Zet daarna in de Catalogus per product het juiste btw-tarief. |
