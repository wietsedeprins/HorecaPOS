# Live-sprint: HorecaPOS in gebruik nemen: voorstel (versie 2)

Status: **goedgekeurd (2026-11-23)**: L1–L7. Alle sprints t/m 8 staan online; er zijn alleen
proefgegevens; op het ticket komt een andere naam dan die van de organisatie (instelbaar).

Versie 2 (2026-11-23), na twee mededelingen van de uitbater:
- **Alle eerdere sprints staan al online.** De gecombineerde update (vroeger onderdeel A) vervalt.
- **Doelgroep: verenigingen die niet btw-plichtig zijn.** HorecaPOS wordt geen officiële kassa:
  er komt geen GKS-integratie. De btw- en GKS-onderdelen blijven in de code, voor later.

## 1. Waar we staan

- Online: Sprint 1 t/m 8. Na Sprint 8 staan er **24** rijen in `POS_schema_migrations`.
- Btw zit overal in het systeem: elk product heeft een btw-label, tickets tonen een btw-overzicht
  en rapporten hebben een tabblad Btw. Voor een vereniging die niet btw-plichtig is, klopt dat
  niet, en het verwart.
- De teksten verwijzen naar GKS:
  - op elk ticket: "GEEN GELDIG BTW-KASTICKET — HorecaPOS is (nog) niet GKS-gecertificeerd";
  - in Beheer (Kassa (X/Z), Rapporten) en in het archief.
- **Tickets en journaal zijn append-only**, met nummering zonder gaten. Proeftickets haal je
  alleen weg met een uitdrukkelijke, eenmalige stap (onderdeel D).

## 2. Onderdelen

### A. Instelling "btw-regime" per organisatie (nieuw)
Er komen twee regimes:
- **Niet btw-plichtig (vereniging)**: de nieuwe standaard voor nieuwe organisaties.
- **Btw-plichtig**: het huidige gedrag, bewaard voor later.

Bij **niet btw-plichtig**:
- **Catalogus**: de btw-velden zijn verborgen. Elk product krijgt automatisch het label 0 %, ook
  bij een CSV-import.
- **Tickets** (scherm en printer):
  - geen btw-overzicht;
  - onderaan "Betalingsbewijs — [naam vereniging] is niet btw-plichtig" in plaats van de
    GKS-tekst.
- **Rapporten**:
  - het tabblad Btw is verborgen;
  - het dagboek heeft **omzet per categorie** in plaats van per btw-label (bv. dranken, eten,
    inkom), met ontvangsten per betaalwijze;
  - geen GKS-teksten in Beheer en in het archief.
- **Code en database** voor btw en GKS blijven ongewijzigd. Tickets bewaren hun momentopname,
  zodat overschakelen naar btw-plichtig later kan. Die overstap geldt alleen voor nieuwe tickets.

Wat het niet verandert:
- het journaal met hashketen, Z-rapporten, nummering en archief blijven: goed voor de controle
  door de penningmeester en de kascommissarissen;
- het datamodel krijgt één kolom `POS_organizations.vat_regime` (`exempt` of `liable`).

### B. Startcontrole in Beheer (nieuw tabblad "Start")
Een lijst die **alleen leest**, met per punt groen, oranje of rood en een knop naar de juiste
plek:
- tweestapsverificatie voor de eigenaar;
- catalogus niet leeg en elk product met een prijs;
- btw-regime ingesteld;
- zaalplan met tafels (of bewust zonder tafels, bv. alleen toog);
- kassatoestellen en keukenscherm gekoppeld;
- personeel met een PIN;
- printers: laatst gezien, en een route per afdeling;
- betaalterminal: gekoppeld en online, of bewust "geen";
- voorraad: aantal producten dat nog niet geteld is;
- archief: laatste download;
- https in orde.

De lijst toont geen geheimen, paden of serverinstellingen.

### C. Proefdraaien
1. **Droog oefenen** met de vrijwilligers en het personeel:
   - bestellen, keukenbon, afrekenen, terugbetalen;
   - X- en Z-rapport.
2. **Eén rustige avond** naast je huidige manier van werken; aan het einde de totalen vergelijken.
3. **Volledig in gebruik**, met het terugvalplan (E).

