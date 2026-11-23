# Update Sprint UI (nieuwe bediening op gsm en tablet): stappenplan

Duur: ongeveer 15 minuten, plus 5 minuten per toestel als je de kassa als app installeert.
**Geen databasewijziging**: alleen bestanden. Je gegevens blijven behouden.

## Wat er verandert

- **Bestellen**:
  - gekleurde productknoppen met prijs en een teller;
  - categorie-tabs in kleur;
  - zoeken met 🔍;
  - de tab **★ Vaak** met wat het meest verkocht wordt.
- **Op de gsm**:
  - de bestelling zit in een balk onderaan; tik erop en ze schuift omhoog;
  - veeg een nieuwe regel naar links om ze te verwijderen.
- **Op de tablet**: producten links, de bestelling vast rechts.
- **Tafels** tonen:
  - wat nog open staat;
  - hoe lang geleden er besteld is;
  - 🔔 als de keuken klaar is;
  - ⏱ na 45 minuten zonder nieuwe bestelling.
- **Menu ☰** rechtsboven:
  - Uitverkocht, Kassalade, Tickets en X/Z-rapport;
  - het **thema** (licht, donker, automatisch) en de **letters** (normaal, groot) voor dit toestel.
- **Afrekenen**:
  - eerst kies je *wat* de klant betaalt, dan *hoe*;
  - bij cash kies je **Gepast**, **€ 20**, **€ 50** …, en het wisselgeld staat groot in beeld;
  - daarna verschijnt een groen scherm **Betaald**.
- **Keukenscherm**: de kop van een bon kleurt groen, oranje of rood volgens de wachttijd. Je
  stelt de grenzen in met ⏱ (standaard 10 en 20 min).
- **Als app**: zet de kassa op het beginscherm (zie stap 3). Het scherm blijft aan zolang
  iemand aangemeld is.

## Voorwaarde

De updates van Sprint 4, 4b en 5 moeten al geïnstalleerd zijn. Controle in phpMyAdmin
(tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **22**. Zie je minder? Volg dan eerst `UPDATE-SPRINT-4.md` en `UPDATE-SPRINT-5.md`.
Deze release bevat ook alles van die sprints.

## Wat je nodig hebt

- De update-kit: `horecapos-release-….zip`.
- Cyberduck (SFTP), zoals bij de vorige updates.

---

## Stap 1: Bestanden

Pak `horecapos-release-….zip` uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

Daarna `https://pos.omewiet.be/api/health` → `"status":"ok"`.

Een back-up van de database is niet nodig (er verandert niets aan de database), maar kan
geen kwaad.

## Stap 2: Toestellen herladen

Herlaad `/kassa` op elke tablet en gsm, en `/kds` op elk keukenscherm. Zie je nog de oude
knoppen? Sluit de browser helemaal en open hem opnieuw.

## Stap 3 (aanbevolen): de kassa als app installeren

**iPhone / iPad (Safari)**:
1. Open `https://pos.omewiet.be/kassa`.
2. Tik **Deel** (vierkant met pijl) → **Zet op beginscherm** → **Voeg toe**.
3. Open de app **HorecaPOS** op het beginscherm. Ze opent schermvullend.
4. **Vraagt de app om te koppelen?** Op iPhone en iPad heeft een app op het beginscherm een eigen
   geheugen, los van Safari:
   - maak in Beheer → Toestellen een **nieuwe koppelcode** voor dit toestel en koppel in de app;
   - trek daarna de oude koppeling (die van Safari) in.

**Android (Chrome)**:
1. Open `https://pos.omewiet.be/kassa`.
2. Tik **⋮** → **App installeren** (of **Toevoegen aan startscherm**).
3. Open de app **HorecaPOS**. Op Android blijft de koppeling meestal behouden.

Een keukenscherm installeer je op dezelfde manier: open `/kds` en voeg het toe aan het
beginscherm. Het opent dan vanzelf het keukenscherm.

## Stap 4: Instellen per toestel

- **Thema en letters**: tik **☰** en kies *Licht*, *Donker* of *Automatisch*, en *Normaal* of
  *Groot*. Dit geldt alleen voor dat toestel.
- **Keukenscherm**: tik **⏱** in de kopbalk en geef in na hoeveel minuten een bon oranje en
  rood wordt.
- **Kleuren van de knoppen**: die komen uit Beheer → Catalogus. Geef elke categorie een eigen
  kleur. Een product zonder eigen kleur krijgt de kleur van zijn categorie.

## Stap 5: Proef

1. **Gsm**: tik een tafel, tik twee keer *Pils*. Op de knop staat **2**. Tik de balk onderaan:
   de bestelling schuift open. Veeg een regel naar links → **Verwijder**. Tik **Versturen**.
2. **Tablet**: hetzelfde. De bestelling staat rechts.
3. Open de tafel opnieuw → **Afrekenen** → zet een product uit → (gsm: **Verder →**) →
   **Cash** → **€ 20** → **Bevestig cash**. Er verschijnt **Betaald** met het wisselgeld. Op de
   tafel staat nu alleen het bedrag dat nog open is.
4. Tik **🔍** en typ een stukje van een productnaam.
5. **☰** → *Donker* en *Groot*: kijk of alles leesbaar blijft. Zet het daarna terug zoals je
   wilt.
6. De tab **★ Vaak** verschijnt zodra er verkocht is (wordt elke 10 minuten bijgewerkt).

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Oude knoppen of rare opmaak | Browser helemaal sluiten en opnieuw openen (oude CSS in het geheugen). |
| App op het beginscherm vraagt om te koppelen | Normaal op iPhone/iPad: nieuwe koppelcode maken (stap 3.4). |
| "Zet op beginscherm" ontbreekt | Alleen in **Safari** op iPhone/iPad, niet in een andere browser. |
| Scherm gaat toch op zwart | Sommige toestellen laten "scherm aan" niet toe in de energiebesparingsmodus. Zet die uit voor de kassa. |
| Alle knoppen dezelfde kleur | De categorieën hebben nog de standaardkleur: geef ze een kleur in Beheer → Catalogus. |
