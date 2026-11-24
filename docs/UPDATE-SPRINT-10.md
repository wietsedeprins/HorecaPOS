# Update Sprint 10 (HorecaPOS als dienst): stappenplan

Duur: ongeveer 30 minuten. Je gegevens blijven behouden. **Café De Hoek blijft gratis**:
voor jou verandert er aan de kassa niets, tenzij je de betaalterminal naar Mollie omzet (deel D).

## Wat er verandert

- **Wachtwoord vergeten** in Beheer: je krijgt een link per e-mail (1 uur geldig, één keer te
  gebruiken).
- **Tabblad Abonnement** (alleen voor de eigenaar):
  - status (bij jou: *Gratis*);
  - **Ondersteuning**: geef de beheerder van HorecaPOS 24 uur leestoegang tot een beperkt
    overzicht (toestellen, printers, recente handelingen). Intrekken kan altijd; alles staat in de
    audit-log;
  - **Alles exporteren (ZIP)**: alle gegevens van je vereniging, zonder wachtwoorden of sleutels;
  - **Kassagegevens wissen**: wist bestellingen, tickets, Z-rapporten, kassalades en
    voorraadbewegingen. Alleen voor niet btw-plichtigen, en alleen met een export van minder dan
    24 uur, de naam van de vereniging en je wachtwoord. Catalogus, personeel en instellingen
    blijven.
- **Betaalterminal van Mollie**, naast SumUp en de oefenterminal.
- **Voor later (staat uit)**: zelf aanmelden van nieuwe verenigingen (`/aanmelden`), proef van
  15 dagen, abonnement van € 20/maand via Mollie, platformbeheer (`/platform`), juridische
  pagina's (`/juridisch/voorwaarden`, `/juridisch/privacy`, …, nog **concept**).

## Voorwaarde

Sprint 9 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **26**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `11-migraties-sprint-10.sql`.
- phpMyAdmin en Cyberduck, zoals bij de vorige updates.
- Voor deel D: je Mollie-account. Voor deel C: PHP op je computer.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `11-migraties-sprint-10.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT organization_id, complimentary FROM POS_subscriptions;
```

Verwacht: **27**, en voor Café De Hoek `complimentary` = **1** (gratis).

### Stap 3: Bestanden
Pak de release-zip uit op je computer. Upload met Cyberduck **alleen** de mappen `app`,
`config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies
**Overschrijven**). **Niet**: `.env` en `storage`.

### Stap 4: `.env` aanvullen
Open met Cyberduck het bestand `.env` op de server (rechtsklik → *Bewerken*). Voeg onderaan
toe:

```
MAIL_DRIVER=mail
MAIL_FROM_ADDRESS=noreply@omewiet.be
MAIL_FROM_NAME=HorecaPOS
SIGNUP_ENABLED=false
MOLLIE_PLATFORM_API_KEY=
```

- `MAIL_FROM_ADDRESS`: een adres op je eigen domein. Bij een adres van een ander domein komt de
  mail vaak in de spam. Bestaat het adres niet bij one.com, maak het dan aan (of kies een adres
  dat wel bestaat).
- `SIGNUP_ENABLED=false`: zelf aanmelden blijft dicht. `/aanmelden` toont dan "nog niet open".
- `MOLLIE_PLATFORM_API_KEY`: leeg laten zolang je geen abonnementen verkoopt. Wil je de
  abonnementen uitproberen, vul dan **zelf** je **testsleutel** (`test_…`) in. Plak hem nergens
  anders (niet in de chat, niet in Git).

Bewaar het bestand.

Daarna:
- `https://pos.omewiet.be/api/health` toont `"status":"ok"`;
- **herlaad de kassa op elk toestel**.

---

## Deel B: controleren

### Stap 5: Wachtwoord vergeten
1. Open Beheer in een **privévenster** → **Wachtwoord vergeten?** → je e-mailadres →
   **Stuur een link**.
2. Binnen enkele minuten krijgt je een mail *HorecaPOS: nieuw wachtwoord instellen*. Kijk ook
   in de spam.
3. Je **hoeft** de link niet te gebruiken; hij vervalt na een uur.

Komt er geen mail? Zie *Als er iets misgaat*.

### Stap 6: Tabblad Abonnement
Meld je aan in Beheer → **Abonnement**. Je ziet **Gratis**. Probeer **Alles exporteren (ZIP)**
en open de zip: per tabel een bestand en een `LEESMIJ.txt`.

### Stap 7: De juridische pagina's
Open `https://pos.omewiet.be/juridisch/voorwaarden`. Bovenaan staat **CONCEPT**. Dat blijft zo
tot je onderneming bestaat en een jurist de teksten nakeek (zie `docs/juridisch/README.md`).

---

## Deel C (optioneel): platformbeheer

Pas nodig als er andere verenigingen bijkomen. Er is bewust geen standaardwachtwoord.

