# Sprint 11: marktintroductie: voorstel

Status: **goedgekeurd (2026-11-24) en uitgevoerd**: P1–P6. Vragen 1–5 niet beantwoord; uitgevoerd
volgens het voorstel (startpagina met *Aanmelden*, naam HorecaPOS, beide btw-regelingen met keuze in
`.env`, geen Peppol, hulponderwerpen zelf gekozen). Extra: onderhoudsmodus en
`scripts/mollie-webhooks.php` voor de verhuis. Update-gids: `docs/UPDATE-SPRINT-11.md`.

Doel: alles klaarzetten zodat HorecaPOS aan andere verenigingen verkocht kan worden zodra de
onderneming bestaat. Niets hiervan zet zelf aanmelden of echte betalingen aan: dat blijven
schakelaars in `.env`, die jij omzet.

## 1. Waar we staan

- `/` toont nog de **startpagina van Sprint 0** ("Kassa: Gepland"). Die staat ook live op
  pos.omewiet.be.
- Er is geen uitleg voor gebruikers buiten de update-gidsen.
- Het abonnement wordt via Mollie betaald, maar er komt **geen factuur**. Zolang er geen
  onderneming is, kan dat ook niet: een factuur vraagt een KBO-nummer.
- De verhuis naar andere hosting (`app.omewiet.be`) is beslist "voor later". De code is er klaar
  voor (cron, `APP_URL`); er is nog geen draaiboek.

## 2. Voorstel

### P1. Publieke startpagina (`/`)
- Wat HorecaPOS is en voor wie (verenigingen die niet btw-plichtig zijn), de belangrijkste
  functies, met schermafdrukken uit de e2e-tests.
- **Prijs**: 15 dagen gratis, daarna € 20/maand, maandelijks opzegbaar. De bedragen komen uit
  de configuratie, zodat de pagina en de facturen altijd overeenkomen.
- **Knoppen**:
  - *Gratis proberen*, alleen zichtbaar als `SIGNUP_ENABLED=true`;
  - *Aanmelden* voor bestaande gebruikers: Beheer en Kassa.
- Onderaan staan de links naar de juridische pagina's.
- **Zoekmachines**: `noindex` tot jij `SITE_PUBLIC=true` zet. Ook dan blijven `/beheer`,
  `/kassa`, `/platform` en de API op `noindex`.
- Werkt op gsm, tablet en pc, zonder externe scripts of lettertypes, en zonder cookies of
  tracking.

### P2. Helppagina's (`/help`)
- **Korte artikels** in Markdown (`resources/help/`), met dezelfde veilige weergave als de
  juridische teksten. Onderwerpen:
  - eerste stappen (startcontrole);
  - de kassa (bestellen, afrekenen, splitsen);
  - drankkaart, evenementen, ledenprijzen en vrijwilligers;
  - printer en print-bridge;
  - betaalterminal (Mollie, SumUp, manueel);
  - Z-rapport, kasboek en archief;
  - personeel, PIN en tweestapsverificatie;
  - abonnement, export en opzeggen;
  - "wat als het internet wegvalt" (het terugvalplan in gewone taal).
- **In Beheer** krijgt elk tabblad een **?**-knop die het juiste artikel opent.
- **Zoeken** binnen de helpartikels gebeurt in de browser, zonder server.

### P3. Facturen voor het abonnement
- **Nieuwe tabel `POS_invoices`**:
  - **nummering zonder gaten per jaar** (bv. `2027-0001`);
  - een **momentopname** van verkoper, klant, omschrijving en bedragen;
  - de factuur is **onveranderlijk**. Een correctie gebeurt met een **creditnota**.
- **Wanneer**: na elke geslaagde Mollie-betaling wordt automatisch een factuur gemaakt en per
  e-mail naar de eigenaar gestuurd.
  - In Beheer → Abonnement staat een lijst met *Bekijken / afdrukken / PDF bewaren*.
  - De PDF wordt gemaakt met de afdrukfunctie van de browser, zonder extra bibliotheek op de
    server.
- **Gegevens van de verkoper** komen uit `.env`: naam, rechtsvorm, adres, KBO, btw-status en
  IBAN.
  - Zolang die **leeg** zijn, maakt HorecaPOS **geen facturen**.
  - Mollie-betalingen krijgen dan alleen een **betalingsbewijs**, zoals nu.
  - Zo kan er niets verkeerds vertrekken vóór de onderneming bestaat.
