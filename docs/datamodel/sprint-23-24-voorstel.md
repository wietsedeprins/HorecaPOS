# Sprint 23, 24 en Docker: voorstel

Status: **goedgekeurd (2026-12-21)**. Antwoorden: **1b 2a 3b 4b 5a 6b 7a 8b**:
1. algemene waarborgartikelen;
2. automatisch meerekenen via een koppeling per product of variant;
3. **leeggoed bij de drankenhandel komt mee in Sprint 23**;
4. **teruggave ook op het saldo van het lid** (digitale drankkaart, in vakjes);
5. betalingen buiten de kassa niet opnemen;
6. boekjaar instelbaar per vereniging;
7. NPM draait in Docker, HorecaPOS op hetzelfde netwerk;
8. **testomgeving verstuurt echte e-mail, maar alleen naar adressen op een lijst**.

### Uitwerking na de antwoorden

- Een waarborgartikel is een **product met de vlag "waarborg"** (zoals de drankkaart een product
  met een vlag is). Zo werken prijs per vestiging, verbergen, volgorde en de kassaknoppen meteen.
  Beheer → Catalogus → Waarborgen toont alleen die producten, met hun saldo.
- Teruggave op het saldo van een lid (4b): het bedrag wordt omgezet in vakjes tegen de waarde van
  één vakje in die vestiging. Gaat dat niet op in hele vakjes, dan gaat de rest cash terug.
  Een papieren drankkaart kan je niet bijvullen; daarom alleen het saldo van een lid.
- Leeggoed bij de drankenhandel (3b): Beheer → Voorraad → **Leeggoed**:
  - leveranciers (naam, aan/uit);
  - bewegingen per leverancier en artikel: **vol ontvangen** (waarborg betaald) en
    **leeg terug** (waarborg terug), met aantal en bedrag per stuk (de waarborg bij de leverancier
    is vaak anders dan die bij de gast);
  - saldo per leverancier: stuks en bedrag "tegoed bij de leverancier";
  - de betaling zelf gebeurt meestal via de bank en blijft buiten de kassa (zoals vraag 5).
- Testmail (8b): `MAIL_ALLOWLIST` in `.env` met adressen of domeinen; e-mail naar andere adressen
  gaat naar het logboek.

Gevraagd door de uitbater:
- Sprint 23: leeggoed en herbruikbare bekers;
- Sprint 24: jaaroverzicht voor de penningmeester;
- een volledige installatie en documentatie voor Docker.

De Docker-keuzes zijn al gemaakt (zie deel C); daar staan alleen nog details open.

Volgorde: **23 → 24 → Docker**. Docker komt het laatst, zodat de installatie meteen de
nieuwste versie (met 23 en 24) bevat en de testomgeving in Docker die sprints kan proberen.

---

## A. Sprint 23: leeggoed en herbruikbare bekers

### Het probleem

Op een fuif of in de feesttent betaalt de gast een waarborg voor een herbruikbare beker
(bv. € 1). Brengt hij de beker terug, dan krijgt hij die waarborg terug. Nu kan dat op de kassa
alleen als een gewoon product. Daardoor:
- telt de waarborg mee als omzet;
- kan de teruggave niet geregistreerd worden (een ticket kan niet negatief zijn);
- weet niemand na het evenement hoeveel bekers er nog buiten zijn.

### Wat er nu al is en helpt

- De **drankkaart** (Sprint 9) is ook geld dat binnenkomt maar geen omzet is
  (`is_prepaid`). Waarborgen volgen hetzelfde principe.
- De **kassalade** (`POS_cash_movements`) kent al geld dat eruit gaat (uitbetaling, storting).
  Een teruggave is zo'n beweging.
- **Evenementen** (Sprint 9) hebben al een eigen rapport; daar komt het bekersaldo bij.

### Hoe het werkt (voor de gebruiker)

1. In Beheer → Catalogus → **Waarborgen** maak je waarborgartikelen aan:
   naam ("Beker", "Glazen fles", "Bak"), bedrag (€ 1,00) en een aan/uit-knop.
2. Bij een product of variant stel je in: **"Met waarborg: 1 × Beker"**.
   Verkoop je een pint, dan zet de kassa automatisch een regel "Waarborg beker € 1,00" mee
   op de rekening. Die regel kan je weghalen (gast heeft al een beker).
3. Waarborg zonder product: knop **"Waarborg"** op de kassa (bv. een beker voor water).
4. Teruggave: knop **"Terug"** op de kassa, kies artikel en aantal (+/–).
   - Rekent de gast tegelijk af, dan toont de kassa
     "Te betalen € 7,00 · Bekers terug − € 3,00 · **Netto € 4,00**".
     De gast betaalt € 4,00 (cash) of € 7,00 (kaart) en krijgt € 3,00 cash terug.
   - Alleen bekers terugbrengen: de kassa toont "Geef € 3,00 terug uit de lade".
   - De teruggave staat op een apart **teruggavebewijs** (optioneel afdrukken).
