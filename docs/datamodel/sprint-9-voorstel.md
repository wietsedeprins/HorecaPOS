# Sprint 9 en 10: functies voor verenigingen (B) en SaaS (A): voorstel

Status: **goedgekeurd (2026-11-23)**: M1–M10. Antwoorden van de uitbater:
- drankkaart met **vakjes van € 1,00**;
- evenementen: fuif, festival, kleine drinks, teambuildings, kwissen …;
- ledenprijzen: nog niet zeker → wordt gebouwd, maar staat **standaard uit** (aan te zetten per
  organisatie);
- hosting: beslist de uitbater na de vergelijking (Sprint 10);
- abonnementen via **Mollie**; adres `app.omewiet.be`.

De uitbater wil beide. Voorstel: **eerst B (Sprint 9), dan A (Sprint 10)**.
- **B** kan op de huidige hosting en maakt HorecaPOS aantrekkelijk voor de doelgroep.
- **A** hangt af van een **hostingkeuze** en een **betaalprovider voor abonnementen**. Die
  beslissingen kunnen tijdens Sprint 9 vallen (zie § 5).

## 1. Wat er nu is (en waarop B voortbouwt)

- **Betaalwijzen:** `cash`, `card`, `voucher` (Bon) en `other`. Er is nog geen drankkaart of
  jeton met een vaste waarde.
- **Kassalade:** naast de verkoop ook `paid_in` en `paid_out`, met een reden. Er zijn nog geen
  categorieën en geen kasboek per maand.
- **Prijs per vestiging:** `POS_variant_location_settings.price_cents` bestaat al. Er is nog geen
  prijs per evenement en geen ledenprijs.
- **Activiteit (wie deed wat):** gebeurtenissen per medewerker, toestel en tafel. Die zijn bruikbaar
  voor een overzicht van wie wanneer aanwezig was.
- **Personeel:** PIN en rollen per vestiging. Er zijn nog geen tijdelijke medewerkers.
- **Organisatie:** `organization_id` op elke tabel en samengestelde foreign keys. Er is nog geen
  aanmelding van nieuwe organisaties.

## 2. Sprint 9: functies voor verenigingen (B)

### B1. Drankkaarten en jetons
Zo werken veel verenigingen: een **drankkaart** van bv. € 20 met 10 vakjes van € 2,00 (of
jetons). Een pils kost 1 vakje, een wijn 2 vakjes.

- **Per vestiging één vakjeswaarde**, bv. € 2,00. Per product (variant) stel je in **hoeveel
  vakjes** het kost. Leeg = niet met een kaart te betalen.
- **Drankkaarten verkopen:** gewoon een product, bv. *Drankkaart 10 vakjes € 20*, met het kenmerk
  *voorverkoop*.
- **Afrekenen met een kaart:** een nieuwe betaalwijze **Drankkaart**. De kassa telt de vakjes
  ("4 vakjes afstrepen") en kan combineren met cash voor de rest.
- **Boekhouding:** de **omzet ontstaat bij het drinken, niet bij de verkoop van de kaart**.
  - De verkoop van kaarten staat apart: "voorverkoop drankkaarten" (ontvangen geld, geen omzet).
  - Betalen met een kaart is omzet zonder ontvangst.
  - Het dagboek toont beide, zodat niets dubbel telt.
- De kaarten zelf zijn **op papier** (afstempelen of afstrepen). Er is geen registratie per kaart
  en geen saldo per lid.

### B2. Evenementen (fuif, eetfestijn, tornooi)
- **Een evenement aanmaken:** naam, van–tot, en optioneel een **eigen prijslijst**: andere prijzen
  of extra producten (bv. *Spaghetti*, alleen tijdens het eetfestijn).
- **Op de kassa:** de manager zet een evenement *actief* op een toestel (of op alle toestellen).
  Bestellingen en tickets krijgen dat evenement mee.
