# Live-sprint: HorecaPOS in gebruik nemen in Café De Hoek: voorstel

Status: **voorstel, wacht op akkoord**.

## 1. Waar we staan

- **Live op pos.omewiet.be:** alleen Sprint 1 (aanmelden, personeel, rollen, toestellen). In
  `POS_schema_migrations` staan normaal **6** rijen.
- **Klaar, maar nog niet geïnstalleerd:** Sprint 2, 3 (+3b), 4 (+4b), 5, UI, 7 en 8. Dat zijn
  **18 migraties** en zeven losse handleidingen, die elk de vorige veronderstellen.
- **Eén database** op one.com: er is geen aparte testomgeving. Alles wat we daar proberen, komt in
  de echte database.
- **Tickets en journaal zijn append-only**, met nummering zonder gaten. Proeftickets kun je achteraf
  niet zomaar weghalen; daarvoor is een uitdrukkelijke, eenmalige stap nodig (D, L4).
- **Btw staat op 0 %** (jouw keuze in Sprint 4, "zolang de boekhouder niets anders zegt").
- **GKS:** volgens jou "nog niet van toepassing", nog te bevestigen door de boekhouder. Elk ticket
  vermeldt "GEEN GELDIG BTW-KASTICKET".

## 2. Onderdelen

### A. Eén gecombineerde update (Sprint 1 → 8)
- **Eén SQL-script** voor phpMyAdmin met de 18 migraties, in de juiste volgorde. Elke migratie
  registreert zichzelf, zodat je ziet hoever het kwam als het ergens stopt.
- **Eén release-zip** en **één handleiding** in de volgorde waarin je het echt doet:
  1. back-up;
  2. database;
  3. bestanden;
  4. `.env` nakijken: `APP_KEY` blijft **ongewijzigd**, `APP_URL` met https;
  5. controle.
- **Ik test het** op een Sprint 1-database met een bestaande zaak: personeel, eigen rol en toestellen
  blijven behouden, en elke rol krijgt de juiste nieuwe rechten.

### B. Startcontrole in Beheer (nieuw tabblad "Start")
Een lijst die **alleen leest**, met per punt groen, oranje of rood en een knop naar de juiste
plek:
- tweestapsverificatie actief voor de eigenaar;
- catalogus niet leeg en elk product met een prijs;
- btw: oranje zolang alles op 0 % staat, met de tekst "bevestigen met je boekhouder";
- zaalplan met tafels;
- kassatoestellen en keukenscherm gekoppeld;
- personeel met een PIN;
- printers: laatst gezien, en een route per afdeling;
- betaalterminal: gekoppeld en online, of bewust "geen";
- voorraad: aantal producten dat nog niet geteld is;
- archief: laatste download;
- https en `APP_URL` in orde.

De lijst toont geen geheimen, paden of serverinstellingen.

### C. Proefdraaien in drie fasen
1. **Droog oefenen** na sluitingstijd, met het personeel:
   - bestellen, keukenbon, afrekenen (cash en kaart met kleine bedragen), terugbetalen;
   - X- en Z-rapport.
2. **Eén rustige avond naast je huidige manier van werken.** Wat met de oude kassa (of op
   papier) gebeurt, blijft het officiële. HorecaPOS loopt mee en je vergelijkt aan het einde de
   totalen.
3. **Volledig in gebruik**, met het terugvalplan (E) bij de hand.

Vóór fase 2 draai ik een **belastingstest** buiten de openingsuren (`scripts/loadtest.sh`, alleen
lezen), om te zien hoe de hosting reageert op meerdere toestellen tegelijk.

### D. Nulstelling na het proefdraaien (eenmalig)
Na fase 1 (en eventueel 2) staan er proeftickets, een proef-Z-rapport en voorraadbewegingen in
de database. Ik maak een **script dat je zelf in phpMyAdmin uitvoert**, en alleen als je dat
wilt. Het werkt zo:
- **Eerst** download je het archief van de proefperiode, als bewijs van wat er gewist wordt.
- **Het script wist alleen transactiegegevens:**
  - bestellingen en hun gebeurtenissen;
  - tickets en betalingen;
  - journaal en Z-rapporten;
  - kassalade;
  - terminalbetalingen;
  - printopdrachten;
  - voorraadbewegingen (de standen gaan terug naar 0).