5. X- en Z-rapport tonen per artikel: **uitgegeven, terug, saldo vandaag** en het bedrag.
6. Bij het **einde van een evenement** (of met een knop in Beheer) toont het rapport hoeveel
   bekers er nog buiten zijn. Een manager kan dat saldo **afboeken als "niet teruggebracht"**:
   pas dan wordt het bedrag inkomsten (en komt het zo in het jaaroverzicht van Sprint 24).

### Boekhoudkundig

- Een waarborg is **geen omzet**: het is geld dat je de gast verschuldigd bent, tot hij de beker
  terugbrengt of tot je het saldo afboekt.
- Btw (alleen voor wie btw-plichtig is): een waarborg op herbruikbare verpakking die apart
  op het ticket staat, valt buiten de maatstaf van heffing. De regel krijgt geen btw-label A–C.
  **Te laten bevestigen door de boekhouder** (staat ook zo in `COMPLIANCE.md`).
- Het geld in de lade klopt altijd: waarborg erin bij verkoop, eruit bij teruggave.

### Technisch (kort)

| Onderdeel | Wijziging |
|---|---|
| Migratie | Nieuw `POS_deposit_items` (naam, bedrag, actief, volgorde). `POS_product_variants.deposit_item_id` + `deposit_qty`. `POS_order_lines.deposit_item_id` (regel is een waarborg). Nieuw `POS_deposit_movements` (append-only: `issue`, `return`, `write_off`; aantal, bedrag, ticket of ladebeweging, evenement, toestel, wie). Recht `deposits.manage` voor eigenaar en manager. |
| Ticket | Een waarborgregel is een gewone ticketregel met positief bedrag en `is_deposit`. De teruggave is **geen ticketregel** (tickets blijven ≥ 0, zoals de bestaande CHECK-regels eisen), maar een ladebeweging `deposit_return` met een eigen volgnummer. |
| Rapporten | Omzet en dagtabel tellen waarborgen niet mee; aparte blokken in X, Z, evenement, dagboek en CSV. |
| Kassa zonder internet (21A) | Waarborg en teruggave werken ook offline en worden mee doorgestuurd. |
| QR-bestellen | Waarborg wordt automatisch mee gerekend als het product er een heeft; teruggave alleen aan de kassa. |
| Voorraad | Optioneel: een beker als voorraadartikel tellen. **Niet in deze sprint** (zie vraag 3). |

### Niet in deze sprint

- Leeggoed **bij de drankenhandel** (bakken en vaten die je terugbrengt bij de leverancier).
  Zie vraag 3.
- Een waarborg op de **digitale drankkaart** of op het **ledensaldo**.

---

## B. Sprint 24: jaaroverzicht voor de penningmeester

### Het probleem

Een vzw moet elk jaar haar rekeningen afsluiten en voorleggen aan de algemene vergadering.
De gegevens zitten in HorecaPOS (verkopen, kasboek, evenementen, lidgelden, drankkaarten), maar
de penningmeester moet ze nu uit vijf rapporten bij elkaar zoeken.

### Wat het wordt

Beheer → Rapporten → **Jaaroverzicht**, met een keuze voor het boekjaar en de vestiging(en).

1. **Samenvatting**: ontvangsten, uitgaven, resultaat; vergelijking met het vorige boekjaar.
2. **Ontvangsten** per bron:
   - verkopen per categorie (uit de dagtabel van Sprint 19, dus snel);
   - lidgelden (Sprint 12);
   - drankkaarten: verkocht en verbruikt (verkoop is pas omzet bij verbruik);
   - waarborgen: afgeboekt als "niet teruggebracht" (Sprint 23);
   - kasboek "in" per categorie;
   - fooien apart.
3. **Uitgaven** per bron: kasboek "uit" per categorie, kosten van evenementen, terugbetalingen.
4. **Per evenement**: opbrengst, kosten, resultaat (zoals het evenementrapport, maar alle samen).
5. **Per maand**: een tabel en een staafgrafiek met de verkopen.
6. **Betaalwijzen**: cash, kaart, drankkaart, ander.
7. **Op het einde van het boekjaar nog open** (schulden aan gasten en leden):
   - niet verbruikte vakjes op drankkaarten en ledensaldo's;
   - uitstaande waarborgen;
   - kassaverschillen van het jaar.
8. **Staat van ontvangsten en uitgaven volgens het minimumschema voor kleine vzw's**:
   - rubrieken **Lidgelden**, **Schenkingen en legaten**, **Subsidies** en **Andere
     ontvangsten**;
   - uitgaven **Goederen en diensten**, **Bezoldigingen** en **Andere uitgaven**;
   - per categorie (catalogus en kasboek) kies je in Beheer bij welke rubriek die hoort, met een
     zinnige standaard;
   - **te laten nakijken door de boekhouder**: HorecaPOS is geen boekhoudpakket.