- **Kosten** per evenement:
  - een uitgave uit de lade (bv. ijs) koppel je aan het evenement;
  - een factuur die buiten de kassa betaald is, geef je in Beheer in (bedrag + omschrijving).
- **Rapport per evenement:** omzet per product, ontvangsten per betaalwijze, drankkaarten, kosten
  en **resultaat**. Te downloaden als CSV voor de penningmeester.
- **Naamgeving:** het tabblad heet **"Evenementen"**, niet "Activiteit". Dat tabblad bestaat al voor
  "wie deed wat".

### B3. Ledenprijzen
- Per variant een **optionele ledenprijs**.
- Op de kassa een knop **Lid** per bestelling: de regels krijgen de ledenprijs. Dat is een gewone
  prijs, geen korting.
- In de rapporten: "waarvan aan ledenprijs".

### B4. Vrijwilligers
- **Tijdelijke medewerker:** naam, PIN, rol *Vrijwilliger* (bediening) en **geldig tot** een datum.
  Daarna kan die persoon zich vanzelf niet meer aanmelden.
- **Snel toevoegen op de kassa** door de manager, bv. tijdens een fuif (naam + PIN, geldig tot
  morgen). Dat komt in de audit-log.
- **Aanwezigheden:** per dag en per persoon de eerste en laatste handeling en het aantal tickets
  en bestellingen. Er is geen prikklok, het overzicht komt uit wat er in de kassa gebeurde.

### B5. Kasboek voor de penningmeester
- **Categorieën** voor geld in en uit de lade (zelf aan te passen):
  - aankopen;
  - storting naar de bank;
  - wisselgeld van de bank;
  - onkostenvergoeding;
  - andere.
- **Kasboek per maand:** beginsaldo, ontvangsten, uitgaven per categorie, stortingen, kasverschillen
  per lade en eindsaldo. Als CSV.
- Het **kasverschil** van elke lade staat erin, met wie telde.

## 3. Sprint 10: SaaS (A)

### A1. Hosting
one.com Beginner is te klein voor meerdere verenigingen: 4 PHP-processen, geen cron, één database,
en een staging-omgeving ontbreekt. Voorstel:
- een **VPS of beheerde PHP-hosting in de EU**, met cron, back-ups en een **staging-omgeving**;
- een eigen domein voor de app.

**Jij kiest** de hosting en het budget; ik maak een vergelijking met 2–3 opties. De verhuis van
Café De Hoek gebeurt met een stappenplan en een terugvalmogelijkheid.

### A2. Zelf aanmelden
- Een vereniging maakt een account aan: naam, e-mail, wachtwoord, en daarna **e-mailbevestiging**
  en tweestapsverificatie.
- Daarna Start: eerste vestiging, voorbeeldcatalogus (optioneel), uitleg.
- Een ondernemingsnummer is **optioneel**: een feitelijke vereniging heeft er geen.
- Bescherming tegen misbruik: limiet per IP en e-mailbevestiging verplicht.
- E-mail via een **transactionele e-maildienst** in de EU, want `mail()` op gedeelde hosting is niet
  betrouwbaar.

### A3. Abonnement
- Proefperiode (bv. 30 dagen), daarna per maand of per jaar.
- Betalen via een **betaalprovider** (in België gangbaar: Mollie of Stripe), met domiciliëring of
  kaart.
- Bij een betaling die uitblijft:
  - eerst herinneringen;
  - daarna **alleen nog lezen** (rapporten en archief blijven beschikbaar);
  - nooit gegevens wissen zonder uitdrukkelijke opzegging.
- Facturen voor het abonnement komen van de provider. HorecaPOS maakt geen eigen facturen.

### A4. Isolatie en beheer van organisaties
- **Tests die systematisch proberen bij een andere organisatie te komen**, voor elk endpoint.
- **Limieten per organisatie:** toestellen, verzoeken en opslag.
- Per organisatie:
  - **alle gegevens exporteren** (GDPR, en bij opzegging);
  - **verwijderen**, alleen na opzegging, na de bewaartermijn en na een export;
  - **de nulstelling** (vervangt het huidige script voor de hele database).