Vóór fase 2 doe ik een **belastingstest** buiten de openingsuren (`scripts/loadtest.sh`, alleen
lezen).

### D. Nulstelling na het proefdraaien (eenmalig, alleen als je het wilt)
Een script dat **jij** in phpMyAdmin uitvoert:
- **Eerst** download je het archief van de proefperiode.
- **Het script wist alleen transactiegegevens:**
  - bestellingen, tickets en betalingen;
  - journaal en Z-rapporten;
  - kassalade;
  - terminalbetalingen;
  - printopdrachten;
  - voorraadbewegingen (de standen gaan terug naar 0).
- **Het script behoudt de rest:** catalogus, personeel, rollen, zaalplan, toestellen, printers,
  terminal, voorraadinstellingen en de audit-log.
- Daarna begint de nummering opnieuw bij 1.
- **Weigert te werken** als er een Z-rapport bestaat na de startdatum die je opgeeft.
- De nulstelling komt in de audit-log.

### E. Terugvalplan
Een blad van één pagina voor aan de toog:
- **internet weg:** noteer op papier en geef het later in;
- **printer weg:** keukenscherm of reserveprinter;
- **terminal weg:** *Kaart manueel*;
- **server weg:** papieren bonnen;
- **terug naar een vorige versie:** de back-up terugzetten en de vorige release uploaden.

### F. Kinderziektes
Wat je tijdens het proefdraaien merkt, bundel ik in kleine updates. Waar het kan, zijn dat alleen
bestanden.

## 3. Beslissingen

| Nr | Onderwerp | Voorstel | Alternatief |
|---|---|---|---|
| L1 | Btw | **Instelling "btw-regime"; niet btw-plichtig verbergt alle btw** (code blijft) | Alles op 0 % laten en de btw zichtbaar houden |
| L2 | Tekst onderaan het ticket | **"Betalingsbewijs — [naam] is niet btw-plichtig"** | Geen tekst |
| L3 | Dagboek | **Omzet per categorie + betaalwijzen** | Per btw-label (alles 0 %) |
| L4 | GKS | **Geen integratie; Sprint 6-voorstel en `FiscalDevice` blijven bewaard** | — |
| L5 | Startcontrole | **Tabblad "Start" in Beheer, alleen lezen** | Alleen een papieren checklist |
| L6 | Proefgegevens | **Nulstellingsscript (D), met archief vooraf en een beveiliging** | Proeftickets laten staan |
| L7 | Proefdraaien | **Drie fasen, belastingstest vóór fase 2** | Meteen volledig |

## 4. Vragen aan jou

1. Zijn **alle** sprints online, **ook Sprint 8**? Dan geeft
   `SELECT COUNT(*) FROM POS_schema_migrations;` het getal **24**.
2. Wordt HorecaPOS **al echt gebruikt**, of zijn het nog proefgegevens? Dat bepaalt of D nodig is.
3. Welke naam moet er op het ticket staan? De naam van de organisatie in HorecaPOS, of een
   andere, bv. "VZW …"?
4. Heb je het tijdelijke controlebestand (`controle-tijdelijk-….php` in `public/`) van de
   server verwijderd?

## 5. Wat ik test

- Btw-regime:
  - niet btw-plichtig: geen btw op ticket, printbon, catalogus en rapporten;
  - nieuwe producten en CSV-import op 0 %;
  - dagboek per categorie met dezelfde totalen als het Z-rapport;
  - btw-plichtig: alles zoals nu (de bestaande tests blijven slagen);
  - overschakelen geldt alleen voor nieuwe tickets;
  - alleen de eigenaar kan het regime wijzigen, en de wijziging staat in de audit-log.
- Startcontrole: elk punt groen, oranje en rood; alleen voor Beheer; geen geheimen.
- Nulstelling:
  - wist precies de transactietabellen;
  - weigert bij een Z-rapport na de startdatum;
  - daarna nummering vanaf 1, journaalcontrole OK en een nieuwe verkoop werkt.
- Upgradepad van Sprint 8 naar de live-sprint.
