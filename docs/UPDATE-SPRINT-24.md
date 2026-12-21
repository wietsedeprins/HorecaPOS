# Update naar Sprint 24 in één keer (van Sprint 9 + Live): stappenplan

Duur: ongeveer 45 minuten, buiten de openingsuren. Je gegevens blijven behouden. **Café De Hoek
blijft gratis.**

Deze kit brengt een installatie die op **Sprint 9 + Live** staat in één keer naar **Sprint 24**.
De kits van Sprint 10 tot en met 21B heb je dus niet meer nodig.

> **Verhuis je naar een eigen server met Docker?** Dan heb je deze kit niet nodig: volg
> `docs/DOCKER.md` (§ 7, verhuis van one.com). De Docker-installatie voert dezelfde
> databasewijzigingen automatisch uit.

## Wat er verandert (kort)

- **Waarborgen en leeggoed** (nieuw in Sprint 23):
  - maak een waarborgartikel (bv. *Beker* € 1,00) en koppel het aan een drank: de waarborg komt
    dan **vanzelf** mee op de rekening;
  - leeggoed terug aan de kassa: Menu ☰ → **Leeggoed terug**. Je geeft het **cash** terug of zet
    het als vakjes op de **drankkaart van een lid**; zonder internet kan het ook (cash);
  - een waarborg is **geen omzet**: X/Z en rapporten tonen hem apart;
  - Beheer → Verkoop → **Waarborgen en leeggoed**: wat nog "uit" is, afboeken wat niet
    terugkomt, en het leeggoed bij je drankenhandel;
  - zie het hulpartikel *Waarborgen en leeggoed*.
- **Jaaroverzicht** voor de algemene vergadering (nieuw in Sprint 24):
  - Beheer → Cijfers → **Jaaroverzicht**: ontvangsten en uitgaven volgens het minimumschema van
    een kleine vzw, met het vorige jaar ernaast;
  - afdrukken als PDF, of downloaden als Excel of CSV;
  - instelbaar: in welke maand je boekjaar begint, en in welke rubriek elke categorie telt;
  - bankverrichtingen staan er niet in (alleen wat in HorecaPOS gebeurde);
  - zie het hulpartikel *Jaaroverzicht*.
- **Kassa zonder internet** (nieuw in Sprint 21A en 21B):
  - valt het internet weg, dan toont de kassa een oranje balk **Geen internet** en werkt ze
    verder: bestellen, en afrekenen met **Cash** of **Kaart (manueel)**;
  - het ticket krijgt een voorlopig nummer (bv. *T1-0007*);
  - na elke bestelling zegt een venster **Roep af** wat keuken en bar moeten weten (zij krijgen
    zonder internet geen bon);
  - **wisselen van medewerker** zonder internet kan voor wie zich de laatste 24 uur op dat toestel
    met PIN aanmeldde. Eigenaars en managers niet: zij blijven best aangemeld tijdens een storing;
  - is het internet terug, dan gaat alles vanzelf naar de server, zonder dubbels. Na een wissel
    zonder internet vraagt de kassa eerst opnieuw aan te melden;
  - het **Z-rapport waarschuwt** als een toestel nog iets te versturen heeft;
  - wat een opmerking kreeg (bv. *tafel intussen bezet*), zie je in Beheer → Cijfers →
    **Offline verkopen**;
  - zie het hulpartikel *Storing* en het nieuwe `TERUGVALPLAN.md` in deze kit (opnieuw
    afdrukken en aan de toog hangen).
- **Automatische back-up** (nieuw in Sprint 20):
  - HorecaPOS maakt zelf elke nacht (en na een Z-rapport) een back-up van de hele database, in
    kleine stappen zodat de kassa er niets van merkt;
  - de laatste 7 blijven bewaard, plus één per week voor 4 weken;
  - downloaden in `/platform` → **Bewaking en back-ups**, of met Cyberduck uit
    `storage/backups/`. Zie `docs/BACKUP.md`.
- **Bewaking** (nieuw in Sprint 20): fouten worden geteld (zonder persoonsgegevens) en je krijgt
  een e-mail als er fouten zijn of als de back-up niet lukt.
- **Handleiding met schermafdrukken** (nieuw in Sprint 20): in de hulp (Beheer → **?**) staan
  nu een handleiding voor **Beheer**, de **kassa** (toog) en de **bediening** (gsm). De PDF zit in
  deze kit.