- **Het script behoudt alle instellingen:** catalogus, prijzen, personeel, rollen, zaalplan,
  toestellen, printers, terminal, voorraadinstellingen en de audit-log.
- Daarna begint de nummering opnieuw bij ticket 1 en Z 1, en start het journaal opnieuw.
- **Weigert te werken** als er al een Z-rapport bestaat na de startdatum die je opgeeft. Zo kan
  het nooit echte gegevens raken.
- De nulstelling komt in de audit-log.

### E. Terugvalplan
Een blad van één pagina om af te drukken en aan de toog te hangen:
- **Internet weg:** de kassa toont "offline". Noteer op papier en geef het later in.
- **Printer weg:** de bestelling staat op het keukenscherm; de reserveprinter neemt over.
- **Terminal weg:** *Kaart manueel*, met de SumUp-app.
- **Server weg:** papieren bonnen, en mij verwittigen.
- **Terug naar vóór de update:** de back-up van stap 1 terugzetten en de Sprint 1-release
  opnieuw uploaden. Dit gaat alleen vóór er echte verkopen in HorecaPOS staan.

### F. Kinderziektes
Wat je tijdens het proefdraaien merkt, bundel ik in kleine updates. Waar het kan, zijn dat
alleen bestanden, zonder databasewijziging.

## 3. Beslissingen

| Nr | Onderwerp | Voorstel | Alternatief |
|---|---|---|---|
| L1 | Update | **Eén gecombineerde update Sprint 1 → 8** | De zeven losse kits na elkaar |
| L2 | Startcontrole | **Tabblad "Start" in Beheer, alleen lezen** | Alleen een papieren checklist |
| L3 | Waar proefdraaien | **Op productie** (er is maar één database), in drie fasen | Een tweede hostingpakket als testomgeving (extra kosten) |
| L4 | Proefgegevens | **Nulstellingsscript (D), met archief vooraf en een beveiliging tegen echte gegevens** | Proeftickets laten staan en de echte start markeren met een Z-rapport |
| L5 | Btw bij de start | **0 % behouden tot de boekhouder bevestigt; de startcontrole blijft oranje** | Nu al de horecatarieven instellen (21 % dranken, 12 % eten ter plaatse, 6 % meenemen) |
| L6 | GKS | **Starten als niet-GKS-kassa, met de vermelding op elk ticket, na bevestiging door de boekhouder** | Wachten op Sprint 6 (GKS 2.0) |
| L7 | Fase 2 | **Eén avond naast de huidige manier van werken** | Meteen volledig overschakelen |
| L8 | Belastingstest | **Verplicht vóór fase 2, buiten de openingsuren** | Overslaan |

## 4. Vragen aan jou

1. Staan er nu **6** rijen in `POS_schema_migrations`? (phpMyAdmin → SQL:
   `SELECT COUNT(*) FROM POS_schema_migrations;`)
2. Hoe werk je **vandaag**: een andere kassa, SumUp alleen, of op papier? Dat bepaalt fase 2.
3. Hoeveel **toestellen** komen er: kassa's (gsm/tablet), keukenscherm(en), printers?
4. Wil je de **SumUp Solo** meteen gebruiken, of eerst alleen *Kaart manueel*?
5. Heb je al antwoord van je **boekhouder** over btw (L5) en GKS (L6)?
6. Is het tijdelijke controlebestand (`controle-tijdelijk-….php`) van de eerste installatie van de
   server **verwijderd**? (Cyberduck → `public/`.)
7. Welke **startdatum** heb je in gedachten?

## 5. Wat ik test

- Gecombineerd script van een Sprint 1-database met een bestaande zaak naar Sprint 8:
  - gegevens behouden;
  - rechten per rol correct;
  - 24 migraties geregistreerd;
  - daarna werkt alles (bestellen, afrekenen, Z, voorraad, rapporten).
- Startcontrole: elk punt groen, oranje en rood; alleen voor wie Beheer mag zien; geen geheimen
  in de uitvoer.
- Nulstelling:
  - wist precies de transactietabellen en behoudt de rest;
  - weigert bij een Z-rapport na de startdatum;
  - daarna begint de nummering bij 1;
  - de journaalcontrole is OK;
  - een nieuwe verkoop werkt.
- Eind-tot-eind: de hele handleiding nagespeeld op een lokale kopie, vanaf een Sprint 1-database.
