# Changelog

Alle noemenswaardige wijzigingen worden hier bijgehouden.
Formaat gebaseerd op [Keep a Changelog](https://keepachangelog.com/nl/1.1.0/); versies volgen [SemVer](https://semver.org/lang/nl/).

## [Unreleased]

### Sprint 26: kiosk B (QR-code, talen, menu's, suggesties, papier)
- **Betalen met een QR-code** (Bancontact via Mollie) op de kiosk. De QR-code bevat de betaallink
  van Mollie; na het betalen gaat de gsm naar de bedankpagina `/betaald` (NL/FR/EN). Webhook en
  opvolging zoals bij de terminal; de server haalt de status altijd zelf op.
  - Mollie-sleutel voor QR ook naast een SumUp-terminal (Beheer → Betaalterminal → *QR-code op de
    kiosk*); vereist een https-`APP_URL`.
  - Na 3 minuten zonder betaling annuleert de kiosk; met de oefenterminal een oefen-QR.
  - Terugbetalen via de aanbieder van de betaling zelf.
- **Per kiosk**: betaalwijze (kaart en QR, alleen kaart, alleen QR) en standaardtaal.
- **Talen NL/FR/EN** op de kiosk, met een taalkeuze op het startscherm. Vertalingen van
  categorieën, producten, varianten, extra's en menu's in Beheer → Catalogus → **Vertalingen**
  (zonder vertaling: Nederlands). Allergenen ook in het Engels.
- **Menu's met een eigen prijs** aan de kassa en op de kiosk (Beheer → Catalogus → **Menu's**):
  2 tot 6 onderdelen, keuzes met meerprijs, eigen meeneemprijs.
  - Verkocht als gewone regels per onderdeel; de menuprijs wordt verdeeld over de onderdelen
    (prijsbron `menu`), extra's komen erbovenop. De server rekent; zonder internet blijft de prijs
    van de kassa, met een markering bij een verschil.
  - Eén onderdeel annuleren annuleert het hele menu. Een verkocht menu kan alleen gearchiveerd
    worden.
  - Een kioskmenu mag geen alcohol, waarborg, drankkaart of lidgeld bevatten.
- **Suggesties op de kiosk**: "Maak er een menu van?" en "Iets erbij?" (tot 4 producten per
  product).
- **Print-bridge 1.1** leest de papiersensor (ESC/POS `DLE EOT 4`): "Papier op" als fout en
  "Papier bijna op" als waarschuwing in Beheer → Printers. De kiosk zegt dan "geen bon, onthoud
  je nummer".
- Migratie `2026_12_26_000001_kiosk_b.sql`. Docs: `docs/KIOSK.md`, `docs/UPDATE-SPRINT-26.md`,
  hulpartikels *Kiosk* en *Handleiding Beheer*. Tests: `tests/Integration/Sprint26Test.php`,
  `tests/Unit/PrintBridgePaperTest.php`, `tests/e2e/s26-e2e.js`.
- **Startpagina** (NL/FR/EN): functietegels *Kiosk*, *Menu's met een eigen prijs* en *Bekers en
  leeggoed*, de kioskprijs bij de prijs, twee nieuwe vragen. Handleidingen bijgewerkt: kassa,
  bediening, betaalterminal (QR-code), printer (papier op) en hardware.
- Test `Sprint21BTest` maakte soms een vals alarm (het willekeurige CSRF-token bevatte de cijfers
  van de PIN); de controle kijkt nu alleen naar de rest van het antwoord.

### Sprint 25: module Kiosk (zelf bestellen en betalen)
- Nieuw toesteltype **Kiosk** met een technische medewerker "Kiosk <naam>" (geen PIN, niet in
  Team, kan niet aanmelden).
- Catalogus: vinkjes **Op de kiosk** en **Bevat alcohol**, en een **foto** per product (max.
  500 kB, in de databank). Alcohol, drankkaarten, lidgeld en losse waarborgen komen nooit op de
  kiosk; de server controleert dat ook bij het bestellen.
- Kioskpagina `/kiosk` voor een staand aanraakscherm:
  - wachtscherm, hier opeten of meenemen, kaart met categorieën en foto's;
  - keuzes en extra's, mandje (waarborg komt vanzelf mee);
  - betalen op de terminal, daarna het bestelnummer;
  - na 90 s zonder aanraking terug naar het begin.
- **Eerst betaald, dan pas naar de keuken.** De server rekent de prijs. Na de betaling maakt hij in
  één transactie de bestelling, het ticket (zonder kassalade) en het afhaalnummer. Dat is
  idempotent en loopt ook via de cron-taak `kiosk`, als de kiosk wegvalt na het betalen.
- Klantenbon met het afhaalnummer bovenaan, op de bonprinter van de kiosk.
- Beheer → Toestellen:
  - kiosk tijdelijk sluiten of openen;
  - maximumbedrag per bestelling (standaard € 150);
  - de prijs zien voordat je een kiosk toevoegt.
- Ook voor een kiosk: betaalterminal en bonprinter koppelen.
- **Aanrekening per kiosk per maand**, met een regel op de factuur. Platformbeheer: prijs per
  vereniging of gratis (knop Kiosken).
- `scripts/kiosk-pi-setup.sh`: Raspberry Pi 5 met cage en Chromium in kioskmodus, scherm draaien,
  elke nacht opnieuw opstarten. Niet getest op echte hardware.
- Docs: `docs/KIOSK.md`, hulpartikel *Kiosk*. Tests: `tests/Integration/KioskTest.php`.

### Stresstest en deadlock bij veel kassa's tegelijk
- `scripts/stresstest.php`: gesimuleerde kassa's (1 tot 10) koppelen, melden een medewerker aan
  met de PIN (verborgen ingave of `STRESS_PIN`), openen de lade en verkopen in een lus:
  doorsturen, afrekenen cash of met de **oefenterminal**, status opvragen. Overzicht per stap
  (fouten, mediaan, 95 %, max) en een beoordeling.
  - Weigert een omgeving zonder testbanner, tenzij `--ook-productie` en `PRODUCTIE` typen.
  - Gebruikt nooit een echte terminal.
  - Eerst één kassa: bij een foute PIN starten de andere niet, zodat de medewerker niet
    geblokkeerd raakt.
- **Bevinding en correctie**: met 8 kassa's op volle snelheid gaf MariaDB af en toe een deadlock
  (HTTP 500 bij doorsturen of afrekenen).
  - `Database::transaction()` probeert nu opnieuw bij een deadlock (1213) of een verlopen
    vergrendeling (1205), maar alleen als de aanroeper dat vraagt.
  - Gevraagd bij doorsturen, afrekenen en pro-forma (3 keer), die alleen in de database werken.
  - Niet bij terugbetalen, want dat spreekt de betaalprovider aan.