### Export

- **Afdrukken / PDF**: een nette afdrukpagina (A4) met logo, die je via de browser als PDF
  bewaart, voor de algemene vergadering.
- **Excel (.xlsx)**: één bestand met een tabblad per onderdeel, voor de boekhouder.
- **CSV**: per onderdeel, zoals de andere rapporten.

### Belangrijke beperking

HorecaPOS ziet alleen wat **door de kassa en het kasboek** gaat. Facturen van de drankenhandel
die je via de bank betaalt, subsidies op de rekening en bankkosten staan er niet in. Zie vraag 5.

### Technisch (kort)

| Onderdeel | Wijziging |
|---|---|
| Migratie | `POS_organizations.fiscal_year_start_month` (1 = kalenderjaar). `POS_categories.annual_heading` en `POS_cash_categories.annual_heading` (rubriek van het minimumschema, NULL = standaard). Eventueel nieuw `POS_annual_entries` (vraag 5). |
| Rapport | Nieuwe `AnnualReportService` op de dagtabel en het kasboek, met indexen die er al zijn. Getest met een jaar proefgegevens (zoals de audit van december). |
| Excel | Eigen kleine .xlsx-schrijver met `ZipArchive` (geen nieuwe afhankelijkheid). |
| Recht | `reports.view` (bestaat al); de rubriekkeuze onder `club.manage`. |

---

## C. Docker: installatie voor productie en test

### Gekozen

| Vraag | Keuze |
|---|---|
| Doel | Productie én test (dezelfde opzet, twee keer naast elkaar) |
| Toestel | VPS of Linux-server (x86-64) |
| HTTPS | Bestaande **Nginx Proxy Manager** (NPM) |
| Database | **MariaDB 10.11-container** met een Docker-volume |
| Updates | **Bouwen op de server**: `git pull` en `docker compose up -d --build` |
| Back-up | **Elke nacht een dump (.sql.gz), 14 dagen bewaren**, plus uitleg om die extern te kopiëren (rclone) |
| Taken en e-mail | **Cron-container** en **eigen SMTP-server** |

### Wat er komt

```
docker/
  Dockerfile               PHP 8.5 + Apache (zelfde .htaccess als op one.com), pdo_mysql, intl, zip, opcache
  entrypoint.sh            wacht op de database, voert migraties uit, start Apache
  cron.sh                  voert elke minuut scripts/cron.php uit
  backup.sh                nachtelijke mysqldump, 14 dagen bewaren
  init-env.sh              maakt .env met willekeurige sleutels en wachtwoorden op de server zelf
compose.yaml               diensten: app, db, cron, backup
compose.npm.yaml           koppeling aan het netwerk van Nginx Proxy Manager
.env.docker.example        alle instellingen met uitleg, zonder waarden voor geheimen
docs/DOCKER.md             volledige handleiding
```

| Dienst | Image | Taak |
|---|---|---|
| `app` | eigen (Dockerfile) | De website en API. Draait niet als root. Geen poort naar buiten; alleen bereikbaar voor NPM. |
| `db` | `mariadb:10.11` | Database in volume `db-data`. Niet bereikbaar van buiten Docker. |
| `cron` | zelfde als `app` | Geplande taken (back-up in de app, bewaking, ANALYZE, demo-reset, abonnementen). Taken die nu tijdens een gewoon verzoek meelopen (zie `DEPLOYMENT.md` § "Taken zonder cron"), lopen dan alleen nog in deze container. |
| `backup` | `mariadb:10.11` | Elke nacht een dump naar `./backups/` (gzip), 14 dagen bewaren, fout = melding in de logboeken van Docker. |

Gegevens die buiten de container bewaard blijven (volumes): database, `storage/` (logboeken,
back-ups in de app, uploads, archief) en `./backups/`.

### Productie en test naast elkaar

Dezelfde map twee keer uitchecken met een eigen projectnaam en `.env`:

```
/opt/horecapos/prod   →  docker compose -p horecapos-prod  …   →  pos.jouwdomein.be
/opt/horecapos/test   →  docker compose -p horecapos-test  …   →  test.pos.jouwdomein.be
```

- Aparte database, sleutels en volumes: de test raakt nooit aan de productie.
- In de test staat `APP_ENV=staging`, een oranje balk "TESTOMGEVING" en e-mail naar het logboek
  (tenzij je dat anders instelt).
- Een script `docker/copy-prod-to-test.sh` zet een kopie van de productiedatabase in de test,
  om een update eerst daar te proberen. Het vraagt altijd bevestiging en schrijft nooit naar
  de productie.

