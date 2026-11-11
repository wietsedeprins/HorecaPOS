# Eerste installatie op one.com (pos.omewiet.be) — stappenplan voor macOS

Duur: ongeveer 30–45 minuten. Je hebt geen PHP of SSH nodig.
Deel nergens wachtwoorden of sleutels (ook niet met Claude): ze komen alleen in het bestand
`.env` op de server.

## Wat je nodig hebt

- De installatiekit: `horecapos-release-….zip` en `01-migraties.sql`.
- Toegang tot het one.com-controlepaneel (met phpMyAdmin) en je **SFTP-gegevens**
  (controlepaneel → SFTP/FTP).
- Een SFTP-programma, bijvoorbeeld **Cyberduck** (gratis) of FileZilla.
- De **Terminal**-app van macOS (Programma's → Hulpprogramma's → Terminal).

---

## Stap 1 — Controlepaneel voorbereiden

1. Zorg dat het subdomein **pos.omewiet.be** bestaat.
2. **PHP-versie**: laat 8.5 actief staan.
3. **SSL/HTTPS**: zet het certificaat aan voor pos.omewiet.be en schakel **"HTTPS afdwingen"**
   (doorsturen van http naar https) in. Wacht tot `https://pos.omewiet.be` werkt (kan even duren).
4. **Database**: noteer van je (enige) database: **host**, **databasenaam**, **gebruikersnaam**.
   Het wachtwoord heb je zelf ingesteld (of stel een nieuw, sterk wachtwoord in).
   > Staat er al iets anders in deze database (bv. een website)? Geen probleem: alle tabellen van
   > HorecaPOS beginnen met `POS_`. Maak wel eerst een back-up (phpMyAdmin → Exporteren).

## Stap 2 — Twee geheime sleutels maken (Terminal)

Open Terminal en voer deze twee opdrachten uit (één voor één):

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
```

```bash
echo "SETUP_TOKEN=$(openssl rand -hex 32)"
```

Elke opdracht toont één regel. **Bewaar de `APP_KEY`-regel in je wachtwoordbeheerder**
(bv. de app Wachtwoorden of 1Password). Raak je ze kwijt, dan moet iedereen een nieuwe kassa-PIN
krijgen. Het `SETUP_TOKEN` heb je maar één keer nodig.

## Stap 3 — De kit uitpakken en `.env` invullen

1. Dubbelklik op `horecapos-release-….zip`. Je krijgt een map `horecapos`.
2. Maak het configuratiebestand aan. In Terminal (pas het pad aan als de map elders staat):

   ```bash
   cd ~/Downloads/horecapos
   ```

   ```bash
   cp .env.example .env
   ```

   ```bash
   nano .env
   ```

3. Vul in `nano` deze regels in (pijltjestoetsen om te bewegen):

   | Regel | Waarde |
   |---|---|
   | `APP_ENV` | `production` |
   | `APP_DEBUG` | `false` |
   | `APP_URL` | `https://pos.omewiet.be` |
   | `APP_KEY` | vervang de hele regel door de `APP_KEY=base64:…`-regel uit stap 2 |
   | `SETUP_TOKEN` | vervang de hele regel door de `SETUP_TOKEN=…`-regel uit stap 2 |
   | `DB_HOST`, `DB_DATABASE`, `DB_USERNAME` | uit stap 1 |
   | `DB_PASSWORD` | je databasewachtwoord, **tussen dubbele aanhalingstekens**, bv. `DB_PASSWORD="…"` |

   Laat de overige regels zoals ze zijn. Bewaren: **Ctrl+O**, Enter, en afsluiten met **Ctrl+X**.

   > Bevat het databasewachtwoord zelf een `"` of `\`? Kies dan in het controlepaneel een
   > ander wachtwoord zonder die tekens.

## Stap 4 — Uploaden via SFTP

1. Verbind met Cyberduck via **SFTP** (niet gewoon FTP).
2. Zet **verborgen bestanden zichtbaar** (Cyberduck: menu *Weergave → Verborgen bestanden tonen*).
   Bestanden die met een punt beginnen (`.env`, `.htaccess`) moeten mee.
3. Upload de **volledige map `horecapos`**. Bij voorkeur niet in de webmap van omewiet.be;
   kan dat niet, dan beschermen de meegeleverde `.htaccess`-bestanden de interne mappen.
4. Controleer na het uploaden dat in `horecapos/` het bestand `.env` staat, en in
   `horecapos/public/` het bestand `.htaccess`.

## Stap 5 — Webmap van pos.omewiet.be instellen

In het controlepaneel: stel de map (document root) van **pos.omewiet.be** in op
**`horecapos/public`** (de map `public` binnen de geüploade map).

## Stap 6 — Database-tabellen aanmaken (phpMyAdmin)

1. Open phpMyAdmin en klik links op **je database**.
2. Tabblad **Importeren** → kies `01-migraties.sql` → **Starten**.
   (Of: tabblad **SQL**, inhoud van het bestand plakken, **Starten**.)
3. Controle: tabblad **SQL**, voer uit:

   ```sql
   SELECT version, applied_by FROM POS_schema_migrations ORDER BY id;
   ```

   Je moet **6 rijen** zien, allemaal met `manual`.

## Stap 7 — Healthcheck

Open `https://pos.omewiet.be/api/health`. Je moet zien:

```json
{"status":"ok","checks":{"app":"ok","database":"ok"},…}
```

- `"database":"fail"` → controleer de `DB_…`-regels in `.env`.
- Een foutpagina of "niet volledig geïnstalleerd" → controleer stap 4 en 5.

## Stap 8 — Eerste zaak en eigenaar aanmaken

1. Open `https://pos.omewiet.be/setup`.
2. Vul het **SETUP_TOKEN** uit stap 2 in, de naam van de zaak, je naam, e-mailadres en een
   sterk wachtwoord (min. 12 tekens).
3. Na "De zaak en je eigenaarsaccount zijn aangemaakt" is de setup-pagina **definitief
   uitgeschakeld**.
4. Verwijder de regel `SETUP_TOKEN=…` uit `.env` op de server. In Cyberduck: rechtsklik op
   `.env` → *Bewerken met* → TextEdit; regel verwijderen; bewaren.

## Stap 9 — Aanmelden en kassa-PIN

1. Open `https://pos.omewiet.be/beheer` en meld je aan.
2. Tabblad **Mijn account** → stel je **kassa-PIN** in (4–6 cijfers, niet 1234 en dergelijke).
3. Probeer eventueel meteen een toestel: **Toestellen** → *Koppelcode maken*; open op een tablet
   of telefoon `https://pos.omewiet.be/koppelen` en voer de code in.

## Stap 10 — Controles (en rapporteer de uitkomst aan Claude)

Voer in Terminal uit en noteer het resultaat:

```bash
curl -s https://pos.omewiet.be/api/health
```

```bash
curl -sI https://pos.omewiet.be/ | grep -iE "strict-transport|content-security|x-powered-by"
```

- Verwacht: een regel `strict-transport-security` en een regel `content-security-policy`,
  en **geen** `x-powered-by`. Ontbreekt `strict-transport-security`, meld dat dan: dan ziet
  PHP de verbinding niet als HTTPS.

Deze adressen moeten **niet** te openen zijn (fout 403 of 404):

```bash
for p in .env composer.json config/app.php storage/logs/ vendor/autoload.php; do printf "%s -> " "$p"; curl -s -o /dev/null -w "%{http_code}\n" "https://pos.omewiet.be/$p"; done
```

Staat de map `horecapos` binnen de webmap van omewiet.be, test dan ook:

```bash
for p in .env config/app.php storage/logs/ vendor/autoload.php; do printf "%s -> " "$p"; curl -s -o /dev/null -w "%{http_code}\n" "https://omewiet.be/horecapos/$p"; done
```

Elke regel moet **403** of **404** tonen. Zie je ergens **200**, stop dan en meld het.

### Optioneel: proxy-controle (IP en HTTPS)

In de kit zit `controle-tijdelijk-….php`. Upload het naar `horecapos/public/`, open
`https://pos.omewiet.be/controle-tijdelijk-….php`, noteer wat er staat, en **verwijder het
bestand meteen weer**. Vergelijk het getoonde IP-adres met je eigen IP-adres (bv. via een
zoekmachine: "wat is mijn ip"). Meld beide uitkomsten aan Claude.

## Als er iets misgaat

- Logbestanden: `horecapos/storage/logs/` (via SFTP). Een foutmelding op het scherm toont een
  **referentiecode**; zoek die op in het logbestand.
- Wachtwoord vergeten: Claude kan je helpen met een herstel-SQL voor phpMyAdmin.
- Terugdraaien: verwijder de `POS_`-tabellen in phpMyAdmin (of zet de back-up terug) en de map
  `horecapos` via SFTP.