- `docs/STRESSTEST.md`: werkwijze op de testomgeving, opruimen, en een controlelijst voor de
  hardware (kassa's, wifi, zonder internet, printers en print-bridge, betaalterminal, keukenscherm).

### Docker-installatie (productie en testomgeving)
- Keuzes uitbater: VPS met Linux (x86-64); productie én testomgeving; bestaande **Nginx Proxy
  Manager** in Docker (HorecaPOS komt in het netwerk van NPM); MariaDB in een container; bouwen
  op de server (`git pull` + `docker compose up -d --build`); elke nacht een dump, 14 dagen,
  externe kopie met rclone; cron-container; eigen SMTP-server; in test alleen echte mail naar
  een lijst.
- `docker/Dockerfile`:
  - PHP 8.5 + Apache, `pdo_mysql`, opcache;
  - Apache draait als `www-data` op poort 8080;
  - geen `.env`, tests of installatiekit in het image.
- `compose.yaml` met vier diensten:
  - `app` voert bij de start openstaande migraties uit;
  - `cron` draait elke minuut `scripts/cron.php`;
  - `db`: MariaDB 10.11;
  - `backup` maakt een gzip-dump naar `./backups`, `BACKUP_KEEP_DAYS`.
- Andere compose-bestanden:
  - `compose.npm.yaml`: netwerk van NPM, naam `<project>-app`;
  - `compose.local.yaml`: alleen 127.0.0.1.
- Scripts:
  - `docker/init-env.sh`: `.env` met willekeurige geheimen, op de server zelf, nooit getoond;
    zoekt het NPM-netwerk en het subnet;
  - `update.sh`: dump, pull, build, wachten op gezond;
  - `restore.sh`: met veiligheidsdump;
  - `copy-prod-to-test.sh`: productie alleen lezen; in test de betaalsleutels gewist en
    uitgeschakeld.
- **`APP_TRUSTED_PROXIES`** (IP's of CIDR): `X-Forwarded-For`/`-Proto` alleen aanvaard als het
  verzoek van die proxy komt. Het client-IP is het eerste niet-proxy-adres van rechts. Leeg =
  zoals vroeger (one.com).
- **Testomgeving** (`APP_ENV=staging`):
  - een oranje rand en het label "TESTOMGEVING";
  - "TEST ·" in de titel.
- **`MAIL_ALLOWLIST`**:
  - alleen die adressen of domeinen krijgen echt mail;
  - de rest gaat naar `storage/logs/mail.log` met "[TESTOMGEVING, niet verstuurd]";
  - in staging is een lege lijst = niets versturen.
- Draaiboek `docs/DOCKER.md`: installatie, NPM, eerste aanmelding, testomgeving, verhuis van
  one.com (APP_KEY behouden), back-ups en rclone, terugzetten, updates, beheer, beveiliging,
  problemen, terugvalplan.
- Browsertests: `E2E_BASE`, `E2E_RESOLVE` en `E2E_SQL` om tegen een andere installatie te testen.

### Sprint 24: jaaroverzicht voor de algemene vergadering
- Keuzes uitbater: (5a) bankverrichtingen **niet** in het jaaroverzicht (alleen wat in HorecaPOS
  staat); (6b) boekjaar instelbaar.
- Migratie `2026_12_22_000001_annual_report`:
  - `POS_organizations.fiscal_year_start_month` (1–12);
  - `POS_categories.annual_heading` (rubriek voor ontvangsten);
  - `POS_cash_categories.annual_heading` (alle 7 rubrieken).
- Beheer → Cijfers → **Jaaroverzicht**: staat van ontvangsten en uitgaven volgens het
  minimumschema voor kleine vzw's, met het vorige boekjaar ernaast:
  - ontvangsten: lidgelden, giften, subsidies, andere;
  - uitgaven: goederen, bezoldigingen, andere.
- Standaardrubrieken:
  - verkoop telt als andere ontvangsten (lidgeldproducten altijd als lidgelden);
  - kasboek in telt als andere ontvangsten, kasboek uit als goederen.
- Extra lijnen in het overzicht:
  - drankkaart vooraf betaald min verbruikt;
  - afgeboekte waarborgen;
  - afrondingsverschillen;
  - kosten van evenementen.
- Verder in het overzicht:
  - verkoop per categorie, kasboek, evenementen en betaalwijzen;
  - per maand (grafiek en tabel);
  - wat openstaat op het einde: drankkaarten, saldo van leden, waarborgen bij gasten, leeggoed
    bij leveranciers, kasverschillen.
- Afdrukken als **PDF** (eigen afdrukweergave, A4), **Excel (xlsx)** en **CSV**.
  - `XlsxWriter`: zonder extra bibliotheek, bedragen als getal met 2 decimalen.
  - Audit `report.annual.export`.
- Instellingen:
  - boekjaar: recht `organization.manage`;
  - rubrieken: recht `club.manage`;
  - audit `report.annual.settings`.
- Hulpartikel *Jaaroverzicht*; handleiding beheer bijgewerkt.

### Sprint 23: waarborgen en leeggoed
- Keuzes uitbater:
  - (1b) algemene waarborgartikels (beker, fles, bak);
  - (2a) automatisch mee via een koppeling op de variant;
  - (3b) leeggoed bij de drankenhandel in deze sprint;
  - (4b) terug cash of als vakjes op de drankkaart van een lid.
- Migratie `2026_12_21_000001_deposits`:
  - `is_deposit` op product en bestelregel;
  - `deposit_variant_id`/`deposit_qty` op de variant;
  - `POS_daily_sales.deposit_cents`;
  - ladebeweging `deposit_return`;
  - lidbeweging `deposit`;
  - `POS_deposit_returns` en `POS_deposit_return_lines` (teruggave en afboeken);
  - `POS_suppliers` en `POS_supplier_empties`.
- **Kassa**:
  - de waarborg komt automatisch mee ("waarborg · automatisch") en volgt het aantal;
  - Menu ☰ → **Leeggoed terug**: cash uit de lade (geweigerd als de lade te weinig heeft) of
    vakjes op het saldo van een lid;
  - zonder internet: alleen cash, later doorgestuurd (één keer).
- **QR-menu**: "+ € x waarborg", inbegrepen in het totaal.
- Een waarborg is **geen omzet**:
  - apart op X/Z, in de dagtabel, rapporten en het evenementrapport;
  - btw-label D, niet naar keuken of bar.
- Beheer → Verkoop → **Waarborgen en leeggoed**:
  - uitgegeven, terug, afgeboekt en nog uit per artikel;
  - niet teruggebracht afboeken (wordt inkomsten, recht `club.manage`);
  - leveranciers en leeggoed (geleverd/teruggegeven, saldo tegoed, recht `stock.manage`).
- Hulpartikel *Waarborgen en leeggoed*; handleiding kassa bijgewerkt.
- Nieuwe tabellen in `OrganizationData` (export, verwijderen) en de nulstelling van
  proefgegevens.

### Sprint 21B: kassa zonder internet, deel 2
- **Wisselen met PIN zonder internet** (keuze 1b):
  - wie zich met internet op een kassa, tablet of handheld aanmeldt (niet eigenaar of manager),
    kan daarna nog **24 uur** op **dat toestel** zonder internet aanmelden (nooit langer dan de
    einddatum van een vrijwilliger);
  - het toestel bewaart een afgeleide van de PIN (PBKDF2-SHA-256, 100 000 rondes, eigen zout),
    nooit de PIN zelf; 5 foute pogingen zonder internet = wachten op internet;
  - de server geeft per medewerker een kenmerk (`offline_tag`, HMAC van PIN-hash,
    sessieversie, einddatum en toestel): nieuwe PIN, gedeactiveerd of andere rol = de kassa wist
    die gegevens bij de volgende verbinding;
  - zonder internet staan wie niet mag aanmelden grijs; vergrendelen (ook automatisch) kan als
    iemand terug kan aanmelden;
  - internet terug na een wissel zonder internet: de kassa vergrendelt ook op de server en vraagt
    opnieuw aan te melden, zodat niets op naam van de vorige medewerker gebeurt;
  - doorgestuurde handelingen vermelden `offline_login`; audit `auth.pin.offline` per medewerker;
    een eigenaar of manager die toch zo binnenkwam: markering `permission`.
- **Roep af** (keuze 4): na een bestelling zonder internet toont de kassa per keuken/bar wat er
  mondeling moet doorgegeven worden.
- **Dagafsluiting waarschuwt** (keuze 3):
  - elke aanvraag van de kassa vermeldt hoeveel er nog te versturen is (kop `X-Offline-Pending`);
    migratie `2026_12_13_000001`: `POS_devices.offline_pending`, `offline_pending_since`;
  - het X-rapport toont toestellen met wachtende verkopen of die de laatste 6 uur gebruikt werden
    maar al 3 minuten niets lieten horen; het Z-rapport vraagt dan een bevestiging
    (`confirm_offline`, anders 409 `offline_pending`).
- Hulpartikels *Storing* en *Handleiding kassa*, `docs/TERUGVALPLAN.md` bijgewerkt.
- **Update in één keer**: kit `installatiekit/sprint-21b` met `21b-migraties-10-tot-21b.sql` en
  `docs/UPDATE-SPRINT-21B.md` (Sprint 9 + Live → 21B, 39 migraties).

### Sprint 21A: kassa zonder internet
- Keuzes uitbater: (1b) offline PIN-wissel alleen voor wie de laatste 24 u op dit toestel
  aanmeldde, niet voor eigenaar/manager (komt in 21B); (2) offline afrekenen met cash en kaart
  (manueel); (3) Z waarschuwt bij wachtende offline verkopen, late verkopen gaan naar de volgende
  dag; (4) keuken: wat binnen 15 min doorkomt gaat naar de keuken, ouder wordt als geserveerd
  geboekt; (5) in twee delen (21A, 21B).
- **Kassa opent zonder internet**: service worker (`/kassa-sw`, via een PHP-route zodat de
  strikte CSP van statische bestanden blijft) bewaart de kassapagina en de scripts; netwerk
  eerst, na 4 s de bewaarde versie. Catalogus, zaalplan, favorieten en open bestellingen worden
  per toestel in IndexedDB bewaard.
- **Bestellen en afrekenen zonder internet**: een oranje balk "Geen internet"; bestellen op
  tafels en aan de toog; afrekenen met **cash** (afgerond op 5 cent) of **kaart (manueel)**; een
  voorlopig ticketnummer per toestel (`T<toestel>-0001`); geen korting, drankkaart, terminal of
  afdrukken zolang het offline is. Herladen zonder internet verliest niets.
- **Doorsturen**: als het internet terug is, stuurt de kassa alles in volgorde door
  (`POST /api/v1/pos/offline`, 50 per keer, elke 15 s geprobeerd). Elke handeling telt één keer
  (`batch_uuid`, `ticket_uuid`, regel-`uuid`), ook bij opnieuw versturen.
- **Conflicten** worden niet geweigerd maar geboekt en gemarkeerd: prijs gewijzigd, product niet
  meer beschikbaar, tafel intussen bezet (wordt een extra rekening A–D op die tafel), bestelling
  intussen gesloten of samengevoegd, dubbel betaald, laat (na het Z-rapport: volgende
  bedrijfsdag), geen lade open, klok van het toestel fout, medewerker inactief, bedrag anders.
  Wat echt niet kan (onbekende medewerker, ongeldige gegevens) wordt bewaard als "niet geboekt".
- Ticket krijgt `offline_ref` (voorlopig nummer) en `sold_at` (echt tijdstip); het dagboek
  (hash-keten) blijft sluitend.
- **Beheer → Cijfers → Offline verkopen**: lijst van gemarkeerde en niet geboekte verkopen met
  uitleg in gewone taal, per vestiging; **Nagekeken** met een notitie (recht Dagafsluiting,
  in de audit-log). `GET /api/v1/offline-issues`, `POST /api/v1/offline-issues/{id}/resolve`.
- Migratie `2026_12_12_000001_offline_sales`: `POS_tickets.offline_ref/sold_at/offline_flags`,
  nieuwe tabel `POS_offline_issues` (ook in export, verwijderen en nulstelling).
- Online stuurt de kassa nu ook de `uuid` van elke regel mee; dezelfde regel twee keer geeft
  422.
- Hulpartikel *Storing*: "Internet of wifi weg" herschreven; `docs/TERUGVALPLAN.md` bijgewerkt.
- **Update in één keer**: kit `installatiekit/sprint-21a` met `21a-migraties-10-tot-21a.sql` en
  `docs/UPDATE-SPRINT-21A.md` (Sprint 9 + Live → 21A, 38 migraties).

### Sprint 20: automatische back-up, bewaking, handleiding
- **Automatische back-up (A)**:
  - migratie `2026_12_11_000001`: `POS_backups`;
  - taak `backup` (elke minuut bekeken): 's nachts (2–7 u) of na een Z-rapport, en altijd als
    de laatste geslaagde back-up ouder is dan 30 uur; na een mislukte pas na een uur opnieuw;
  - in stappen van ± 1 s naar één `.sql.gz` in `storage/backups/` (met `.htaccess`
    "Require all denied"); `GET_LOCK` tegen gelijktijdige stappen; `scripts/cron.php` maakt een
    lopende back-up meteen af;
  - bewaren: de laatste 7 en één per week voor 4 weken;
  - platformbeheer → **Bewaking en back-ups**: lijst, **Nu back-up maken** (toont "tabel X van
    Y"), downloaden (in het platform-auditlog);
  - startcontrole lancering: automatische back-up gelukt in de laatste 30 uur; "back-up
    gecontroleerd" is 90 dagen geldig;
  - `docs/BACKUP.md`: wat erin zit, bewaren, terugzetten met phpMyAdmin.
- **Bewaking (B)**:
  - `POS_error_events`: onverwachte fouten (500) en mislukte taken, gegroepeerd per plaats in de
    code, **zonder** foutboodschap, invoer of persoonsgegevens; routes met getallen en codes
    vervangen;
  - taak `monitor.digest` (elk uur): e-mail naar de platformbeheerders en `MONITOR_EMAIL` bij
    nieuwe fouten en als de back-up mislukt of te oud is (hoogstens één per dag);
  - overzicht in platformbeheer: toestand, ontvangers, alle achtergrondtaken (ook die nog nooit
    liepen) en fouten.
- **Handleiding (D)**:
  - drie nieuwe hulpartikels met 56 schermafdrukken: *Handleiding beheer*, *Handleiding kassa*
    (toog) en *Handleiding bediening* (gsm), gemaakt in een demovereniging;
  - hulpartikels tonen afbeeldingen alleen uit `resources/help/img/` (strikte bestandsnaam, geen
    paden of externe adressen), met bijschrift; afdrukbaar;
  - `tools/handleiding/`: schermafdrukken en PDF opnieuw maken (alleen op een verse
    demo-installatie);
  - PDF `HorecaPOS-handleiding.pdf` (37 bladzijden) in de update-kit.
- **Epson-testlijst (C)**: `docs/EPSON-TESTLIJST.md`, om printen zonder pc op een echte
  printer na te gaan.
- **Update in één keer**: kit `installatiekit/sprint-20` met `20-migraties-10-tot-20.sql` en
  `docs/UPDATE-SPRINT-20.md` (Sprint 9 + Live → 20).
- Opgelost: in hulpartikels werden tekens als ★ en Å verminkt (regels splitsen op byte 0x85).

### Sprint 19: Beheer v2, dagtabel, update in één keer
- Keuze uitbater: variant B (donkergroene zijbalk) uit `docs/mockups/beheer-v2.html`; de
  prijszetting (voorstel B) wacht nog.
- **Beheer v2 (A)**:
  - zijbalk met iconen per groep (Verkoop, Cijfers, Vereniging, Team, Toestellen, Instellingen),
    je naam en initialen onderaan, hulp en afmelden;
  - paginakop met groep en titel;
  - kaarten, rustige knoppen in tabellen, initialen en statuslabels bij Personeel;
  - donkere modus;
  - op een gsm: menu met de knop linksboven.
  - Iconen als SVG-sprite en balkhoogtes als klassen: geen inline stijl of script (CSP blijft
    strikt). Nieuw stijlblad `resources/css/admin.css`, alleen voor Beheer, platform en
    aanmelden; de kassa verandert niet.
  - **Start**: omzet van vandaag met vergelijking met dezelfde weekdag vorige week, tickets,
    gemiddeld ticket, fooien, open bestellingen en tafels, de laatste 7 dagen als staafjes, en
    de startcontrole ernaast. Nieuw: `GET /api/v1/analytics/dashboard` (recht `reports.view`).
  - Platformbeheer en `/aanmelden` in dezelfde stijl.
- **Dagtabel (D)**:
  - migratie `2026_12_10_000001`: `POS_daily_sales` en `POS_daily_product_sales`;
  - een dag tot en met het laatste Z-rapport (die kan niet meer veranderen) wordt één keer
    samengevat: meteen na de Z, en de achterstand per 31 dagen via de taak `daily.sales`
    (elk uur);
  - rapporten (overzicht, per dag, producten) en Start lezen de tabel en rekenen alleen de dagen
    na de laatste Z live. Resultaten identiek aan vroeger; productrapport 12 maanden ± 0,6 s →
    ± 50 ms.
- **Update in één keer (C)**: kit `installatiekit/sprint-19` met `20-migraties-10-tot-19.sql`
  (Sprint 10 tot 19 samen) en `docs/UPDATE-SPRINT-19.md`, getest op een kopie van het
  live-schema met een jaar gegevens, inclusief terugzetten.
- Opgelost: bij "Alle vestigingen" in Rapporten kon de tabel twee keer verschijnen als twee
  aanvragen kort na elkaar kwamen; nu telt alleen het antwoord op de laatste aanvraag.

### Sprint 18: snelheid en verharding
- Gebaseerd op de audits van december 2026 (`docs/audit/`); voorstel en keuzes in
  `docs/datamodel/sprint-18-voorstel.md`. Geen nieuwe functies; aan de kassa verandert alleen de
  PIN-wijziging voor eigenaars en managers.
- **Sneller (A)**:
  - afrekenen, zaalplan en "geserveerd" gebruiken altijd de juiste index (`FORCE INDEX`);
  - keukenscherm leest alleen open bestellingen (`STRAIGHT_JOIN` vanuit `POS_orders`);
  - favorieten en het productrapport (periode tot 3 maanden) gebruiken een vaste index op de
    varianten: MariaDB las anders soms per bestelregel alle varianten;
  - vaste index of joinvolgorde waar MariaDB een slecht plan koos: ticketlijst, "Bediend",
    personeelsrapport, telling van tafeldelen (keukenscherm 255 → 6 ms);
  - migratie `2026_12_06_000001`: indexen `ix_pos_order_lines_created` en
    `ix_pos_order_lines_voided` (favorieten, X-rapport, activiteit);
  - nieuwe taak `db.analyze`: wekelijks 's nachts (02–07 u) `ANALYZE TABLE` op de 10 grootste
    tabellen;
  - één `SET` bij het openen van de databankverbinding in plaats van drie.
- **Hosting (B)** in `public/.htaccess`:
  - JS, CSS, lettertypes en afbeeldingen een jaar in de cache (`immutable`); hun URL draagt al
    een versienummer;
  - gzip via `mod_deflate`;
  - CSP en HSTS ook op statische bestanden;
  - `LimitRequestBody` 12 MB.
  - In PHP: aanvragen boven 12 MB, of boven `post_max_size` als die lager is, krijgen **413**
    zonder dat de inhoud gelezen wordt.
- **Minder aanvragen (C)**:
  - `GET /api/v1/pos/status` (printers, betaalterminal, lage voorraad) vervangt drie aanvragen;
    met ETag/304;
  - kassa, keukenscherm en Beheer vragen niets op zolang het scherm verborgen is, en verversen
    meteen bij terugkeer;
  - Beheer laadt één gebundeld script (`beheer.bundle.js`) in plaats van 19.
- **Beheer (D)**:
  - de dagboekcontrole in het archief leest tickets per 500: 1 maand ging van 12 453 naar
    ± 30 queries; de inhoud van de ZIP blijft gelijk;
  - voorraad: "laatste beweging" via de nieuwste id;
  - ledenrapport: omzet van leden vanuit de tickets van de periode.
- **Beveiliging (E)**:
  - QR-bestellen: hoogstens 10 per uur per tafel en IP-adres, 60 per uur per IP-adres;
  - PIN-blokkade loopt op: 5 min → 30 min → 4 uur. Vanaf de 3e blokkade in 24 uur krijgt de
    eigenaar een e-mail. In **Team → Personeel** staat dan een knop **Blokkade opheffen**;
  - eigenaars en managers gebruiken een **PIN van 6 cijfers**. Een kortere PIN werkt nog één
    keer: de kassa vraagt dan meteen een nieuwe (twee keer intikken). Het keukenscherm verwijst
    naar de kassa;
  - aanmelden in Beheer: de blokkade na 5 foute pogingen geldt per e-mailadres **en IP-adres**,
    zodat een vreemde de eigenaar niet kan buitensluiten; daarnaast hoogstens 50 pogingen per
    uur per e-mailadres;
  - de ± 10 000 meest gebruikte wachtwoorden (zxcvbn, MIT-licentie, aangevuld met Nederlandse
    en Franse woorden) worden geweigerd, ook met cijfers of tekens ervoor of erna;
  - één CSV-functie overal (X/Z, leden, facturen, vestigingen), met neutralisatie van formules;
  - dagelijkse e-mail bij blokkades aan de eigenaar(s) en één samenvatting aan platformbeheer,
    zonder IP-adressen; nieuwe regel "Blokkades bij het aanmelden" op tabblad **Start**.
- Opgelost: Apache kent status 419 niet en stuurde 500. Daardoor gebeurde de automatische nieuwe
  poging bij een verlopen beveiligingstoken niet. De statusregel wordt nu volledig gezet, en de
  schermen proberen ook opnieuw op basis van de foutcode.

### Sprint 17: meerdere vestigingen
- Keuze uitbater: € 10/maand per extra vestiging, vanaf de volgende betaling (geen pro rata);
  QR-module per vestiging; niet gratis tijdens de proef (één vestiging); leden en drankkaarten
  gedeeld; hoogstens 10 vestigingen.
- Migratie `2026_12_05_000001`: `POS_subscriptions.location_price_cents` (standaard 1000),
  `locations_complimentary`, `max_locations`; `POS_locations.closed_at`.
- **Beheer → Instellingen → Vestigingen** (eigenaar):
  - toevoegen, met de nieuwe maandprijs vooraf getoond en bevestigd (de server weigert zonder
    bevestiging van het juiste bedrag); de eigenaar wordt er eigenaar, er komt een zaal "Zaal";
  - wijzigen;
  - sluiten (naam typen; niet met open kassalade of bestelling; toestellen ingetrokken, QR uit;
    daarna alleen lezen: rapporten, journaal, audit-log);
  - heropenen; verwijderen alleen zonder historiek, toestellen of printers.
- **Abonnement**: maandprijs = abonnement + extra vestigingen + QR-module × vestigingen met QR.
  Elke wijziging werkt het Mollie-abonnement bij (vanaf de volgende betaling) en stuurt een e-mail
  met de nieuwe maandprijs. Het scherm Abonnement toont de opbouw.
- **Facturen** met meerdere onderdelen krijgen echte factuurregels (één per onderdeel). Opgelost:
  met drie onderdelen werd de omschrijving te lang en mislukte de factuur.
- **Team → Personeel → Rollen**: per vestiging een rol of "geen toegang".
- **Rapporten → "Alle vestigingen (samen)"**: omzet per vestiging en totaal (ook gesloten
  vestigingen), met CSV. Kassa (X/Z), journaal en archief blijven per vestiging.
- **Platformbeheer**: kolom Vestigingen en knop "Vestigingen" (toeslag, gratis, maximum).
- Help: nieuw artikel "Meerdere vestigingen".

### Sprint 16: hardware en printen zonder pc
- Keuze uitbater: aanraden (A), kopen (B) en huren (C) samen; geen vaste webwinkel (algemeen
  linkveld); huren van **donderdag tot maandag**; via de website alleen een **aanvraag**; alleen
  **Epson** Server Direct Print (geen Star); de echte printertest doet de uitbater zelf.
- Migratie `2026_12_04_000001`: `POS_hw_products` (met startcatalogus van 15 toestellen, allemaal
  "compatibel" tot ze echt getest zijn), `POS_hw_bundles`, `POS_hw_bundle_items`, `POS_hw_units`,
  `POS_hw_orders`, `POS_hw_order_lines`, `POS_hw_rentals`, `POS_hw_rental_units`,
  `POS_hw_requests`, `POS_invoice_lines`; `POS_printers.driver` krijgt `epson_sdp`, `address` mag
  leeg zijn, nieuwe kolom `sdp_token_hash`.
- **Printen zonder pc** (Epson Server Direct Print, bv. TM-m30III): de printer haalt de bonnen zelf
  op via een geheim adres (alleen de SHA-256 bewaard); zelfde wachtrij, opnieuw proberen en
  reserveprinter als de print-bridge. Beheer → Printers: keuze "via pc" of "zonder pc", het adres
  één keer getoond, knop "Nieuwe sleutel".
- **Beheer → Toestellen → Hardware**: advies op maat (uit de huidige instellingen: geen printer,
  printer via pc, afdeling zonder printer of scherm, geen betaalterminal, leden, QR-bestellen,
  evenement binnen 30 dagen), catalogus met labels getest/compatibel/niet ondersteund en
  partnerlinks (`rel="sponsored"`, met uitleg), kopen en huren, "Mijn bestellingen en huur".
- **Kopen** (`HARDWARE_SALES_ENABLED`, standaard uit): pakketten, afhalen of verzenden, betalen via
  Mollie, factuur met regels, e-mails; platformbeheer zet "verzonden/klaar" en "geleverd";
  annuleren vóór verzending met terugbetaling en creditnota.
- **Huren** (`HARDWARE_RENTAL_ENABLED`, standaard uit): donderdag tot maandag, beschikbaarheid per
  stuk (serienummer, nooit dubbel verhuurd), reservering vervalt na een uur zonder betaling, huur +
  borg + verzending in één betaling (factuur zonder de borg), bij "meegegeven" worden de printers
  zonder pc klaargezet bij de vereniging, herinnering de dag voor het terugbrengen, afsluiten met
  borg terug min schade (aparte schadefactuur) en de huurprinters uitgeschakeld.
- **Website `/hardware`** (ook `/fr/hardware`, `/en/hardware`): catalogus, pakketten, keuzehulp
  "Welke hardware heb ik nodig?" en een aanvraagformulier zonder account (honeypot, 5 per uur per
  IP, ingekort IP-adres, na een jaar gewist, e-mail naar platformbeheer).
- **Platformbeheer → Hardware**: aanvragen, bestellingen, verhuur, catalogus (met foto tot 500 kB,
  in de databank), pakketten en voorraad.
- `scripts/pi-setup.sh`: print-bridge als dienst op een Raspberry Pi.
- Help: nieuw artikel "Hardware"; "Printer" uitgebreid met "zonder pc" en de Raspberry Pi.
- Test hersteld: `QrOrderingTest`/`QrPointTest` controleerden "niet leesbaar bewaard" met
  `LIKE 'T%'`, wat soms toevallig faalde (versleutelde base64 kan met T beginnen); nu exact.

### Verbeterd: verlopen sessie in Beheer en platformbeheer
- Gemeld door de uitbater: na het verlopen van de sessie kon je in Beheer nog door de menu's en
  oude gegevens bladeren (de server weigerde wel elke aanvraag).
- Nu: krijgt het scherm "niet aangemeld" (401) terug, dan wordt de pagina meteen leeggemaakt en
  verschijnt het aanmeldscherm met "Je sessie is verlopen". Daarnaast meldt Beheer zich zelf af
  na 30 minuten zonder activiteit of na 12 uur (tijden van de server, via `/api/v1/auth/me`),
  ook op de server. Hetzelfde voor platformbeheer.

### Sprint 15 (deel A): QR-bestellen zonder tafel
- Migratie `2026_12_03_000001`: `POS_qr_points` (naam, vestiging, code, aan/uit, eventueel
  evenement); `POS_guest_orders` hoort bij een tafel óf een QR-punt, met de voornaam van de gast.
- Beheer → Verkoop → QR-bestellen → **QR-punten zonder tafel**: bv. "Toog" of "Feesttent", altijd
  of alleen tijdens een evenement; aan/uit, nieuwe code; afdrukken als affiche.
- Gast: geeft een voornaam, krijgt na bevestiging een bestelnummer en ziet "Klaar om af te
  halen". Aan de kassa wordt het een toogbestelling met die naam.
- Grenzen per toestel (één bestelling per 30 s per IP-adres aan een punt) in plaats van per tafel.

### Sprint 15 (deel B): nieuwe startpagina
- Keuze uitbater: richting C (rustig en modern) met ideeën 1, 2, 4, 6, 7, 8, 9, 10, Frans en
  Engels, en een demovereniging.
- Startpagina (`/`, `/fr`, `/en`, met hreflang): mini-demo van de kassa (tikken, ticket rekent
  mee), "Scan mij" (QR-code naar de demotafel), in 3 stappen aan de slag (met tekeningen),
  functies, prijs met de QR-module, veelgestelde vragen, getuigenis (alleen als
  `SITE_TESTIMONIAL_QUOTE` ingevuld is), feestmodus (kerst, carnaval, zomer, nieuw clubjaar;
  bekijken met `?seizoen=…`), donker thema volgens het toestel.
- Lettertype Manrope zelf gehost (`resources/fonts`, OFL-licentie); de pagina laadt niets van
  andere diensten.
- **Demovereniging** (Platformbeheer → *Demovereniging aanmaken*): "Café De Proef (demo)", zonder
  gebruikers; QR-bestellingen worden meteen bevestigd en na 20 seconden "klaar", zonder echte
  bestelling; elke dag gewist (periodieke taak `demo.reset`).
- Eerste installatie (gratis vereniging) krijgt ook de QR-module gratis.

### Sprint 14: bestellen via QR en tafels splitsen
- Voorstel S1–S10 goedgekeurd: module € 10/maand, Café De Hoek gratis, personeel bevestigt,
  geen online betalen in deze sprint, naam per rekening, max. 4 delen per tafel.
- Migratie `2026_12_02_000001`: `table_part` en `label` op `POS_orders` (max. 1 open
  bestelling per tafel **en deel**), tafelnaam tot 40 tekens, QR-code per tafel, instellingen per
  vestiging, `on_qr_menu` per product, `POS_guest_orders` en `POS_guest_order_lines`, de module
  in `POS_subscriptions` (gratis voor wie al gratis was).
- **Tafels splitsen** (S8): aan de kassa **Splitsen** → gekozen regels naar een nieuwe rekening
  (5B, 5C, 5D) of naar een bestaand deel; afgerekende regels blijven staan. "5B" zolang de tafel
  gesplitst is, ook op de keukenbon en het keukenscherm.
- **Naam per rekening** (S9): knop **Naam** (bv. "Jan"), met aantal gasten; op tegel, keukenbon
  en keukenscherm, niet op het ticket; 30 dagen na afrekenen gewist.
- **Bestellen via QR** (S1–S5): QR-kaartjes per tafel (Beheer → Verkoop → QR-bestellen), een
  bestelpagina voor de gast zonder account of cookies (menu, allergenen, mandje, status, rekening
  van de tafel), aan de kassa een knop **QR** met teller: aanvaarden (naar keuken en bar) of
  weigeren met reden; vervalt na 30 minuten; grenzen tegen misbruik.
- **Module** (S6): Instellingen → Abonnement → **Module nemen/opzeggen**; Mollie-bedrag
  aangepast; factuur met twee regels; platformbeheer "QR gratis aan/uit".
- Hulpartikel "Bestellen via QR en tafels splitsen".

### Sprint 13: Beheer opruimen
- Voorstel R1–R4 goedgekeurd: "Gang" blijft altijd zichtbaar; drankkaart en ledenbeheer staan
  standaard uit; verwijderen met geschiedenis = verbergen; nieuwe indeling van de tabbladen.
- Migratie `2026_11_27_000001`: functies per vereniging (`feature_tokens`, `feature_members`,
  `feature_events`, `feature_stock`; ledenprijzen blijft `member_prices_enabled`); bestaande
  verenigingen krijgen drankkaart en ledenbeheer **uit**. `archived_at` op personeel,
  toestellen, categorieën, keuzegroepen en productiezones.
- **Functies aan/uit** (R1): Beheer → Instellingen → Organisatie en functies (alleen de
  eigenaar). Uitgezet verdwijnt uit Beheer en van de kassa, en de server weigert het ook (409
  `feature_off`): drankkaart-producten en -betalingen, ledenbeheer (lid kiezen, lidgeld, saldo),
  evenementprijzen, voorraadbewegingen. Gegevens blijven bewaard. Audit `organization.features_changed`.
- **Verwijderen** (R2, R3): personeel, toestellen, producten, categorieën, keuzegroepen en
  productiezones. Nooit gebruikt: echt gewist. Met geschiedenis (tickets, bestellingen,
  kassalades, audit-log, ooit aangemeld of gekoppeld): verborgen en uitgeschakeld (personeel:
  sessies ongeldig; toestel: ingetrokken). "Toon verwijderd" en "Terughalen". Jezelf en de
  laatste eigenaar kun je niet verwijderen.
- **Tabbladen** (R4): zeven hoofdtabbladen met onderdelen: Start · Verkoop (Catalogus, Zaalplan,
  Voorraad) · Cijfers (Dagafsluiting (X/Z), Rapporten, Activiteit) · Vereniging · Team
  (Personeel, Rollen) · Toestellen (Kassa's en schermen, Printers, Betaalterminal) · Instellingen
  (Organisatie en functies, Abonnement, Audit-log). Btw-regime en naam op het ticket verhuisden van
  Start naar Instellingen. **Mijn account** via je naam bovenaan. Verwijzingen "Beheer → …" in
  meldingen, mails en hulp aangepast.

### Sprint 12b: eerste platformbeheerder zonder PHP
- `/platform/setup`: de eerste platformbeheerder aanmaken in de browser, met een eenmalig token
  `PLATFORM_SETUP_TOKEN` in `.env` (min. 32 tekens). Werkt alleen zolang er geen
  platformbeheerder is; fout token beperkt en gelogd; tweestapsverificatie bij de eerste
  aanmelding. Alternatief voor `scripts/platform-user.php` (dat blijft bestaan).
- Testmail: toont het echte resultaat en de reden (ontbrekend of ongeldig `MAIL_FROM_ADDRESS`,
  `MAIL_DRIVER=log`, fout van de mailserver) in plaats van altijd "verstuurd"; `mail()` probeert
  opnieuw zonder `-f` als de hosting die parameter weigert; de controlelijst toont driver en
  afzender.

### Sprint 12: ledenbeheer
- Voorstel Q1–Q7 goedgekeurd. Open vragen volgens het voorstel ingevuld: seizoen tot 31/08 (in te
  stellen), anonieme knop "Lid" blijft tenzij "lid kiezen verplicht", bewaartermijn 2 jaar, geen
  verbruik per lid, papieren en digitale drankkaart naast elkaar.
- Migratie `2026_11_26_000001`: `POS_members`, `POS_member_token_movements`, `POS_member_fees`,
  lid op bestelling, ticket en saldobetaling, lidgeld per product, instellingen per vereniging,
  recht `members.register`.
- **Leden** (Q1/Q2): Beheer → Vereniging → Leden met zoeken, filters, toevoegen, wijzigen,
  uitschrijven, anonimiseren; CSV-import met voorbeeld en foutcontrole; CSV-export; automatisch
  anonimiseren 2 jaar na het lidmaatschap (periodieke taak).
- **Kassa** (Q3): lid zoeken op naam of nummer, korte weergave ("Jan P. · nr 42"); ledenprijs
  alleen voor een geldig lid; "lid kiezen verplicht"; nieuw lid aan de kassa (recht
  `members.register`); op het ticket alleen het lidnummer.
- **Lidkaart** (Q4): bankkaartformaat met QR-code (willekeurige code, versleuteld bewaard, hash
  om op te zoeken); scannen met de camera (Chrome op Android) of een USB-scanner; nieuwe kaart
  maakt de oude ongeldig.
- **Lidgeld** (Q5): product "lidgeld" verlengt tot het einde van het seizoen; terugbetalen draait
  het terug.
- **Digitale drankkaart** (Q6): drankkaart verkocht aan een lid → vakjes op het saldo; betalen met
  het saldo (zelfde betaalwijze "vakjes" in alle rapporten); nooit onder nul (voorwaardelijke
  update); terugbetalingen corrigeren het saldo; correcties met reden; logboek per lid.
- **Rapport** (Q7): aantallen, leden per maand, lidgeld per seizoen, omzet aan ledenprijs,
  openstaand saldo (schuld). Geen verbruik per lid.
- `Permissions-Policy`: camera toegelaten voor de eigen site (scannen).
- Opgelost tijdens het testen: de kassa gaf "van het saldo" niet door aan de server (de betaling
  werd als papieren drankkaart geboekt en het saldo bleef staan).

### Sprint 11: marktintroductie
- Voorstel P1–P6 goedgekeurd. Open vragen volgens het voorstel ingevuld: startpagina met
  *Aanmelden*, naam HorecaPOS, beide btw-regelingen (keuze in `.env`), geen Peppol.
- Migratie `2026_11_25_000001`: facturatiegegevens op `POS_subscriptions`, `POS_invoice_counters`,
  `POS_invoices` (geen foreign key naar de organisatie: facturen blijven 7 jaar).
- **Facturen** (P3): één per geslaagde Mollie-betaling, nummering zonder gaten per jaar
  (`2027-0001`, rijslot), momentopname van verkoper en klant, onveranderlijk, creditnota via
  platformbeheer, e-mail naar de eigenaar, pagina om af te drukken of als PDF te bewaren,
  CSV per kwartaal. Zonder verkopersgegevens in `.env` (`INVOICE_SELLER_…`) geen facturen.
- **Startpagina** (P1) op `/`: functies, prijs uit de configuratie, schermafdrukken, *Gratis
  proberen* alleen als aanmelden open staat; `noindex` tot `SITE_PUBLIC=true`; `robots.txt`.
- **Hulp** (P2): 10 artikels op `/help` (Markdown in `resources/help/`), zoeken in de browser,
  knop *? Hulp* in Beheer die het artikel van het actieve tabblad opent.
- **Verhuis** (P4): draaiboek `docs/VERHUIS-HOSTING.md`, onderhoudsmodus
  (`MAINTENANCE_MODE=true` → 503 behalve `/api/health`), `scripts/mollie-webhooks.php` om de
  webhooks van lopende abonnementen naar het nieuwe adres te zetten.
- **Klaar voor de lancering?** (P5) in platformbeheer: verkopersgegevens, juridische teksten,
  Mollie live, testmail, https, periodieke taken, back-up; zet zelf niets aan.
- **Welkomstmail** na het aanmelden en *Volgende betaling* in Beheer → Abonnement (P6).
- Opgelost tijdens het testen: de afdrukregel van de kassabon verborg ook de factuur (lege PDF);
  zoeken in de hulp vond geen woorden met een koppelteken; ondernemingsnummers stonden in twee
  vormen op de factuur.

### Sprint 10: HorecaPOS als dienst (SaaS)
- Voorstel N1–N13 goedgekeurd. Antwoorden van de uitbater: hosting blijft voorlopig one.com;
  Mollie-ontwikkelaarsaccount; betaalterminal ook via Mollie (of manueel kaart); proef 15 dagen;
  € 20/maand; eerst alles uitwerken, later als onderneming; Café De Hoek blijft gratis.
- Migratie `2026_11_24_000001`: `POS_subscriptions` (bestaande organisaties gratis),
  `POS_billing_payments`, `POS_email_tokens`, `POS_mail_outbox`, `POS_platform_users`,
  `POS_platform_audit`, `POS_support_grants`, `POS_task_runs`; aanbieder `mollie` toegelaten.
- **Mollie-betaalterminal** (naast SumUp en de oefenterminal): koppelen door een terminal te
  kiezen, betaling met idempotentiesleutel, annuleren, terugbetalen, webhook zonder vertrouwen in
  de inhoud.
- **E-mail**: wachtrij met nieuwe pogingen; drivers `mail()`, SMTP en log.
- **Wachtwoord vergeten**: eenmalige link (1 uur, alleen de hash bewaard), verraadt niet of een
  account bestaat, oude sessies vervallen.
- **Zelf aanmelden** (`/aanmelden`, staat uit met `SIGNUP_ENABLED=false`): bevestigingsmail,
  valstrik voor bots, voorbeeldcatalogus, proef van 15 dagen.
- **Abonnement via Mollie**: eerste betaling met domiciliëring, maandabonnement vanaf het einde
  van de proef; 14 dagen respijt; daarna **alleen lezen** (HTTP 402 `subscription_inactive`);
  opzeggen met bevestiging; 90 dagen bewaren; gratis organisaties betalen nooit.
- **Platformbeheer** (`/platform`): eigen accounts met verplichte tweestapsverificatie, aparte
  sessie (30 min), overzicht zonder kassagegevens, gratis/proef verlengen/blokkeren/verwijderen,
  eigen audit-log. Meekijken alleen met **toestemming van 24 uur** van de eigenaar.
- **Gegevens per organisatie**: volledige export (ZIP, zonder geheimen); nulstelling van de
  kassagegevens door de eigenaar (export van < 24 uur, naam en wachtwoord; niet voor
  btw-plichtigen); definitief verwijderen door platformbeheer na opzegging + bewaartermijn.
- **Isolatietest over alle routes**: organisatie B probeert elke route met de id's van A; vond en
  herstelde één onvolkomenheid (afdelingen van een onbekend toestel gaven 200 met een lege lijst,
  nu 404; er lekte niets).
- **Periodieke taken zonder cron**: e-mailwachtrij, herinneringen (proef bijna voorbij, alleen
  lezen, verwijderen binnenkort), opruimen; na ongeveer 1 op 10 aanvragen, met slot;
  `scripts/cron.php` als de hosting cron heeft.
- **Juridische concepten** (`resources/legal/`, pagina's `/juridisch/…`): voorwaarden,
  privacyverklaring, verwerkersovereenkomst, subverwerkers. Nog na te kijken door een jurist.
- Verstuurde e-mails bewaren geen tekst meer (die kon een eenmalige link bevatten).

### Sprint 9: functies voor verenigingen
- Voorstel M1–M10 goedgekeurd. Antwoorden van de uitbater: vakjes van € 1,00; evenementen zoals
  fuif, festival, drink, teambuilding en kwis; ledenprijzen standaard uit; abonnementen later via
  Mollie op `app.omewiet.be` (Sprint 10).
- Migratie `2026_11_23_000004`:
  - vakjeswaarde per vestiging;
  - drankkaart en "alleen tijdens evenementen" per product;
  - vakjes en ledenprijs per variant;
  - prijsbron, vakjes en voorverkoop als momentopname op de bestelregel;
  - betaalwijze `tokens` met het aantal vakjes;
  - `POS_events`, `POS_event_prices`, `POS_event_costs`, `POS_tickets.event_id`;
  - `POS_cash_categories`, plus categorie en evenement op kasbewegingen;
  - `POS_users.valid_until`;
  - recht `club.manage`.
- **Drankkaart (B1)**:
  - betaalt precies de regels met vakjes, controle op de server;
  - de verkoop van een drankkaart is voorverkoop (geen omzet);
  - Z-rapport, rapporten en dagboek tellen niets dubbel;
  - vakjes teruggeven bij een terugbetaling;
  - de journaalinhoud van oudere tickets blijft ongewijzigd.
- **Evenementen (B2)**:
  - prijslijst, en producten die alleen tijdens evenementen te koop zijn;
  - hoogstens één actief evenement per vestiging;
  - tickets en uitgaven uit de lade krijgen het evenement mee;
  - facturen als kost;
  - rapport met resultaat, ook als CSV.
- **Ledenprijzen (B3)**:
  - de knop "Lid" per bestelling, geldig voor nieuwe regels;
  - de evenementprijs gaat voor.
- **Vrijwilligers (B4)**:
  - snel toevoegen op de kassa (alleen met `users.manage`);
  - geldig tot het wisseluur na de gekozen dag; daarna geen aanmelding en geen lopende sessie meer;
  - "Geldig tot" in Personeel;
  - aanwezigheden per dag.
- **Kasboek (B5)**: categorieën voor geld in en uit, en een kasboek per maand met de kasverschillen
  (ook als CSV).
- Beheer: nieuw tabblad **Vereniging** (Evenementen, Kasboek, Aanwezigheden, Drankkaart en
  ledenprijzen).

### Live-sprint: in gebruik nemen bij verenigingen
- Voorstel L1–L7 goedgekeurd. Doelgroep: verenigingen die niet btw-plichtig zijn; geen officiële
  kassa en geen GKS-integratie. De btw- en GKS-onderdelen blijven bestaan.
- Migratie `2026_11_23_000003`:
  - `POS_organizations.vat_regime` (`exempt`, de standaard, of `liable`) en `receipt_name`;
  - `POS_tickets.vat_regime` (momentopname);
  - bij niet btw-plichtig: alle producten op label D (0 %).
- **Niet btw-plichtig:**
  - catalogus zonder btw-velden; de server zet altijd D, ook bij CSV-import (btw-kolommen
    optioneel);
  - ticket (scherm en ESC/POS) zonder btw, met de eigen naam en "Betalingsbewijs — [naam] is niet
    btw-plichtig";
  - Z/X-rapport en Z-CSV zonder btw;
  - Rapporten zonder tabblad Btw;
  - dagboek per (hoofd)categorie, detailexport zonder btw-kolommen;
  - archief zonder GKS-tekst.
  - Tickets en Z-rapporten bewaren het regime, zodat een latere wijziging ze niet verandert.
- **Beheer → Start**: controlelijst (alleen lezen) en de instellingen *Btw* en *Naam op het ticket*.
  - Bekijken: eigenaar en penningmeester.
  - Wijzigen: alleen met `organization.manage`, met audit.
- **Nulstelling na het proefdraaien** (`scripts/reset-proef.php`, SQL voor phpMyAdmin):
  - drie beveiligingen;
  - één transactie;
  - wist alleen transactiegegevens.
- `docs/UPDATE-LIVE.md` (update, proefdraaien, belastingstest, nulstelling) en
  `docs/TERUGVALPLAN.md`.

### Sprint 8: rapporten, boekhoudexport, archief, voorraad en activiteit
- Voorstel I1–I14 goedgekeurd, met drie keuzes van de uitbater:
  - een algemeen dagboek (geen specifiek boekhoudpakket);
  - voorraad voor **alle** producten;
  - extra onderdeel **E: Activiteit** ("wie deed wat, wie bediende welke tafel").
- Migratie `2026_11_23_000002`:
  - `POS_stock_items` en `POS_stock_movements` (aantallen in duizendsten);
  - `POS_product_variants.stock_factor_milli`;
  - indexen op `POS_order_events (location_id, created_at)` en `POS_tickets (location_id, issued_at)`;
  - recht `stock.manage` voor eigenaar en manager.
- **Rapporten** (Beheer → Rapporten), per bedrijfsdag, met vergelijking met de vorige periode:
  - overzicht (KPI's);
  - producten;
  - tijd (per uur en per weekdag);
  - personeel;
  - betalingen;
  - btw.
  - Elk rapport is ook te downloaden als CSV voor Excel (`;`, decimale komma, BOM, bescherming
    tegen formules).
- **Boekhouding**:
  - dagboek per bedrijfsdag (omzet per btw-label, betaalwijzen, fooien, afronding);
  - detailexport per ticketregel.
- **Archief-ZIP** per maand of jaar:
  - CSV + JSON van tickets, regels, btw, betalingen, Z-rapporten, journaal, kassalade,
    terminalbetalingen en voorraadbewegingen;
  - `LEESMIJ.txt`;
  - `CONTROLE.txt` met een controle van de hashketen, SHA-256 per bestand en aantallen.
  - Een herinnering in Beheer zolang de vorige maand niet gedownload is. Downloads staan in de
    audit-log.
- **Voorraad** (Beheer → Voorraad):
  - stand per product;
  - verbruik per variant (bv. glas = 0,2 fles);
  - aftrekken bij versturen, terugzetten bij annuleren;
  - levering, telling en correctie (met reden);
  - minimum met melding (ook op de kassa);
  - optioneel automatisch uitverkocht;
  - bewegingen met wie en welk toestel;
  - CSV.
- **Activiteit** (Beheer → Activiteit):
  - "wie bediende welke tafel": geopend door, ingegeven door, afgerekend door;
  - alle handelingen, te filteren op medewerker, tafel en soort;
  - tijdlijn per bestelling.
- Beheer: het tabblad "Kassa" heet nu **"Kassa (X/Z)"**.

### Sprint 7: betaalterminal (SumUp Solo)
- Voorstel H1–H12 goedgekeurd. Sprint 6 (GKS 2.0) is uitgesteld.
- Migratie `2026_11_23_000001`:
  - `POS_payment_providers`: geheimen versleuteld, webhookgeheim gehasht;
  - `POS_payment_terminals`;
  - `POS_terminal_payments`: hoogstens één lopende betaling per terminal;
  - `POS_devices.payment_terminal_id`;
  - `POS_ticket_payments.terminal_payment_id` (uniek);
  - recht `terminals.manage`.
- **SumUp Cloud API**, met paden en velden volgens de officiële SDK:
  - koppelen met de koppelcode van de Solo;
  - status en batterij;
  - betaling starten, opvragen en annuleren;
  - transactie opzoeken en terugbetalen.
- **Kassa: Kaart via de terminal**:
  - fooi kiezen (afronden, 5 %, 10 %, bedrag);
  - wachten met annuleren;
  - bij weigering de reden, met Opnieuw of Kaart manueel (reden verplicht).
  - Het ticket ontstaat pas na "betaald". De koppeling gebeurt in dezelfde transactie, en een
    kaartbetaling kan nooit aan twee tickets hangen.
- **Betaald zonder ticket** (H7), bv. als de kassa uitvalt:
  - melding op de kassa;
  - knop "Betaalde kaartbetaling gebruiken";
  - afhandelen in beheer.
- **Terugbetalen op de kaart** via SumUp vóór het creditticket (H8).
- **Webhook** `POST /api/v1/webhooks/sumup/{geheim}`: de inhoud wordt niet vertrouwd; de server
  vraagt de status zelf op.
- **Oefenterminal** (simulator) om te oefenen zonder geld.
- Beheer: tabblad **Betaalterminal** (aanbieder, terminals, toewijzing, betalingen).

### Sprint UI: aangenamere bediening op gsm en tablet
- Voorstel U1–U16 goedgekeurd na een klikbare mock-up (`docs/mockups/kassa-ui.html`).
  **Geen databasewijziging.**
- **Bestellen**:
  - productknoppen in de kleur van product of categorie, met prijs en een teller (U1);
  - op de gsm de bestelling als uitschuifpaneel met één balk "Tafel · totaal · Versturen" (U2);
  - op de tablet producten over de breedte en de bestelling in een vaste kolom rechts (U3);
  - categorie-tabs in hun kleur, op de gsm onderaan bij de duim (U4);
  - zoeken zonder accenten (🔍) en de tab **★ Vaak** met de 12 meest verkochte producten van
    de laatste 30 dagen, nieuw endpoint `GET /api/v1/pos/favorites` (U5);
  - knoppen − en + van 48 px; een nieuwe regel naar links vegen om te verwijderen (U6).
- **Tafels** (U7): bedrag dat nog open staat (na een deelbetaling), minuten sinds de laatste
  bestelling, 🔔 als de keuken klaar is, ⏱ na 45 min zonder nieuwe bestelling. De vloer-API
  geeft daarvoor `outstanding_cents` en `last_sent_at`.
- **Kopbalk en menu ☰** (U8): één smalle regel met terugknop. Uitverkocht, Kassalade, Tickets
  en Rapport staan in het menu.
- **Afrekenen** (U9): op de gsm in twee stappen (wat, dan hoe), op de tablet naast elkaar.
  Gelijke producten op één regel. Cash met snelle bedragen (Gepast, € 20, € 50 …) en groot
  wisselgeld, zonder apart venster.
- **Bevestiging** (U10): groot groen scherm "Betaald" met wisselgeld; sluit vanzelf.
- **Kleuren en thema** (U11): vaste kleurtaal, duidelijk uitgeschakelde knoppen, en thema
  licht, donker of automatisch per toestel.
- **Als app installeren** (U12): manifest, iconen, schermvullend met groene statusbalk. Geen
  service worker en geen offline-modus.
- **Scherm blijft aan** (U13) op kassa en keukenscherm (Screen Wake Lock, waar ondersteund).
- **Letters Normaal/Groot** per toestel (U14).
- **Keukenscherm** (U15): kop groen, oranje of rood volgens de wachttijd. De grenzen
  (standaard 10 en 20 min) stel je per keukenscherm in met ⏱.
- Oude Sprint 4b-stijlregels voor de bestelbalk zijn opgeruimd.

### Sprint 5: printen
- Datamodel goedgekeurd (F1–F13). Migratie `2026_11_22_000001`:
  `POS_printers`, `POS_print_routes`, `POS_print_jobs` en het recht `printers.manage`.
- **ESC/POS op de server** (F2): PC858 met €, 32/48 tekens, dubbele grootte, doorvoeren of
  snijden, ladepuls.
  - Bonnen: keukenbon, annuleringsbon, kasticket, kopie, X/Z-rapport, testbon.
- **Print-bridge** `scripts/print-bridge.php` (F3): één PHP-bestand voor de pc in de zaak.
  - Koppelen met een koppelcode.
  - Elke 2 s ophalen, afleveren via TCP 9100 of ePOS-Print, en bevestigen.
  - Bereikbaarheid melden; wacht bij 429; logboek.
  - `start-print-bridge.cmd` voor de Windows-taakplanner.
- **Routering**: per afdeling scherm, printer of beide (F4); per kassatoestel een bonprinter
  met ticket op verzoek of automatisch (F5).
- **Kassalade** via de bonprinter bij cash, terugbetaling in cash, storten, opnemen en openen
  zonder verkoop (F6).
- **Betrouwbaarheid**:
  - minstens één keer geprint, met het jobnummer op de bon (F7);
  - claimtermijn van 30 s;
  - oplopende wachttijd tussen pogingen;
  - reserveprinter na 2 min;
  - melding en knop **Opnieuw** op kassa en keukenscherm (F8);
  - opruimen na 14 dagen (F11).
- Beheer: tabblad **Printers** (printers, routes, testbon, status). Kassa: bonprinter of browser,
  **Kopie afdrukken**, 🖨 keukenbon herdrukken.
- `docs/UPDATE-SPRINT-5.md`, met de installatie op Windows en de instellingen van de TM-P20.

### Sprint 4 — afrekenen, kassalade, rapporten, financieel journaal
- Datamodel goedgekeurd (E1–E14, E13 gewijzigd naar **58 mm**). Migraties `2026_11_21_000011`–`000014`.
- **Afrekenen** op de kassa: rekening (pro forma, genummerd), splitsen per product, samenvoegen van
  tafels, meerdere betalingen (kaart + cash, gelijk verdelen), korting per regel of ticket (reden +
  managergoedkeuring), cash met snelbedragen, wisselgeld en **afronding op 5 cent**, fooi apart.
- **Tickets**: nummering zonder gaten per vestiging en type, btw per label op ticketniveau, idempotent
  (geen dubbele afrekening na netwerkfout), vermelding "GEEN GELDIG BTW-KASTICKET", afdrukken via de
  browser op **58 mm**. Bestelling sluit vanzelf als alles betaald is; betaalde regels niet meer annuleerbaar.
- **Terugbetaling**: creditticket (eigen reeks) met verwijzing, volledig of per stuk, nooit meer dan betaald.
- **Kassalade** per toestel: wisselgeld, storten/opnemen/openen zonder verkoop (reden), sluiten met
  telling per munt/biljet en verschil.
- **X/Z-rapporten**: Z doorlopend genummerd, onveranderlijk, vereist gesloten lades en afgewerkte
  bestellingen; daarna geen afrekening meer op die bedrijfsdag. Back-office: tabblad **Kassa &
  rapporten** met Z-lijst, CSV (Excel), tickets per dag en **journaalcontrole**.
- **Financieel journaal** met SHA-256-hashketen per vestiging; controle detecteert ook wijzigingen
  in de tickettabellen (bv. via phpMyAdmin). `FiscalDevice`-interface voorbereid op GKS 2.0 (E1).
- Nieuwe rechten: `payments.take`, `orders.discount`, `payments.refund`, `cash.drawer`,
  `reports.view`, `reports.close_day`.
- `docs/UPDATE-SPRINT-4.md` en optioneel script om alle producten op btw 0 % te zetten.

### Sprint 4b: tafels samenvoegen, iOS-layout
- **Tafels samenvoegen zonder af te rekenen** (bediening, bar, manager, eigenaar: recht `orders.create`).
  Regels en keukenbonnen van de andere tafel verhuizen, de bron krijgt status `merged` met
  verwijzing (`merged_into_order_id`), de tafel komt vrij, en er komt een gebeurtenis en een audit.
  Al betaalde regels blijven betaald. Ter plaatse en meenemen kunnen niet samen.
  Migratie `2026_11_21_000015`.
- **iPhone/iPad**:
  - invulvelden minstens 16 px, zodat Safari niet meer inzoomt;
  - veilige zones (inkeping, thuisbalk);
  - `100dvh` voor de schermhoogte;
  - geen grijze tikmarkering of binnenschaduw;
  - kleuren voor de tafels ook op oudere iOS (zonder `color-mix`);
  - zoekveld voor tickets past op een iPhone;
  - vaste balk onderaan met totaal en Versturen op de telefoon.

### Sprint 3b — drukte op de hosting
- Belastingstest op pos.omewiet.be: 429-antwoorden van de hosting (limiet per IP) bij ±11 verzoeken/s;
  realistische belasting (±1,6 verzoeken/s) **zonder fouten**, mediaan 135 ms; stappentest: foutloos
  tot ±3,5/s, 38% geweigerd bij ±7/s door one.com's Varnish-proxy (`retry-after: 5`).
- Tablet en keukenscherm wachten bij 429/503/508 (met `Retry-After`) zonder foutmelding; duidelijke
  melding "server even druk bezet"; versturen blijft veilig herhaalbaar.
- `scripts/loadtest.sh`: profielen `realistisch` (standaard), `stappen` (vindt de grens) en `zwaar`;
  overzicht per endpoint en de eerste geweigerde response (wie weigert).

### Sprint 3 — bestellen, keukenscherm, tweestapsverificatie
- Datamodel goedgekeurd (D1–D12). Migraties `2026_11_21_000007`–`000010`.
- **Tweestapsverificatie (TOTP)** verplicht voor de back-office: QR-code (lokaal,
  `chillerlan/php-qrcode` — eerste runtime-afhankelijkheid, `composer audit` in CI),
  herstelcodes, reset door eigenaar, `scripts/reset-mfa.php`.
- **Zaalplan** (zones, tafels, bulk), bedrijfsdag (standaard 05:00), afdelingen per keukenscherm.
- **Bestellen** op `/kassa`: tafeloverzicht, toog/meenemen, varianten, verplichte extra's,
  gangen, opmerkingen, idempotent versturen, opgediend, annuleren met managergoedkeuring,
  andere tafel.
- **Keukenscherm** `/kds`: bonnen per afdeling, Start/Klaar/Opgediend met PIN, ETag/304.
- `scripts/loadtest.sh` (bash 3.2/curl, macOS) en `docs/UPDATE-SPRINT-3.md`.

### Sprint 2 — catalogus
- Datamodel goedgekeurd (C1–C9). Migraties `2026_11_21_000001`–`000006`: btw-labels A–D met
  geldigheidsperiode, afdelingen (standaard Bar en Keuken), categorieën, producten, varianten,
  prijs/uitverkocht per vestiging, extra's, allergenen, `catalog_version`, nieuwe rechten
  `catalog.manage` en `catalog.availability` op de bestaande standaardrollen.
- Module `Catalog`: beheer-API met validatie, autorisatie en audit (prijswijzigingen met oud/nieuw),
  btw-rekenwerk in centen, toestelcatalogus `GET /api/v1/catalog` met ETag/304, uitverkocht vanaf
  de kassa (PIN + recht), CSV-import met proefrun (alles of niets).
- Schermen: tabblad **Catalogus** in `/beheer` (producten, categorieën, afdelingen, extra's,
  importeren); knop **Uitverkocht beheren** op de kassa.
- Asset-URL's met versie (`?v=`), zodat toestellen na een update meteen de nieuwe CSS/JS laden.
- Update-stappenplan `docs/UPDATE-SPRINT-2.md` en `docs/voorbeeld-catalogus.csv`.

### Productie
- 2026-11-21: eerste installatie op `https://pos.omewiet.be` (release `42ac9d6`). Healthcheck ok,
  HSTS actief, interne bestanden afgeschermd, PHP ziet HTTPS en het echte client-IP rechtstreeks.

### Eerste installatie op one.com voorbereid
- Eenmalige, beveiligde setup-pagina `/setup` (SETUP_TOKEN + alleen zolang er geen organisatie
  bestaat), voor installatie zonder SSH en zonder lokale PHP.
- `OrganizationProvisioner` (zelfde resultaat als het bootstrap-script, via prepared statements).
- Stappenplan `docs/INSTALLATIE-ONE-COM.md` (macOS) en installatiekit (release-zip + migratie-SQL).

### Sprint 1 — organisaties, personeel, rollen, toestellen, audit
- Datamodel goedgekeurd (B1–B9); alle tabellen met voorvoegsel `POS_`.
- Migraties 000002–000006: organisaties, vestigingen, gebruikers, rollen, rechten, rol per
  vestiging, toestellen, audit-log, rate limiting. `schema_migrations` → `POS_schema_migrations`.
- Back-office-login, toestel koppelen (koppelcode + token-cookie), kassa-login met naam-tegel +
  PIN, automatische vergrendeling, rate limiting, CSRF, sessie-invalidatie via `session_version`.
- Rollen en rechten per vestiging met bescherming tegen privilege-escalatie; personeels-,
  rol-, toestel- en auditbeheer via `/api/v1`.
- Sessies read-only en zonder lock (4 PHP-processen); Argon2id 19 MiB / t=2; PIN-pepper `APP_KEY`.
- Scripts: `generate-key.php`, `bootstrap-organization.php`, `reset-password.php` (SQL voor phpMyAdmin).
- Schermen: `/beheer`, `/koppelen`, `/kassa` (vanilla JS, CSP-conform, responsive).
- Gegenereerde SQL-scripts zetten `SET NAMES utf8mb4` (fout met latin1-clients opgelost).
- CI-pipeline (GitHub Actions): lint, composer validate, PHPUnit op PHP 8.3 en 8.5 met MariaDB 10.11.
- ADR 0001 herbevestigd.

### Gewijzigd — hostingprofiel one.com Beginner vastgelegd
- Minimum PHP-versie naar 8.3 (productie draait 8.5); PHPUnit 10 → 12.
- Logbestanden worden automatisch opgeruimd na `LOG_RETENTION_DAYS` (standaard 30), omdat
  er geen cron is.
- Documentatie bijgewerkt: one.com Beginner (PHP 8.5, MariaDB 10.11.19, 1 database, geen SSH,
  geen cron, 4 gelijktijdige PHP-processen), document root `pos.omewiet.be` → `public/`,
  migraties uitsluitend via phpMyAdmin, geen long polling/SSE, ADR 0002.
- `.env.example`: `APP_URL=https://pos.omewiet.be`, `LOG_RETENTION_DAYS`.
- Aangevuld: `memory_limit` 128 MB, `max_execution_time` 30 s, uitgaande verbindingen
  toegestaan, enige website in het pakket, back-ups 7 dagen bewaard → eigen back-up- en
  archiveringsbeleid vastgelegd in `DATABASE.md` en `COMPLIANCE.md`.

### Toegevoegd — Sprint 0 (technische basis)
- Architectuur- en projectdocumentatie: PROJECT_PLAN, ARCHITECTURE, DATABASE, SECURITY,
  DEPLOYMENT, PRINTERS, COMPLIANCE, TEST_PLAN, ADR 0001.
- Projectstructuur (modulaire monoliet) met Composer PSR-4-autoloading.
- Front controller (`public/index.php`), router met padparameters, groepen en middleware.
- Configuratie via environmentvariabelen/`.env`; debug geforceerd uit in productie.
- PDO-databaselaag (echte prepared statements, utf8mb4, UTC, strikte sql_mode).
- Centrale foutafhandeling met referentiecodes; JSON-fouten voor `/api`.
- Logger met redactie van geheimen en persoonsgegevens.
- Veilige sessiebasis, CSRF-middleware, security headers, password hasher (Argon2id).
- Healthcheck `GET /api/health` zonder gevoelige informatie.
- SQL-migratiesysteem met versieregistratie (`schema_migrations`), checksums, lock en
  phpMyAdmin-scriptgenerator; eerste migratie.
- Responsive startpagina (zonder build-stap).
- PHPUnit-configuratie met unit-, feature- en integratietests.
- `.htaccess`-beveiliging voor beide document-root-opstellingen.