### Eerste installatie (kort; volledig in `docs/DOCKER.md`)

1. Server: Docker en Docker Compose installeren (ik verwijs naar de officiële stappen).
2. `git clone` naar `/opt/horecapos/prod`.
3. `docker/init-env.sh`: maakt `.env` met een nieuwe `APP_KEY`, databasewachtwoorden en een
   eenmalige `SETUP_TOKEN`. **Geen standaardwachtwoorden**; niets wordt in de chat gevraagd.
   Domeinnaam en SMTP vul je daarna zelf in `.env` in.
4. `docker compose -f compose.yaml -f compose.npm.yaml up -d --build`.
5. In NPM: Proxy Host `pos.jouwdomein.be` → `horecapos-prod-app:8080`, Let's Encrypt aan,
   "Force SSL" aan, Websockets niet nodig. Ik geef de exacte instellingen en een schermafdruk-
   beschrijving.
6. De bestaande **eenmalige setup-pagina** met `SETUP_TOKEN` maakt de eerste eigenaar aan.
   Daarna is die pagina dicht (zoals nu).
7. Controle: `/api/health` (lekt niets, zoals nu), de startcontrole in Beheer, een testverkoop,
   kassa zonder internet (HTTPS via NPM is nodig voor de service worker).

### Verhuis van one.com naar Docker

Een apart hoofdstuk: database exporteren in phpMyAdmin, importeren in de MariaDB-container,
`APP_KEY` van one.com overnemen (anders zijn versleutelde gegevens zoals MFA en API-sleutels
onleesbaar), DNS omzetten, terugvalplan. **Ik voer dit niet uit**; het is een stappenplan voor
jou, met een proefrun in de testomgeving eerst.

### Achter een proxy

- `APP_TRUST_PROXY=true`, maar **alleen** voor het Docker-netwerk van NPM. Nu vertrouwt de app
  elke proxy als die instelling aan staat; ik voeg `APP_TRUSTED_PROXIES` toe (lijst van
  IP-bereiken) zodat een bezoeker zijn IP-adres niet kan vervalsen met een header.
- HSTS, Secure-cookies en de CSP blijven zoals op one.com.

### Testen

- De opzet bouwen en starten in deze ontwikkelomgeving, met een NPM-container ervoor
  (zelfondertekend certificaat), en de bestaande browsertests ertegen draaien.
- Back-up maken, database wissen, back-up terugzetten, controleren.
- Een update simuleren: oude versie starten, nieuwe bouwen, migraties lopen automatisch.
- **Niet mogelijk hier**: jouw echte VPS, jouw NPM, een echt Let's Encrypt-certificaat,
  jouw SMTP-server, rclone naar jouw cloudopslag.

---

## Vragen

**Sprint 23**

1. Welke waarborgen wil je kunnen gebruiken?
   (a) alleen herbruikbare bekers; (b) algemene waarborgartikelen (bekers, flessen, bakken,
   jetons…) **(aanbevolen, zelfde werk)**.
2. Automatisch meerekenen bij een product?
   (a) ja, met de koppeling per product of variant **(aanbevolen)**; (b) nee, altijd met de hand.
3. Leeggoed bij de **drankenhandel** (bakken en vaten die je terugbrengt) ook bijhouden?
   (a) nee, later **(aanbevolen)**; (b) ja, in deze sprint (± een halve sprint extra:
   ontvangen en teruggeven per leverancier, saldo per artikel).
4. Teruggave aan de gast:
   (a) altijd cash uit de lade **(aanbevolen)**; (b) ook op de drankkaart of het ledensaldo.

**Sprint 24**

5. Uitgaven en ontvangsten die **niet** via de kassa gaan (bankbetalingen, subsidies):
   (a) niet opnemen; het overzicht zegt duidelijk wat er ontbreekt **(aanbevolen)**;
   (b) een eenvoudige lijst om ze met de hand in te geven (datum, omschrijving, bedrag, rubriek,
   eventueel een bijlage), zodat het overzicht volledig is.
6. Boekjaar:
   (a) altijd het kalenderjaar; (b) instelbaar per vereniging (bv. 1 september – 31 augustus,
   zoals bij veel sportclubs) **(aanbevolen)**.

**Docker**

7. Hoe is NPM verbonden met de containers?
   (a) NPM draait zelf in Docker; HorecaPOS komt op hetzelfde Docker-netwerk **(aanbevolen,
   geen poort open)**;
   (b) NPM draait op een andere machine; HorecaPOS luistert op een poort van de server.
8. Mag de testomgeving dezelfde SMTP-server gebruiken?
   (a) nee, e-mail in de test gaat alleen naar het logboek **(aanbevolen)**;
   (b) ja, maar alleen naar adressen die je zelf opgeeft.