- **Beheer in een nieuwe stijl**:
  - een donkergroene zijbalk met alle onderdelen;
  - **Start** toont de omzet van vandaag, de vergelijking met vorige week, de open bestellingen
    en de laatste 7 dagen;
  - op een gsm opent het menu met de knop linksboven.
- **Sneller**:
  - rapporten over een jaar zijn meteen klaar, ook na jaren. Afgesloten dagen (met een Z) worden
    één keer samengevat;
  - afrekenen, zaalplan en keukenscherm blijven snel;
  - de kassa pauzeert als het scherm uit staat.
- **Veiliger**:
  - **eigenaars en managers krijgen een PIN van 6 cijfers** (zie stap 5);
  - foute PIN's: een oplopende blokkade, met een knop **Blokkade opheffen** in Beheer;
  - veelgebruikte wachtwoorden worden geweigerd (bestaande blijven werken);
  - **Wachtwoord vergeten** per e-mail.
- **Nieuw in Beheer**:
  - **Functies** aan/uit: drankkaart, ledenbeheer, evenementen, voorraad;
  - **Ledenbeheer** (ledenlijst, lidgeld, lidkaarten, digitale drankkaart);
  - **QR-bestellen** aan tafel of aan een QR-punt (staat uit tot je het aanzet);
  - **tafels splitsen** (rekening A/B);
  - **Vestigingen**, **Hardware** en printen zonder pc (Epson Server Direct Print);
  - **Abonnement**: status (*Gratis*), alles exporteren (ZIP), tijdelijke toegang voor
    ondersteuning;
  - personeel, toestellen en catalogusitems **verwijderen** (de historiek blijft).
- **Voor later (staat uit)**:
  - zelf aanmelden van nieuwe verenigingen;
  - abonnementen en facturen via Mollie;
  - platformbeheer;
  - de publieke startpagina.

Alle details per sprint staan in `docs/UPDATE-SPRINT-10.md` tot `docs/UPDATE-SPRINT-21B.md` en in
`CHANGELOG.md` (in de release-zip).

## Wanneer?

- **Na sluiting**, als niemand de kassa gebruikt.
- Liefst **na het Z-rapport** van die dag, zonder open bestellingen.
- Doe stap 2 en 3 direct na elkaar. Tussen die twee stappen werkt de kassa niet betrouwbaar.

## Voorwaarde

Sprint 9 + Live staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **26** of **39**. Zie je een ander getal? Stop en meld het getal.

> **Zie je 39?** Dan staat Sprint 21B al online (de vorige kit). Gebruik dan in stap 2
> `24-migraties-21b-tot-24.sql` (twee stappen) in plaats van `24-migraties-10-tot-24.sql`. Dat
> laatste bestand zou bij 39 meteen met een fout stoppen, omdat die tabellen al bestaan. De rest
> van het stappenplan is hetzelfde.
>
> Zie je 26? Gebruik `24-migraties-10-tot-24.sql`, zoals hieronder beschreven.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `24-migraties-10-tot-24.sql` (van 26 migraties) of `24-migraties-21b-tot-24.sql` (van 39).
- phpMyAdmin en Cyberduck, zoals bij de vorige updates.
- Een e-mailadres op je eigen domein voor de afzender, bijvoorbeeld `noreply@omewiet.be`.

---

## Stap 1: Back-up

phpMyAdmin → je database → **Exporteren**:

1. Kies **Aangepast**.
2. Kies bij *Compressie* **gzip**.
3. Klik **Starten**.

Bewaar het bestand (`….sql.gz`) op twee plaatsen. Met gzip blijft het bestand klein genoeg om
het later via phpMyAdmin terug te zetten, ook als je al veel tickets hebt.

## Stap 2: Database

phpMyAdmin → **Importeren** → `24-migraties-10-tot-24.sql` → **Starten**.

Dit zijn alle databasewijzigingen van Sprint 10 tot en met 24 (vijftien stappen) in één bestand. Wacht
tot phpMyAdmin klaar is. Bij veel bestelregels kan dat een minuut duren.

