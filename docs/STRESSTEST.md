# Stresstest: software en hardware

Twee delen:

1. **Software** (`scripts/stresstest.php`): gesimuleerde kassa's verkopen tegelijk, met cash en
   met de oefenterminal. Dat belast de app, de database, het journaal en de server.
2. **Hardware** (controlelijst in § 6): tablets of Pi, wifi, bonprinters, print-bridge,
   betaalterminal en de werking zonder internet, met de echte toestellen.

## 1. Waar wel en waar niet

De stresstest maakt **echte tickets** aan. Ze tellen in de rapporten, het journaal en de
dagafsluiting. Gebruik hem daarom alleen hier:

| Omgeving | Stresstest software | Waarom |
|---|---|---|
| Testomgeving (`APP_ENV=staging`) | **Ja** | Een kopie van productie; nadien leeg te maken (§ 5) |
| Productie vóór de overstap | Alleen met `--ook-productie` | `restore.sh` overschrijft alles bij de overstap |
| Productie ná de overstap | **Nee** | Echte tickets in de boekhouding van de zaak |

Het script controleert zelf of de testbanner op de kassa staat. Staat die er niet, dan weigert
het, tenzij je `--ook-productie` meegeeft en daarna `PRODUCTIE` typt.

Kaartbetalingen gebeuren **alleen met de oefenterminal**. Een echte terminal gebruikt het script
nooit: een kassa zonder oefenterminal verkoopt alleen cash.

Het script bewaart of toont geen PIN of wachtwoord.

## 2. Voorbereiding (in Beheer van de testomgeving)

1. **Medewerker**: Team → Personeel → nieuwe medewerker **Stresstest**.
   - Geef die de rol Manager in de vestiging, zodat geen goedkeuring nodig is.
   - Kies een PIN.
   - Gebruik géén echte medewerker. Na 5 foute PIN's raakt die medewerker tijdelijk geblokkeerd.
2. **Toestellen**: Toestellen → Kassa's en schermen → per gesimuleerde kassa een toestel **Stresstest 1**,
   **Stresstest 2**, … van het type **Kassa** of **Tablet**.
   - Tik **Koppelcode maken** en noteer de codes. Ze zijn een kwartier geldig en elke code werkt maar één keer.
   - Maximaal 10 toestellen.
3. **Oefenterminal**: Toestellen → Betaalterminal → aanbieder **Oefenterminal**.
   - Maak per testtoestel een terminal aan en wijs die toe aan dat toestel.
   - De oefenterminal keurt elke betaling na 4 seconden goed. Een bedrag dat op ,13 eindigt
     weigert ze; het script vermijdt zulke bedragen.
   - In de testomgeving staat geen echte terminal: `copy-prod-to-test.sh` zet de echte sleutels uit.
4. De artikels uit de kaart worden gebruikt. Het script slaat artikels over met een verplichte
   keuze (bv. bakwijze), met een waarborg, drankkaarten en lidmaatschappen.

## 3. De test uitvoeren

In de map van de **testomgeving** op de server:

```bash
cd ~/stacks/horecapos/test
```

Het script draait in de app-container en spreekt de app daar rechtstreeks aan
(`http://localhost:8080`). Zo test je app, database en server, zonder Cloudflare of NPM
ertussen. De PIN wordt gevraagd zonder hem te tonen.