### Manier 1: in de browser (geen PHP nodig, vanaf de update van Sprint 12b)
1. Bedenk een lang, willekeurig token van minstens 32 tekens. Gebruik bv. een wachtwoordbeheerder
   om het te maken.
2. Zet het in `.env` op de server (Cyberduck → rechtsklik → *Bewerken*):
   ```
   PLATFORM_SETUP_TOKEN=…jouw token…
   ```
3. Open `https://pos.omewiet.be/platform/setup` en geef in:
   - het token;
   - je naam;
   - je e-mailadres;
   - een **nieuw, lang** wachtwoord, niet hetzelfde als in Beheer.

   Klik **Platformbeheerder aanmaken**.
4. **Verwijder de regel `PLATFORM_SETUP_TOKEN=…` uit `.env`.** De pagina is daarna sowieso dicht:
   ze werkt maar één keer.
5. Open `https://pos.omewiet.be/platform`, meld je aan, scan de QR-code met je
   authenticator-app en geef de code in.

### Manier 2: met PHP op je computer
1. Op je computer, in de uitgepakte release-map:

   ```bash
   php scripts/platform-user.php > platform-user.sql
   ```

   Geef je e-mailadres, naam en een **nieuw, lang** wachtwoord in. Het bestand bevat alleen een
   hash.
2. phpMyAdmin → **Importeren** → `platform-user.sql`. **Verwijder** het bestand daarna.
3. Ga verder met stap 5 van manier 1.

Na 30 minuten zonder activiteit word je afgemeld in platformbeheer.

---

## Deel D (optioneel): betaalterminal van Mollie

Gebruik je SumUp en wil je dat zo houden, sla dan dit deel over. **Kaart manueel** blijft
altijd beschikbaar als reserve.

### Stap 8: Bij Mollie
1. Een **Mollie-terminal** moet aan je Mollie-account gekoppeld zijn (besteld via Mollie). Met
   alleen een ontwikkelaarsaccount heb je geen echte terminal.
2. Mollie → **Ontwikkelaars → API-sleutels**: kopieer de **testsleutel** (`test_…`) om te
   proberen, later de **live-sleutel** (`live_…`) om echt te betalen.

### Stap 9: In HorecaPOS
**Beheer → Betaalterminal**:
1. Soort **Mollie (betaalterminal)**, plak de API-sleutel → **Opslaan** → **Verbinding testen**.
   De sleutel wordt versleuteld bewaard en nooit meer getoond.
2. Kies de terminal uit de lijst (status *active*; een terminal op *inactive* kan nog niet betalen) en geef een naam →
   **+ Terminal koppelen**.
3. Onderaan: hang de terminal aan het kassatoestel.

### Stap 10: Proef
Reken een pils af met de kaart via de terminal (zoals bij SumUp). Met de testsleutel betaalt er niemand echt; Mollie
toont in het dashboard hoe je een testbetaling laat lukken of mislukken. De kassa wacht tot
Mollie *betaald* meldt en maakt pas dan het ticket.

Terugschakelen naar SumUp: in Beheer → Betaalterminal opnieuw **SumUp (Solo)** kiezen, de
gegevens invullen en de Solo koppelen (zoals in Sprint 7).

---

## Goed om te weten

- **Café De Hoek betaalt niets.** Dat staat in de database (`complimentary = 1`) en kan alleen
  via platformbeheer gewijzigd worden.
- **Periodieke taken** (e-mails opnieuw proberen, herinneringen, opruimen) lopen vanzelf mee
  met gewone aanvragen. Er is geen cron nodig. Heeft je hosting later wel cron, plan dan
  `php scripts/cron.php` elke 10 minuten.
- **Verwijderen van een vereniging** kan alleen via platformbeheer, na opzegging en 90 dagen
  bewaren (of een proef die al lang voorbij is en nooit betaald werd). Een gratis vereniging kan
  niet verwijderd worden.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| Geen mail bij "Wachtwoord vergeten" | Spam bekijken. Klopt `MAIL_FROM_ADDRESS` (een adres op je eigen domein)? In `storage/logs` staat *E-mail niet verstuurd* als `mail()` faalde; de mail wordt nog een paar keer opnieuw geprobeerd. one.com laat `mail()` normaal toe; anders kan SMTP (`MAIL_DRIVER=smtp`, zie `.env.example`). |
| Tabblad Abonnement ontbreekt | Alleen de eigenaar ziet het. Stap 3 opnieuw, herladen. |
| "Abonnement niet actief" (402) op de kassa | Mag bij Café De Hoek niet gebeuren. Controleer `SELECT * FROM POS_subscriptions;` → `complimentary` moet 1 zijn. Meld het. |
| Mollie: "weigert de API-sleutel" | Sleutel opnieuw kopiëren (zonder spatie), test- of live-sleutel van het juiste profiel. |
| Mollie: geen terminal in de lijst, of alleen *inactive* | De terminal is nog niet actief bij Mollie, of je gebruikt een testsleutel van een profiel zonder terminal. |