Controle (tabblad SQL; je mag alles in één keer plakken):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT organization_id, complimentary, module_qr_complimentary FROM POS_subscriptions;
SELECT name, feature_tokens, feature_members, feature_events, feature_stock FROM POS_organizations;
SELECT driver, COUNT(*) FROM POS_printers GROUP BY driver;
SELECT COUNT(*) FROM POS_daily_sales;
SELECT COUNT(*) FROM POS_backups;
SELECT COUNT(*) FROM POS_offline_issues;
SELECT COUNT(*) FROM POS_devices WHERE offline_pending > 0;
SELECT COUNT(*) FROM POS_deposit_returns;
SELECT fiscal_year_start_month FROM POS_organizations;
```

Verwacht:
- **41**;
- voor Café De Hoek `complimentary` = **1** en `module_qr_complimentary` = **1** (gratis);
- drankkaart en ledenbeheer **0**, evenementen en voorraad **1**. Dat zet je in stap 5 goed;
- je printers met driver **bridge**;
- **0**. De dagtabel vult zich vanzelf na de update;
- **0**. De eerste back-up start vanzelf na de update;
- **0**. Hier komen later de offline verkopen die nagekeken moeten worden;
- **0**;
- **0**. Hier komt later het leeggoed dat terugkomt;
- **1**: het boekjaar begint in januari. Aanpassen kan in het Jaaroverzicht.

Stopt de import met een fout? Ga dan **niet** verder. Lees "Als er iets misgaat" onderaan.

## Stap 3: Bestanden

Pak de release-zip uit op je computer. Upload met Cyberduck **alleen** de mappen `app`,
`config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies
**Overschrijven**).

**Niet**: `.env` en `storage`.

Let op: `public/.htaccess` is gewijzigd. Overschrijf hem ook.

## Stap 4: `.env` aanvullen

Open met Cyberduck het bestand `.env` op de server (rechtsklik → *Bewerken*). Voeg onderaan toe:

```
MAIL_DRIVER=smtp
MAIL_FROM_ADDRESS=noreply@omewiet.be
MAIL_FROM_NAME=HorecaPOS
MAIL_SMTP_HOST=send.one.com
MAIL_SMTP_PORT=465
MAIL_SMTP_USERNAME=noreply@omewiet.be
MAIL_SMTP_PASSWORD=
SIGNUP_ENABLED=false
SITE_PUBLIC=false
MAINTENANCE_MODE=false
MONITOR_EMAIL=
```

- **E-mail gaat op one.com via SMTP** (`mail()` werkt daar niet):
  - maak bij one.com een mailbox aan, bv. `noreply@omewiet.be`, met een eigen wachtwoord;
  - vul dat wachtwoord **alleen hier** in, achter `MAIL_SMTP_PASSWORD=`. Nooit in de chat of in
    een e-mail;
  - kijk de servernaam en de poort na in je one.com-controlepaneel (uitgaande mail). Gebruik 465
    (SSL) of 587 (STARTTLS).
- `SIGNUP_ENABLED=false` en `SITE_PUBLIC=false`: zelf aanmelden en de publieke startpagina blijven
  dicht.
- `MONITOR_EMAIL`: zet er je eigen e-mailadres achter. Daar komen de meldingen van de bewaking
  (fouten, back-up mislukt). Heb je later een platformbeheerder, dan krijgt die ze ook.
- Kijk ook of `APP_URL` met **https://** begint (bv. `APP_URL=https://pos.omewiet.be`). Die link
  komt in de QR-codes en in de e-mails.

Bewaar het bestand.

Niet nodig voor Café De Hoek, en dus niet toevoegen:
- `MOLLIE_PLATFORM_API_KEY`;
- de `INVOICE_SELLER_…`-regels.

Die horen bij abonnementen en facturen voor andere verenigingen (zie "Later" onderaan).

## Stap 5: Controle

1. Open `https://pos.omewiet.be/api/health`. Verwacht: `"status":"ok"`.
   - Zie je een witte pagina met **500 Internal Server Error**? Zie de tabel onderaan.
2. Meld je aan in Beheer: je ziet de **donkergroene zijbalk** en **Start** met de cijfers.
   - Ziet het er vreemd uit? Herlaad met **Ctrl+F5**.
3. **Functies**: zijbalk → **Instellingen** → **Organisatie en functies** → onderaan *Functies*.
   - Vink aan wat je gebruikt, bv. **Drankkaart** (die staat na de update uit).
   - Klik **Functies bewaren**.
4. **Herlaad de kassa op elk toestel** (en op het keukenscherm).
5. **PIN van 6 cijfers**:
   - meld je op een **kassa** aan als **eigenaar of manager** met je huidige PIN;
   - de kassa vraagt een nieuwe PIN van **6 cijfers**: tik hem twee keer;
   - doe dat voor elke eigenaar en manager. Kelners en vrijwilligers houden hun PIN.