**Realistisch** (een drukke avond, 3 kassa's, 10 minuten):
```bash
docker compose exec app php scripts/stresstest.php http://localhost:8080 --codes=CODE1,CODE2,CODE3 --medewerker=Stresstest --duur=600 --tempo=2 --kaart=30
```

**Druk** (6 kassa's, elk 6 bestellingen per minuut):
```bash
docker compose exec app php scripts/stresstest.php http://localhost:8080 --codes=CODE1,CODE2,CODE3,CODE4,CODE5,CODE6 --medewerker=Stresstest --duur=600 --tempo=6
```

**Piek** (10 kassa's zo snel als de server kan, 3 minuten):
```bash
docker compose exec app php scripts/stresstest.php http://localhost:8080 --codes=C1,C2,C3,C4,C5,C6,C7,C8,C9,C10 --medewerker=Stresstest --duur=180 --tempo=0 --kaart=20
```

Elke code werkt maar één keer. Maak voor een volgende test nieuwe koppelcodes: Toestellen →
**Nieuwe code** bij het toestel.

**Ook de hele weg testen (via Cloudflare)**: geef het publieke adres van de testomgeving in de
plaats van `http://localhost:8080`, bv. `https://pos-test.example.be`. Dat kan pas als dat adres
een geldig certificaat heeft.
- Krijg je veel `403` of `503` met een HTML-pagina? Dan houdt Cloudflare de test tegen
  (bv. "Bot Fight Mode"), niet HorecaPOS.

### Tegelijk meten (tweede terminal)

Gebruik van processor en geheugen per container:
```bash
docker stats --no-stream
```
Een back-up tijdens de drukte, om te zien of de kassa's dan trager worden:
```bash
cd ~/stacks/horecapos/test && time docker compose run --rm --no-deps backup now
```

## 4. Het resultaat lezen

Het script toont per stap het aantal verzoeken, de fouten en de antwoordtijden (mediaan, 95 %
en de traagste), en daarna een beoordeling:

- **GESLAAGD**: geen fouten, en 95 % van de verkoopstappen (doorsturen, afrekenen, status)
  binnen 1 seconde.
- **AANVAARDBAAR**: hoogstens 1 % fouten, en 95 % binnen 2 seconden. Bekijk de fouten.
- **NIET GESLAAGD**: meer fouten, trager, of er werd niets verkocht.

Ter vergelijking: een drukke avond met 3 kassa's is ongeveer 1 ticket per minuut per kassa.

**Daarna** in Beheer → Cijfers → Dagafsluiting → **Journaal controleren**. Dat moet "intact"
melden, ook na honderden gelijktijdige tickets.

## 5. Opruimen

1. Toestellen → de toestellen **Stresstest 1…n** intrekken.
2. De testtickets wissen door de testdatabase te vervangen. Voer dit uit vanuit de map van de
   **test**omgeving, met de map van productie als argument:
   ```bash
   cd ~/stacks/horecapos/test && docker/copy-prod-to-test.sh ~/stacks/horecapos/prod
   ```
   - **Vóór de overstap** is productie nog leeg. Zet dan in de plaats de one.com-export opnieuw
     terug in de testomgeving:
     ```bash
     cd ~/stacks/horecapos/test && docker/restore.sh backups/export-onecom.sql
     ```
   - De testomgeving heeft een eigen `APP_KEY`. De PIN's van productie werken daar dus niet; maak
     de medewerker **Stresstest** na het terugzetten opnieuw aan.

## 6. Hardware (controlelijst, met de echte toestellen)

De hardware test je op **productie**, met de toestellen die de zaak echt gebruikt:
- **ofwel vóór de overstap**: wat je dan verkoopt, verdwijnt bij `restore.sh`. Koppel de
  toestellen na de overstap wel opnieuw;
- **ofwel ná de overstap**, buiten de openingsuren, met een proefverkoop die je meteen
  storneert met een creditticket.

Zet in beide gevallen de testmedewerker en de proefverkopen op een rustig moment, nooit tijdens
een dienst.

**Kassa's (tablets of Raspberry Pi met scherm)**
- [ ] Elk toestel opent `/kassa` binnen 3 s en staat op het beginscherm (als app).
- [ ] Aanmelden met PIN, een tafel en een snelle verkoop lukken op elk toestel.
- [ ] Twee toestellen werken tegelijk aan verschillende tafels. Een tafel die op het ene toestel
      open staat, toont het andere na een paar seconden ook.
- [ ] Batterij: een volle dienst halen, of het toestel hangt aan de lader.
- [ ] Een Raspberry Pi start na stroomuitval vanzelf weer op in de kassa.

**Wifi**
- [ ] Op de verste plek (terras, zaal achteraan) laadt de kassa nog vlot en lukt een verkoop.
- [ ] Wifi kort uit en weer aan: de kassa herstelt zich zonder herladen.

**Zonder internet (offline-modus, zie Help → Storing)**
- [ ] Router of internet uit: de kassa toont de balk "zonder internet". Verkoop 2 bestellingen,
      één cash en één met kaart (manueel).
- [ ] Het venster **Roep af** verschijnt, want keuken en bar krijgen geen bon.
- [ ] Internet terug: de balk verdwijnt, de verkopen staan in de rapporten, niets staat dubbel.
- [ ] Beheer → Cijfers → **Offline verkopen**: nakijken en afvinken.

**Bonprinters en print-bridge**
- [ ] Beheer → Toestellen → Printers → **testbon** per printer: komt binnen 10 s uit, de leestekens (€, é, ë, ç)
      kloppen. Zie ook `docs/EPSON-TESTLIJST.md`.
- [ ] Een bestelling met eten én drank: de keukenbon komt in de keuken, de barbon aan de toog.
- [ ] Afrekenen: de kassabon komt uit en de lade gaat open (cash).
- [ ] Printer uit, bestelling doorsturen, printer weer aan: de bon komt alsnog.
- [ ] Print-bridge (pc of Pi) uit, en na 1 minuut weer aan: de wachtende bonnen komen alsnog.
- [ ] Papier op: de printer meldt het, en na een nieuwe rol gaat het verder.

**Betaalterminal (echt)**
- [ ] Beheer → Toestellen → Betaalterminal → **Verbinding testen**.
- [ ] Een echte kaartbetaling van € 1,00 aan de kassa: het bedrag verschijnt op de terminal en de
      kassa meldt "betaald".
- [ ] Dat ticket terugbetalen op de kaart (creditticket). Het geld komt terug op de kaart.
- [ ] Een betaling annuleren op de terminal: de kassa meldt het, en er komt geen ticket.

**Keukenscherm (als je er een hebt)**
- [ ] Een bestelling verschijnt binnen 5 s; "klaar" tikken komt op de kassa.

**Na de test**
- [ ] Z-rapport of storno van de proefverkopen, zodat de dag klopt.
- [ ] Journaal controleren: "intact".
- [ ] De testmedewerker verwijderen of zijn PIN wijzigen.