- **Gegevens van de klant**: in Beheer → Abonnement komen velden voor:
  - de officiële naam (bv. "Supportersclub Wit-Zwart vzw");
  - het adres;
  - optioneel een ondernemings- en btw-nummer.
- **Btw op de factuur**: één schakelaar in `.env`. **Welke vermelding juist is, vraag je aan je
  boekhouder.**
  - *Vrijstellingsregeling kleine ondernemingen*: geen btw, met de wettelijke vermelding op de
    factuur.
  - *Btw-plichtig*: 21 % btw, prijs incl. of excl. btw (zie vraag 3).
- **E-facturatie (Peppol)**: sinds 2026 geldt die in België voor facturen tussen
  btw-plichtigen.
  - Je klanten zijn vooral verenigingen die niet btw-plichtig zijn. Daarvoor volstaat
    waarschijnlijk een gewone (PDF-)factuur.
  - Ik bouw **geen** Peppol-koppeling in deze sprint. Wel bewaar ik de gegevens zo dat die later
    kan, via een Peppol-dienstverlener.
  - **Laat je boekhouder bevestigen** wat voor jouw situatie geldt.
- **Platformbeheer**:
  - een lijst van alle facturen;
  - een export per kwartaal (CSV) voor de boekhouding;
  - een creditnota maken.

### P4. Draaiboek verhuis naar `app.omewiet.be`
Dit is een document, `docs/VERHUIS-HOSTING.md`, en geen code. Het beschrijft:
- de nieuwe server klaarzetten, met PHP 8.3+, MariaDB, https en cron voor `scripts/cron.php`;
- de DNS van `app.omewiet.be`;
- de **verhuis van Café De Hoek**:
  - export en import van de database;
  - een korte stop;
  - de toestellen opnieuw openen op het nieuwe adres;
  - de print-bridge en betaalterminal laten wijzen naar het nieuwe adres en de webhook van
    Mollie wijzigen;
- een doorverwijzing van `pos.omewiet.be` naar het nieuwe adres;
- een **controlelijst** en het terugvalplan.

De keuze van de hostingaanbieder blijft bij jou.

### P5. Klaar-voor-lancering-controle (platformbeheer)
- Een tabblad *Lancering* in `/platform` met groen of rood per punt:
  - verkopersgegevens ingevuld;
  - juridische teksten niet meer "CONCEPT";
  - Mollie live-sleutel;
  - e-mail werkt (testmail versturen);
  - https;
  - cron of opportunistische taken liepen de laatste 24 uur;
  - back-ups (handmatig aan te vinken).
- **Pas als alles groen is**, toont het hoe je `SIGNUP_ENABLED` en `SITE_PUBLIC` aanzet.
- Het zet zelf niets aan.

### P6. Kleine afwerking
- **Welkomstmail** na het zelf aanmelden, met de drie eerste stappen en een link naar de hulp.
- In **Beheer → Abonnement** komt "Volgende betaling: € 20 op dd/mm".

## 3. Tests

- PHPUnit voor:
  - de nummering zonder gaten, ook als twee betalingen tegelijk binnenkomen;
  - de onveranderlijkheid van een factuur en de creditnota;
  - "geen verkopersgegevens → geen factuur";
  - `noindex`;
  - de helpweergave.
- Een e2e-test in Chromium: startpagina op de gsm, help, betalen bij de nep-Mollie en daarna
  de factuur bekijken en afdrukken.

## 4. Vragen

1. **Startpagina**: mag `pos.omewiet.be/` de publieke startpagina worden, of moet Café De Hoek
   daar rechtstreeks Beheer en Kassa zien? Mijn voorstel: een startpagina met bovenaan
   *Aanmelden → Beheer / Kassa*.
2. **Naam**: blijft het "HorecaPOS"? Een andere merknaam kan via `APP_NAME`.
3. **Facturen**: weet je al of de onderneming btw-plichtig wordt of de vrijstellingsregeling
   voor kleine ondernemingen gebruikt? Zo niet, dan bouw ik beide en kies je later in `.env`.
4. **Peppol**: akkoord om het nu niet te bouwen en dit aan je boekhouder voor te leggen?
5. **Helppagina's**: zijn er onderwerpen waar je bij Café De Hoek al vragen over kreeg?

## 5. Buiten deze sprint

- De verhuis zelf (P4 is alleen het draaiboek) en het aanzetten van zelf aanmelden.
- Een jaarformule of kortingscodes.
- Peppol.