6. Bestel een pils op een testtafel en reken af zoals altijd (of annuleer de regel als je niets
   wilt verkopen).
7. Zijbalk → **Rapporten**: de cijfers van vorige maand verschijnen meteen.
8. **Kassa zonder internet** (op één tablet, na het herladen van stap 4):
   1. meld je aan als een **kelner of vrijwilliger** (niet als eigenaar of manager) en wacht
      10 seconden (de kassa bewaart dan wat ze nodig heeft);
   2. zet de **wifi van de tablet uit**: binnen 15 seconden verschijnt de oranje balk
      **Geen internet**;
   3. bestel een pils op een testtafel: het venster **Roep af** toont *Bar: 1 × Pils*. Tik
      **Afgeroepen**;
   4. Menu ☰ → **Vergrendelen**, en meld je opnieuw aan met dezelfde PIN: dat lukt zonder
      internet. Eigenaars en managers staan grijs;
   5. reken af met **Cash**: je ziet een voorlopig nummer (bv. *T1-0001*);
   6. zet de wifi weer aan: na hoogstens 15 seconden vraagt de kassa **opnieuw aan te melden**.
      Doe dat: daarna verschijnt *Offline verkopen doorgestuurd: 2 geboekt*;
   7. kassa → Menu ☰ → **Tickets**: het ticket staat erbij. Het telt mee in de cijfers van
      vandaag, zoals een gewone verkoop.
   Verschijnt de balk niet, opent de kassa zonder wifi niet of lukt het aanmelden zonder wifi niet:
   meld het (zie de tabel onderaan).
9. **Jaaroverzicht**: Beheer → Cijfers → **Jaaroverzicht**. Je ziet de ontvangsten en
   uitgaven van dit jaar en het vorige. Begint je boekjaar niet in januari? Open
   **Instellingen** onderaan en kies de maand.
10. **Waarborgen** (alleen als je bekers of flessen met waarborg gebruikt): volg het hulpartikel
    *Waarborgen en leeggoed* om het artikel te maken en te koppelen. Herlaad daarna de kassa.
11. Optioneel: open Beheer in een privévenster en klik op het aanmeldscherm op **Wachtwoord
   vergeten?**. De mail komt van het adres uit stap 4.

## Stap 6: Back-up nakijken (de dag na de update)

De eerste automatische back-up start vanzelf zodra de kassa of Beheer gebruikt wordt, en loopt in
stukjes mee (een paar seconden per minuut). Met een jaar gegevens is hij na ongeveer 20 minuten
gebruik klaar.

- **Met platformbeheerder** (`/platform`, zie "Later"): **Bewaking en back-ups** → de back-up
  staat er als *Gelukt*. Klik **Downloaden** en bewaar het bestand buiten de server.
  Wil je niet wachten: **Nu back-up maken** (het scherm toont "tabel X van Y").
- **Zonder platformbeheerder**: Cyberduck → map `storage/backups/` → er staat een bestand
  `horecapos-backup-….sql.gz`. Sleep het naar je computer.

Het bestand bevat persoons- en kassagegevens: bewaar het vertrouwelijk.

**Eén keer terugzetten oefenen** (aanbevolen, op een **lege testdatabase**, niet op de echte):
maak in het one.com-controlepaneel een tweede database aan, open die in phpMyAdmin en importeer
het `.sql.gz`-bestand. Lukt dat zonder fout, dan weet je dat de uploadlimiet en tijdslimiet van
one.com volstaan. Daarna mag je die testdatabase verwijderen. Zie `docs/BACKUP.md`.

Klaar. Bewaar de back-up van stap 1 nog minstens een maand.

---

## Goed om te weten

- **Rapporten en de dagtabel**:
  - na elk Z-rapport wordt die dag één keer samengevat;
  - de eerste keren na de update vult HorecaPOS de vorige dagen bij, in kleine stukken. Dat
    merk je niet;
  - rapporten tonen altijd dezelfde cijfers als vroeger.
- **Periodieke taken** (e-mails opnieuw proberen, opruimen, statistieken van de databank, de
  dagtabel, de back-up, de bewaking) lopen vanzelf mee met gewone aanvragen. Er is geen cron
  nodig.