- **Platformbeheer** (voor jou):
  - overzicht van organisaties, status en abonnement;
  - **geen toegang tot de kassagegevens** van een vereniging, tenzij die dat tijdelijk toestaat
    (met audit).

### A5. Juridisch (door jou te regelen, ik lever ontwerpteksten als basis)
- Algemene voorwaarden.
- Privacyverklaring.
- **Verwerkersovereenkomst** met elke vereniging, en met de hosting- en e-maildienst.
- Laat de teksten nakijken door een jurist.

## 4. Beslissingen

| Nr | Onderwerp | Voorstel | Alternatief |
|---|---|---|---|
| M1 | Volgorde | **Sprint 9 = B, Sprint 10 = A** | Eerst A |
| M2 | Drankkaart | **Vakjes met een vaste waarde per vestiging; kaarten op papier** | Digitale kaart met nummer en saldo per lid |
| M3 | Omzet drankkaart | **Omzet bij het drinken; de verkoop van een kaart is voorverkoop** | Omzet bij de verkoop van de kaart |
| M4 | Evenementen | **Eigen prijslijst, kosten en resultaat per evenement** | Alleen een label op tickets |
| M5 | Ledenprijs | **Per variant, knop "Lid" per bestelling** | Korting in % voor leden |
| M6 | Vrijwilligers | **Tijdelijke medewerker met einddatum; snel toevoegen op de kassa door de manager** | Alleen in Beheer |
| M7 | Kasboek | **Categorieën voor in/uit, kasboek per maand als CSV** | Alleen de bestaande reden |
| M8 | Hosting (A) | **EU-VPS of beheerde PHP-hosting met cron en staging; jij kiest uit 2–3 opties** | Op one.com blijven (niet geschikt voor meerdere verenigingen) |
| M9 | Abonnement (A) | **Mollie of Stripe; bij wanbetaling alleen nog lezen, nooit automatisch wissen** | Manueel factureren |
| M10 | Platformbeheer (A) | **Geen toegang tot de kassagegevens zonder tijdelijke toestemming** | Volledige toegang |

## 5. Vragen aan jou

1. **Drankkaart:** hoe werkt het bij jou? Vakjes van een vaste waarde, jetons, of iets anders?
   Wat is de waarde van een vakje (bv. € 2,00)?
2. **Evenementen:** welke organiseer je (fuif, eetfestijn …)? Gebruik je dan andere prijzen of
   extra kassa's?
3. **Ledenprijzen:** heb je die nodig, of is dat iets voor andere verenigingen?
4. **Hosting (A):** welk maandbudget heb je in gedachten? Mag ik 2–3 EU-opties vergelijken?
5. **Abonnement (A):** heb je al een voorkeur voor Mollie of Stripe? Welke prijs per maand voor
   een vereniging heb je in gedachten?
6. **Domein (A):** op welk adres moet de app voor andere verenigingen komen
   (bv. `app.omewiet.be`)?

## 6. Wat ik test (Sprint 9)

- **Drankkaart:**
  - vakjes berekenen;
  - combinatie met cash;
  - geen dubbele omzet in het dagboek, het Z-rapport en het evenementenrapport;
  - terugbetalen van een regel die met vakjes betaald is.
- **Evenementen:**
  - prijslijst actief op een toestel;
  - tickets krijgen het evenement mee;
  - rapport met kosten en resultaat, als CSV.
- **Ledenprijs:**
  - knop Lid per bestelling;
  - prijs op de regel als momentopname.
- **Vrijwilligers:**
  - na de einddatum kan de persoon zich niet meer aanmelden;
  - snel toevoegen alleen door een manager, met audit;
  - overzicht van aanwezigheden.
- **Kasboek:** beginsaldo + in − uit = eindsaldo, en het kasverschil per lade.
- Upgradepad vanaf de live-sprint, PHP 8.3 en 8.5, en eind-tot-eind op gsm en tablet.