- **Handleiding**: de hulp (Beheer → **?**, of `/help`) heeft drie nieuwe artikels:
  *Handleiding beheer*, *Handleiding kassa* en *Handleiding bediening*, met schermafdrukken. De
  PDF `HorecaPOS-handleiding.pdf` in deze kit is dezelfde tekst om af te drukken.
- **Abonnement**: Café De Hoek staat op *Gratis* (`complimentary = 1`). Ook QR-bestellen en extra
  vestigingen zijn gratis.
- **Verwijderen** in Beheer: wat nooit gebruikt werd, wordt gewist; de rest wordt verborgen. Je
  ziet het terug met *Toon verwijderd*.

## Later (optioneel, elk apart)

| Wat | Waar staat de uitleg |
|---|---|
| Betaalterminal van Mollie (naast SumUp) | `docs/UPDATE-SPRINT-10.md`, deel D |
| Platformbeheerder aanmaken (`/platform`) | `docs/UPDATE-SPRINT-10.md`, deel C, manier 1 |
| Testmail lukt niet: SMTP gebruiken | `docs/UPDATE-SPRINT-12B.md` |
| Ledenlijst, lidgeld, lidkaarten | `docs/UPDATE-SPRINT-12.md`, deel B |
| QR-bestellen aanzetten | `docs/UPDATE-SPRINT-14.md`, deel C, en `docs/UPDATE-SPRINT-15.md`, deel B |
| Printen zonder pc (Epson TM-m30III) | `docs/UPDATE-SPRINT-16.md`, deel B, en de testlijst `docs/EPSON-TESTLIJST.md` (ook in deze kit) |
| Een tweede vestiging | `docs/UPDATE-SPRINT-17.md`, stap 4 |
| Facturen voor andere verenigingen | `docs/UPDATE-SPRINT-11.md`, "Later: facturen aanzetten" |

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| De voorwaarde geeft een ander getal dan **26** vóór de import | Niet importeren. Meld het getal. |
| Import stopt met een fout | Niet opnieuw importeren: de database is dan half bijgewerkt. Zet de back-up terug (hieronder) en stuur de foutmelding (geen wachtwoorden). |
| **500 Internal Server Error** op elke pagina na stap 3 | De hosting staat een regel in `public/.htaccess` niet toe. Open `public/.htaccess` in Cyberduck (Bewerken), verwijder de regel `LimitRequestBody 12582912` en bewaar. |
| Alles toont "onderhoud" | `MAINTENANCE_MODE=true` staat in `.env`: zet het op `false`. |
| Kassa: "kies een nieuwe PIN van 6 cijfers" | Normaal voor eigenaar en manager: tik twee keer dezelfde nieuwe PIN van 6 cijfers. |
| Keukenscherm: "Je PIN moet 6 cijfers worden" | Meld je één keer aan op een kassa; daarna werkt de nieuwe PIN ook op het keukenscherm. |
| Geen **Drankkaart** bij afrekenen | Stap 5.3: zet de functie aan en herlaad de kassa. |
| "Abonnement niet actief" (402) op de kassa | Mag niet gebeuren. Controleer `SELECT * FROM POS_subscriptions;` → `complimentary` moet 1 zijn. Meld het. |
| Geen mail bij "Wachtwoord vergeten" | Spam bekijken. Kloppen de `MAIL_SMTP_…`-regels en het wachtwoord van de mailbox? Zie `docs/UPDATE-SPRINT-12B.md` (SMTP). In `storage/logs` staat *E-mail niet verstuurd* met de reden. |
| Beheer ziet er vreemd uit | Herlaad met **Ctrl+F5**. |
| Zonder wifi opent de kassa niet ("geen verbinding" van de browser) | De kassa moet eerst één keer met internet geopend zijn op dat toestel, na de update. Open ze met wifi, wacht 10 s en probeer opnieuw. Lukt het nog niet: meld welk toestel en welke browser (bv. iPad, Safari). Ga intussen verder op papier (`TERUGVALPLAN.md`). |
| De balk "te versturen" blijft staan terwijl het internet terug is | Is er iemand aangemeld op die kassa? Doorsturen gebeurt pas na aanmelden. Ontkoppel het toestel **niet**. Blijft het staan: meld het, met een foto van de balk. |
| Zonder wifi: naam staat grijs | Die persoon meldde zich de laatste 24 uur niet met internet aan op dit toestel, of is eigenaar/manager. Wacht op internet, of laat iemand anders verder doen. |
| Z-rapport: "mogelijk nog verkopen zonder internet op …" | Zet dat toestel aan, met internet, en meld je er aan. Staat het gewoon uit (niets verkocht zonder internet)? Bevestig dan. |
| Na een dag staat er niets in `storage/backups/` | Werd de kassa of Beheer gebruikt? De back-up loopt alleen mee met aanvragen. Kijk in `/platform` → Bewaking: staat er *Mislukt* met een code? Meld de code. |
| Mail "Back-up: …" of "fouten" van de bewaking | Lees de mail: er staat wat er misging, zonder persoonsgegevens. Meld de referentie die erin staat. |
| Geen **Leeggoed terug** in het menu | Er is nog geen waarborgartikel, of je mag geen betalingen nemen. Maak het artikel (hulpartikel *Waarborgen en leeggoed*) en herlaad de kassa. |
| Leeggoed terug geweigerd: te weinig cash in de lade | Geef het als vakjes op de drankkaart van een lid, of doe eerst een storting in de lade. |
| Jaaroverzicht: een categorie staat in de verkeerde rubriek | Jaaroverzicht → **Instellingen** → kies de rubriek per categorie en bewaar. |

### Terug naar de vorige versie

Doe dit alleen als het echt niet lukt. De kassagegevens van na de update gaan dan verloren.
Noteer ze dus op papier.

1. phpMyAdmin → je database → tabblad **Structuur**:
   1. onderaan **Alles aanvinken**;
   2. kies *Met geselecteerd:* **Verwijderen**;
   3. vink **Controle externe sleutels** *uit*;
   4. klik **Ja**.

   Alle tabellen zijn nu weg, ook die van een halve import.
2. **Importeren** → je back-up van stap 1 (`….sql.gz`) → **Starten**.
3. Controle: `SELECT COUNT(*) FROM POS_schema_migrations;` → hetzelfde getal als vóór de update
   (**26** of **39**).
4. Upload met Cyberduck de mappen van de **vorige** release-zip. Stond je op 39, dan is dat de
   release-zip uit de kit van Sprint 21B. Stond je op 26, dan die uit de kit van Sprint 9:
   `horecapos-release-20261124-1748dbf.zip`. Upload ook `public/.htaccess`.
5. De regels die je in stap 4 aan `.env` toevoegde, mogen blijven staan.
6. Herlaad de kassa op elk toestel. Wat na de update offline verkocht en nog niet doorgestuurd
   werd, gaat verloren: zorg dat de balk "te versturen" overal weg is vóór je teruggaat.

Zie ook `docs/TERUGVALPLAN.md` voor wat je aan de toog doet als de kassa niet werkt.

---

## Hoe deze kit getest werd

Sprint 24 (21 december 2026):
- `24-migraties-21b-tot-24.sql` op een leeg schema van Sprint 21B (39 migraties): van 39 naar
  **41**, schema identiek aan een verse installatie; een tweede keer importeren stopt meteen met
  een fout bij de eerste stap (niets dubbel);
- `24-migraties-10-tot-24.sql` op een **leeg** live-schema (de 26 migraties tot Sprint 9 + Live):
  geen fout, van 26 naar **41** migraties;
- daarna was het schema (kolommen, sleutels, CHECK's) **identiek** aan een verse installatie van
  Sprint 24;
- de automatische test `UpgradePathTest` zet testgegevens in het live-schema, voert de
  migraties uit en controleert dat de gegevens behouden blijven: in orde.

**Niet getest bij Sprint 24**:
- de import op een kopie met een jaar realistische gegevens (36 500 tickets), zoals bij Sprint
  19 tot 21B. Het script dat die gegevens maakte, bestaat niet meer. De migraties van Sprint 23
  en 24 voegen alleen nieuwe tabellen en kolommen met een standaardwaarde toe; de duur van de
  import is niet gemeten;
- waarborgen en het jaaroverzicht op one.com zelf;
- de PDF van het jaaroverzicht in een andere browser dan Chromium (Safari, Firefox);
- het Excel-bestand in Microsoft Excel zelf;
- de QR-bestelpagina met een waarborg in een echte gsm-browser.

Sprint 21B (10 december 2026), op dezelfde kopie van het live-schema:
- import `21b-migraties-10-tot-21b.sql`: 3,4 s, van 26 naar **39** migraties;
- bestaande gegevens ongewijzigd (behalve het recht *leden registreren*); in de browser Beheer,
  Rapporten (36 500 tickets), Dagafsluiting, Abonnement, printers en kassa: in orde;
- schema identiek aan een verse installatie van Sprint 21B;
- zie `TEST_PLAN.md`, "Resultaten Sprint 21B".

Sprint 21A (10 december 2026), op dezelfde kopie van het live-schema:
- import `21a-migraties-10-tot-21a.sql`: 1,8 s, van 26 naar **38** migraties;
- schema identiek aan een verse installatie van Sprint 21A;
- bestaande gegevens ongewijzigd (behalve het recht *leden registreren*, zoals hieronder);
- in de browser: Beheer, Start, Rapporten (36 500 tickets), Dagafsluiting, Abonnement *Gratis*,
  printers, kassa met nieuwe PIN van 6 cijfers: in orde;
- kassa zonder internet in Chromium (netwerk uitgezet): bestellen, cash en kaart, herladen,
  doorsturen zonder dubbels, tafel intussen bezet, Offline verkopen in Beheer: in orde. Zie
  `TEST_PLAN.md`.

Sprint 20 (10 december 2026), op dezelfde kopie van het live-schema:
- import `20-migraties-10-tot-20.sql`: 1,4 s, van 26 naar **37** migraties;
- schema identiek aan een verse installatie van Sprint 20;
- bestaande gegevens ongewijzigd (behalve het recht *leden registreren*, zoals hieronder);
- in de browser: dezelfde controles als hieronder (Beheer, Start, Rapporten 36 500 tickets,
  Dagafsluiting, Abonnement *Gratis*, printers, kassa met nieuwe PIN van 6 cijfers): in orde;
- de automatische back-up startte vanzelf na de update en liep mee met de aanvragen;
  `scripts/cron.php` maakte hem af: 805 464 rijen, 18,5 MB;
- een back-up met de hand van dezelfde gegevens: 20 stappen, traagste 0,63 s; teruggezet in een
  lege database: alles identiek.

Sprint 19 (dezelfde testgegevens):

- Op een kopie van het **live-schema** (de 26 migraties tot Sprint 9 + Live), gevuld met een jaar
  realistische gegevens:
  - 36 500 tickets, 109 477 bestelregels, 365 Z-rapporten;
  - 9 medewerkers, 2 printers.
- Na de import:
  - 36 migraties;
  - het schema was **identiek** aan een verse installatie van Sprint 19;
  - **alle bestaande gegevens ongewijzigd** (controlesom per tabel). Alleen nieuw: het recht
    *leden registreren* voor eigenaar en manager;
  - de import duurde 1,4 s (MariaDB lokaal).
- Daarna:
  - de dagtabel vulde zich (365 dagen);
  - elk dagtotaal is gelijk aan de berekening uit de tickets;
  - rapporten over 1 en 12 maanden geven **hetzelfde resultaat** als zonder dagtabel;
  - in de browser: aanmelden in Beheer, Start, Rapporten (36 500 tickets), Dagafsluiting,
    Abonnement (*Gratis*), printers behouden;
  - op de kassa: een manager met een oude PIN van 4 cijfers kiest een nieuwe van 6 en is
    aangemeld.
- Terugzetten getest:
  - een import die halverwege stopte (31 van 36);
  - alle tabellen verwijderen en de back-up terugzetten gaf de gegevens identiek terug (26);
  - daarna lukte de volledige import.

**Niet getest**:
- de kassa zonder internet op een **echte tablet of iPad** (alleen in Chromium, met het netwerk
  afgezet in de browser); Safari op iPad gaat anders om met opgeslagen pagina's en kan ze na
  weken zonder gebruik wissen (dan moet je één keer met internet aanmelden);
- hoe snel een oude tablet de PIN zonder internet nakijkt (in Chromium op een pc: 25 ms; op een
  goedkope tablet verwacht ik minder dan een halve seconde, niet gemeten);
- de route `/kassa-sw` op Apache bij one.com;
- op one.com zelf: echte phpMyAdmin, uploadlimiet, tijdslimiet, Apache met `.htaccess`;
- met jouw echte databank. Die heb ik niet;
- e-mail via SMTP van one.com;
- terugzetten van een back-up via phpMyAdmin bij one.com (zie stap 6);
- een echte Epson-printer (zie `docs/EPSON-TESTLIJST.md`).
