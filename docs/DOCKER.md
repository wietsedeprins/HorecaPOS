# HorecaPOS met Docker op een eigen server

Dit draaiboek installeert HorecaPOS op een Linux-server (VPS, x86-64) met Docker. Je krijgt een
**productie** en een **testomgeving** naast elkaar, achter je bestaande **Nginx Proxy Manager**
(NPM, ook in Docker).

- **Niets hiervan gebeurt automatisch.** Elke stap voer je zelf uit op de server.
- Geheimen (sleutels, wachtwoorden) maakt een script **op de server zelf**. Ze komen nooit in
  Git, in een chat of in een e-mail.
- Draait HorecaPOS nog op one.com? Lees eerst [§ 7 Verhuis van one.com](#7-verhuis-van-onecom).

## Inhoud

1. [Hoe het in elkaar zit](#1-hoe-het-in-elkaar-zit)
2. [Vereisten](#2-vereisten)
3. [Productie installeren](#3-productie-installeren)
4. [Nginx Proxy Manager](#4-nginx-proxy-manager)
5. [Eerste aanmelding](#5-eerste-aanmelding)
6. [Testomgeving](#6-testomgeving)
7. [Verhuis van one.com](#7-verhuis-van-onecom)
8. [Back-ups en externe kopie (rclone)](#8-back-ups-en-externe-kopie-rclone)
9. [Back-up terugzetten](#9-back-up-terugzetten)
10. [Updates](#10-updates)
11. [Dagelijks beheer](#11-dagelijks-beheer)
12. [Beveiliging](#12-beveiliging)
13. [Problemen oplossen](#13-problemen-oplossen)
14. [Terugvalplan](#14-terugvalplan)

---

## 1. Hoe het in elkaar zit

```
Internet ──443──▶ Nginx Proxy Manager (bestaand, Let's Encrypt)
                       │  netwerk van NPM (bv. npm_default)
          ┌────────────┴─────────────┐
          ▼                          ▼
  horecapos-prod-app:8080     horecapos-test-app:8080
   │  intern netwerk           │  intern netwerk
   ├─ db      (MariaDB 10.11)  ├─ db
   ├─ cron    (taken, elke min.)├─ cron
   └─ backup  (nachtelijke dump)└─ backup
```

Elke installatie staat in **een eigen map** met een eigen `.env`. Daardoor heeft ze ook eigen
containers, een eigen database en eigen volumes.

| Map | Wat |
|---|---|
| `/opt/horecapos/prod` | Productie, bv. `https://app.omewiet.be` |
| `/opt/horecapos/test` | Testomgeving, bv. `https://test.app.omewiet.be` |

Per installatie zijn er vier containers:

| Container | Taak |
|---|---|
| `app` | De webtoepassing (PHP 8.5 + Apache, als gewone gebruiker, poort 8080). Voert bij de start openstaande migraties uit. |
| `cron` | Draait elke minuut `scripts/cron.php`: e-mailwachtrij, herinneringen, opruimen, back-up in de app. |
| `db` | MariaDB 10.11. De gegevens staan in het volume `db-data`. |
| `backup` | Maakt elke nacht een dump in `./backups` en houdt er 14 dagen van bij. |

Er staat **geen enkele poort open naar buiten**. Alleen NPM bereikt de app, via het netwerk van
NPM.

Bestanden in de repository:

| Bestand | Inhoud |
|---|---|
| `compose.yaml` | De vier diensten |
| `compose.npm.yaml` | Koppeling met het netwerk van NPM (via `COMPOSE_FILE` in `.env`) |
| `compose.local.yaml` | Alleen om zonder proxy te testen op `127.0.0.1:8080` |
| `.env.docker.example` | Sjabloon voor `.env` |
| `docker/Dockerfile` | Het image (gebouwd op de server) |
| `docker/init-env.sh` | Maakt `.env` met willekeurige geheimen |
| `docker/update.sh` | Back-up, nieuwe code, bouwen, starten |
| `docker/backup.sh` | Nachtelijke dump (draait in de container `backup`) |
| `docker/restore.sh` | Een dump terugzetten |
| `docker/copy-prod-to-test.sh` | De database van productie naar test kopiëren |

## 2. Vereisten

- Linux-server, x86-64, minstens 2 GB RAM en 10 GB vrije schijf.
- **Docker Engine** met de **compose-plugin** (`docker compose version` werkt).
- **Git** en **openssl** (`apt install git openssl`).
- **Nginx Proxy Manager** draait al in Docker en heeft poorten 80 en 443.
- **DNS**: een A-record (en eventueel AAAA) per adres naar de server, bv. `app.omewiet.be` en
  `test.app.omewiet.be`.
- Een **SMTP-server** met een mailbox om te versturen (adres op je eigen domein).

Controle:

```bash
docker compose version
```

```bash
docker ps --format '{{.Names}}  {{.Image}}'
```

In de tweede lijst moet je de NPM-container zien (image `jc21/nginx-proxy-manager`).

## 3. Productie installeren

### 3.1 Code ophalen

```bash
sudo mkdir -p /opt/horecapos && sudo chown "$USER" /opt/horecapos
```

```bash
git clone https://github.com/wietsedeprins/HorecaPOS.git /opt/horecapos/prod
```

Staat de Docker-versie nog niet op `main` (nog geen pull request samengevoegd)? Haal dan de
werkbranch op: voeg `-b claude/horeca-pos-sprint-0-dn5cvy` toe aan `git clone`. `docker/update.sh`
volgt daarna die branch.

Voor een private repository gebruik je een *deploy key* (alleen-lezen) of een token met alleen
leesrechten. Dat token zet je nooit in `.env` of in een chat.

### 3.1b Zonder GitHub: met een bronarchief

Kun of wil je GitHub op de server niet gebruiken? Dan krijg je de code als één bestand,
`horecapos-<versie>.tar.gz`.

1. Zet het met `scp` op de server, bv. in je thuismap:
   ```bash
   scp horecapos-<versie>.tar.gz gebruiker@server:~
   ```
2. Pak het uit in de map van de installatie:
   ```bash
   mkdir -p /opt/horecapos/prod && tar -xzf ~/horecapos-<versie>.tar.gz --strip-components=1 -C /opt/horecapos/prod
   ```
3. Ga verder met § 3.2. `cat VERSION` toont welke versie er staat.

Bijwerken gaat dan met het nieuwe archief: `docker/update.sh ~/horecapos-<nieuwe-versie>.tar.gz`
(zie § 10).

Het bouwen haalt nog twee kleine PHP-bibliotheken op met Composer (packagist.org; de bestanden
zelf komen van github.com). Dat gebeurt anoniem: het gebruikt geen GitHub-account en telt niet
mee voor de limieten van jouw account.

### 3.2 `.env` maken

```bash
cd /opt/horecapos/prod
```

```bash
docker/init-env.sh prod app.omewiet.be
```

Het script:
- maakt `.env` (rechten `600`, alleen jij kunt het lezen) en de map `backups/` (`700`);
- vult een nieuwe `APP_KEY`, databasewachtwoorden en twee eenmalige setuptokens in;
- zoekt het Docker-netwerk van NPM en het adresbereik ervan (`APP_TRUSTED_PROXIES`);
- **toont geen enkel geheim**, en overschrijft nooit een bestaande `.env`.

Verhuis je van one.com? Vervang dan `APP_KEY` door de sleutel van one.com (zie § 7).

Vul daarna zelf aan:

```bash
nano .env
```

| Instelling | Wat |
|---|---|
| `MAIL_FROM_ADDRESS` | bv. `noreply@omewiet.be` |
| `MAIL_SMTP_HOST`, `MAIL_SMTP_PORT` | je SMTP-server; poort 587 (STARTTLS) of 465 (SSL) |
| `MAIL_SMTP_USERNAME`, `MAIL_SMTP_PASSWORD` | de mailbox; het wachtwoord alleen hier |
| `MONITOR_EMAIL` | optioneel: extra adres voor foutmeldingen |
| `BACKUP_HOUR`, `BACKUP_KEEP_DAYS` | standaard 3 uur 's nachts, 14 dagen |

Bewaar `APP_KEY` ook in je wachtwoordmanager. Raak je de sleutel kwijt, dan moeten alle PIN's
en de tweestapsverificatie opnieuw worden ingesteld.

```bash
grep ^APP_KEY= .env
```

Toon die regel alleen op je eigen scherm, niet in een gedeeld scherm of een chat.

### 3.3 Bouwen en starten

```bash
docker compose up -d --build
```

De eerste keer duurt dat enkele minuten. Daarna:

```bash
docker compose ps
```

`app` en `db` moeten op **healthy** staan; `cron` en `backup` op **Up**. De app heeft de
migraties al uitgevoerd:

```bash
docker compose exec app php scripts/migrate.php status
```

## 4. Nginx Proxy Manager

In NPM: **Hosts → Proxy Hosts → Add Proxy Host**.

| Tab | Veld | Waarde |
|---|---|---|
| Details | Domain Names | `app.omewiet.be` |
| | Scheme | `http` |
| | Forward Hostname / IP | `horecapos-prod-app` |
| | Forward Port | `8080` |
| | Cache Assets | uit (HorecaPOS zet zelf de cache-headers) |
| | Block Common Exploits | aan |
| | Websockets Support | uit (niet nodig) |
| SSL | SSL Certificate | *Request a new SSL Certificate* (Let's Encrypt) |
| | Force SSL | aan |
| | HTTP/2 Support | aan |
| | HSTS Enabled | aan (HorecaPOS zet het ook zelf) |

Bij **Advanced** hoeft niets. Alleen als je grote CSV-imports of foto's verwacht:

```
client_max_body_size 12m;
```

Controle in de browser: `https://app.omewiet.be/api/health` toont `{"status":"ok",...}`.

> **Waarom `horecapos-prod-app`?** `compose.npm.yaml` geeft de app die naam in het netwerk van
> NPM. Voor test wordt dat `horecapos-test-app`. Het IP-adres van een container verandert, de
> naam niet.

Werkt de proxy niet ("502 Bad Gateway")? Zie [§ 13](#13-problemen-oplossen).

## 5. Eerste aanmelding

Alleen bij een **nieuwe** installatie zonder gegevens. Bij een verhuis sla je dit over: je
gebruikers staan al in de database.

1. **Platformbeheerder** (jij als beheerder van de dienst): open `https://app.omewiet.be/platform/setup`.
   Het token staat in `.env`:
   ```bash
   grep ^PLATFORM_SETUP_TOKEN= .env
   ```
2. **Eerste zaak en eigenaar**: open `https://app.omewiet.be/setup` met het token uit:
   ```bash
   grep ^SETUP_TOKEN= .env
   ```
3. Maak beide tokens daarna **leeg** in `.env` (`SETUP_TOKEN=` en `PLATFORM_SETUP_TOKEN=`) en
   herstart:
   ```bash
   docker compose up -d
   ```
4. Meld je aan in `/beheer`, stel tweestapsverificatie en je kassa-PIN in.
5. Platformbeheer → **Klaar voor de lancering?**: stuur een testmail. Controleer dat de
   periodieke taken en de back-up op groen staan.

## 6. Testomgeving

De testomgeving is een volledige tweede installatie met `APP_ENV=staging`:
- een **oranje rand** en het label **TESTOMGEVING** op elk scherm, en "TEST ·" in de titel;
- **e-mail** gaat alleen naar adressen of domeinen op `MAIL_ALLOWLIST`. Alle andere berichten
  komen in `storage/logs/mail.log` met "[TESTOMGEVING, niet verstuurd]". Is de lijst leeg, dan
  wordt er niets verstuurd.

### 6.1 Installeren

```bash
git clone https://github.com/wietsedeprins/HorecaPOS.git /opt/horecapos/test
```

```bash
cd /opt/horecapos/test
```

```bash
docker/init-env.sh test test.app.omewiet.be
```

```bash
nano .env
```

Vul de SMTP-gegevens in, en `MAIL_ALLOWLIST`, bijvoorbeeld:

```
MAIL_ALLOWLIST=jouwnaam@omewiet.be,@omewiet.be
```

Een ingang met `@` vooraan geldt voor een heel domein. Gebruik in test bij voorkeur een andere
mailbox dan in productie.

```bash
docker compose up -d --build
```

In NPM: een tweede proxy host `test.app.omewiet.be` → `horecapos-test-app`, poort `8080`, met
dezelfde instellingen als in § 4.

### 6.2 Kopie van productie in test

Om een update eerst op echte gegevens te proberen:

```bash
cd /opt/horecapos/test
```

```bash
docker/copy-prod-to-test.sh /opt/horecapos/prod
```

Het script:
- controleert dat deze map `APP_ENV=staging` heeft en de andere `APP_ENV=production`;
- vraagt je om **KOPIEER** te typen;
- maakt een dump van productie (productie wordt **alleen gelezen**);
- vervangt de testdatabase en start test opnieuw (migraties van de testversie lopen dan
  automatisch);
- wist in test de API-sleutels van betaalaanbieders en zet ze uit, zodat test nooit echte
  betalingen start.

Test heeft een **eigen `APP_KEY`**. Daardoor werken in test niet:
- PIN's;
- tweestapsverificatie;
- QR-codes van productie.

Meld je met je wachtwoord aan. Voor de tweestapsverificatie zijn er twee mogelijkheden:
- reset ze in test (§ 11);
- zet in `test/.env` tijdelijk dezelfde `APP_KEY` als productie. Dat is veilig voor betalingen,
  want de betaalsleutels zijn gewist. Zet daarna wel weer een eigen sleutel.

## 7. Verhuis van one.com

Dit is het Docker-specifieke deel van `docs/VERHUIS-HOSTING.md`. Volg dat draaiboek voor het
moment, de toestellen, de print-bridge, Mollie en de controlelijst. Gebruik dit hoofdstuk voor
de server zelf.

**Belangrijk:** one.com draait nu de versie *Sprint 21B* (39 migraties, gecontroleerd op
21 december 2026; de laatste is `2026_12_13_000001_offline_devices`). De Docker-versie voert bij
de eerste start automatisch de 2 latere migraties uit (Sprint 23 en 24). Probeer dat toch eerst
in **test**.

Controleer het getal opnieuw vlak voor de verhuis (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

### 7.1 Generale repetitie in test (dagen vooraf)

1. Installeer test zoals in § 6.1.
2. In phpMyAdmin bij one.com: **Exporteren → Aangepast**:
   - alleen de tabellen die met `POS_` beginnen;
   - formaat SQL.

   Bewaar het bestand op je computer en zet het met `scp` in `/opt/horecapos/test/backups/`.
3. Zet het in test:
   ```bash
   cd /opt/horecapos/test
   ```
   ```bash
   docker/restore.sh backups/export-onecom.sql
   ```
4. Controleer dat de migraties gelukt zijn (41 regels `[applied]`):
   ```bash
   docker compose exec app php scripts/migrate.php status
   ```
5. Meld je aan op `test.app.omewiet.be`, bekijk de rapporten en de catalogus. Verkoop alleen
   proefbestellingen.

### 7.2 De verhuis zelf

1. Volg `docs/VERHUIS-HOSTING.md` § 2, stappen 1 tot 3: Z-rapport, `MAINTENANCE_MODE=true` op
   one.com, en een export (alleen `POS_`-tabellen).
2. Zet in `/opt/horecapos/prod/.env` dezelfde `APP_KEY` als op one.com, en herstart:
   ```bash
   docker compose up -d
   ```
3. Zet de export in productie:
   ```bash
   cd /opt/horecapos/prod
   ```
   ```bash
   docker/restore.sh backups/export-onecom.sql
   ```
4. Controleer de migraties en het aantal tickets:
   ```bash
   docker compose exec app php scripts/migrate.php status
   ```
   ```bash
   docker compose exec db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM POS_tickets"'
   ```
   Het aantal tickets moet gelijk zijn aan dat op one.com.
5. Mollie-webhooks (alleen als er abonnementen lopen):
   ```bash
   docker compose exec app php scripts/mollie-webhooks.php
   ```
6. Verder met `docs/VERHUIS-HOSTING.md` § 3 (toestellen opnieuw koppelen) en § 4
   (controlelijst).

## 8. Back-ups en externe kopie (rclone)

### 8.1 Wat er al gebeurt

| Wat | Waar | Hoe lang |
|---|---|---|
| Nachtelijke dump van de hele database (`backup`-container) | `/opt/horecapos/prod/backups/horecapos-prod-JJJJ-MM-DD_UUMMSS.sql.gz` | 14 dagen (`BACKUP_KEEP_DAYS`) |
| Back-up in de app zelf (Sprint 20, Platformbeheer) | volume `storage`, map `storage/backups` | zoals ingesteld in de app |
| Dump vlak voor elke update (`docker/update.sh`) | `backups/` | 14 dagen |

Meteen een extra dump maken:

```bash
docker compose run --rm --no-deps backup now
```

### 8.2 Externe kopie met rclone

Een back-up op dezelfde server helpt niet als de server stuk gaat. Kopieer de dumps daarom elke
nacht naar een andere plaats, bv.:
- een S3-bucket (Backblaze B2, Wasabi, Scaleway);
- een andere server via SFTP;
- Google Drive.

1. Installeer rclone op de server (niet in Docker):
   ```bash
   sudo apt install rclone
   ```
2. Stel een bestemming in. rclone vraagt zelf om de sleutels; die komen in
   `~/.config/rclone/rclone.conf` op de server, nergens anders.
   ```bash
   rclone config
   ```
   Kies bv. de naam `extern`.
3. Probeer het één keer met de hand:
   ```bash
   rclone copy /opt/horecapos/prod/backups extern:horecapos-prod --include '*.sql.gz' -v
   ```
4. Plan het in de crontab van je gebruiker (een uur na de dump):
   ```bash
   crontab -e
   ```
   Voeg deze regel toe:
   ```
   15 4 * * * rclone copy /opt/horecapos/prod/backups extern:horecapos-prod --include '*.sql.gz' --max-age 48h >> /opt/horecapos/rclone.log 2>&1
   ```
   `copy` verwijdert niets op de bestemming. Stel daar zelf een bewaartermijn in, bv. 90 dagen
   met een *lifecycle rule* van de bucket.
5. Versleutelen (aangeraden bij een publieke cloud): maak in `rclone config` een *crypt*-remote
   boven op `extern`. Bewaar het crypt-wachtwoord in je wachtwoordmanager; zonder dat
   wachtwoord is de kopie onbruikbaar.

Controleer maandelijks: staat de dump van vannacht extern? Lukt een terugzetting in test
(§ 9)?

## 9. Back-up terugzetten

```bash
cd /opt/horecapos/prod
```

```bash
ls -lt backups | head
```

```bash
docker/restore.sh backups/horecapos-prod-2026-12-21_030000.sql.gz
```

Het script:
- vraagt je om **HERSTEL** te typen;
- maakt eerst een veiligheidsdump van de huidige toestand;
- legt app en cron stil, vervangt de database en start alles opnieuw;
- vergelijkt het schema met een verse opbouw op dezelfde versie (`scripts/schema-check.php`) en
  zet ontbrekende CHECK-regels terug. Een export uit phpMyAdmin laat die regels weg (getest met
  phpMyAdmin 5.2.3 bij one.com). Wijkt er iets anders af, dan stopt het script en blijven app en
  cron uit;
- laat openstaande migraties bij de start uitvoeren.

Een externe kopie terughalen:

```bash
rclone copy extern:horecapos-prod/horecapos-prod-2026-12-21_030000.sql.gz /opt/horecapos/prod/backups/
```

**Oefen dit in test**, niet de eerste keer in productie. Je kunt een dump van productie
gewoon in test terugzetten (§ 6.2 legt uit wat er met PIN's en tweestapsverificatie gebeurt).

## 10. Updates

Altijd eerst in test, dan in productie.

```bash
cd /opt/horecapos/test
```

```bash
docker/update.sh
```

Het script:
- maakt een dump van de database;
- haalt de nieuwe code op (`git pull --ff-only`);
- bouwt het image opnieuw en start;
- wacht tot de app gezond is en toont de migratiestatus.

Zonder git (§ 3.1b): geef het nieuwe bronarchief mee. De dump en de rest gebeuren hetzelfde.

```bash
docker/update.sh ~/horecapos-<nieuwe-versie>.tar.gz
```

Een bepaalde versie (tag of commit):

```bash
docker/update.sh v1.24.0
```

Alles in orde in test? Doe hetzelfde in `/opt/horecapos/prod`, op een moment zonder verkoop.
De onderbreking duurt meestal minder dan een minuut.

**Terug naar de vorige versie:**
1. `docker/update.sh <vorige-commit>`.
2. Heeft de nieuwe versie migraties uitgevoerd, zet dan ook de dump van vlak voor de update
   terug (§ 9). Migraties worden nooit automatisch teruggedraaid.

**Docker en MariaDB zelf bijwerken** (beveiligingsupdates van de basisimages), bv. maandelijks:

```bash
docker compose pull db backup
```

```bash
docker compose build --pull
```

```bash
docker compose up -d
```

## 11. Dagelijks beheer

Altijd in de map van de installatie (`cd /opt/horecapos/prod`).

| Wat | Opdracht |
|---|---|
| Status | `docker compose ps` |
| Logs van de app (Apache, PHP-fouten) | `docker compose logs --tail 100 app` |
| Logs van de taken | `docker compose logs --tail 50 cron` |
| Logs van de back-up | `docker compose logs --tail 20 backup` |
| Logbestanden van HorecaPOS | `docker compose exec app ls storage/logs` |
| Migratiestatus | `docker compose exec app php scripts/migrate.php status` |
| Alles herstarten | `docker compose restart` |
| Stoppen (gegevens blijven) | `docker compose stop` |
| Onderhoudsmodus | `MAINTENANCE_MODE=true` in `.env`, dan `docker compose up -d` |

**Wachtwoord of tweestapsverificatie van de eigenaar resetten.** De scripts maken SQL in de
container. Je voert die SQL daarna zelf uit, zonder phpMyAdmin. Het wachtwoord typ je verborgen
in; het komt nergens op het scherm.

1. Maak de SQL. Voor een nieuw wachtwoord:
   ```bash
   docker compose exec app sh -c 'php scripts/reset-password.php > /tmp/reset.sql'
   ```
   Voor de tweestapsverificatie:
   ```bash
   docker compose exec app sh -c 'php scripts/reset-mfa.php > /tmp/reset.sql'
   ```
2. Voer de SQL uit:
   ```bash
   docker compose exec -T app cat /tmp/reset.sql | docker compose exec -T db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"'
   ```
3. Verwijder het bestand weer:
   ```bash
   docker compose exec app rm /tmp/reset.sql
   ```

**Een databaseconsole** (alleen als je weet wat je doet):

```bash
docker compose exec db sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u"$MARIADB_USER" "$MARIADB_DATABASE"'
```

## 12. Beveiliging

- **Geen open poorten.** Alleen NPM komt binnen. Laat in de firewall alleen 22, 80 en 443 open:
  ```bash
  sudo ufw allow OpenSSH && sudo ufw allow 80,443/tcp && sudo ufw enable
  ```
  Docker kan poorten langs ufw openzetten. Daarom publiceert `compose.yaml` er bewust geen
  enkele. Gebruik `compose.local.yaml` nooit op een publiek adres.
- **`.env`** heeft rechten `600`. De app krijgt de waarden als omgevingsvariabelen, er staat
  geen `.env` in het image. Wie `docker` mag gebruiken, kan ze wel lezen
  (`docker inspect`): geef alleen beheerders toegang tot de groep `docker`.
- **Vertrouwde proxy.** `APP_TRUST_PROXY=true` met `APP_TRUSTED_PROXIES` (het adresbereik van
  het NPM-netwerk). HorecaPOS aanvaardt `X-Forwarded-For` en `X-Forwarded-Proto` alleen van
  die adressen.
  - Het IP van de gast is het eerste adres van rechts in `X-Forwarded-For` dat niet van een
    proxy is. Dat telt voor aanmeldpogingen en het auditlog.
  - Verandert het netwerk van NPM, pas dan `APP_TRUSTED_PROXIES` aan:
    ```bash
    docker network inspect npm_default -f '{{range .IPAM.Config}}{{.Subnet}} {{end}}'
    ```
- **Als gewone gebruiker.** De app draait als `www-data`, niet als root. De code in het image is
  alleen-lezen voor de app; enkel `storage/` is schrijfbaar.
- **Back-ups** bevatten alle gegevens (ook persoonsgegevens van leden). Daarom:
  - de map `backups/` heeft rechten `700`;
  - versleutel de externe kopie (§ 8.2).
- **Healthcheck** `/api/health` toont alleen `ok` of `degraded`. Geen versies, paden of
  databasegegevens.
- **Testomgeving**: zet er geen echte betaalsleutels in. De kopie uit productie wist ze.
  `MAIL_ALLOWLIST` voorkomt dat leden mail krijgen uit test.

## 13. Problemen oplossen

| Probleem | Oorzaak en oplossing |
|---|---|
| `docker compose up` meldt `NPM_NETWORK ontbreekt` of `network ... not found` | Zet in `.env` de juiste naam (`docker network ls`; het netwerk van de NPM-container). |
| NPM toont **502 Bad Gateway** | <ul><li>Staat de app op *healthy* (`docker compose ps`)?</li><li>Klopt de Forward Hostname (`horecapos-prod-app`) en poort `8080`?</li><li>Zit de NPM-container in hetzelfde netwerk (`docker network inspect <netwerk>`)?</li></ul> |
| `app` blijft *starting* of *unhealthy* | `docker compose logs app`. Meestal: database niet bereikbaar, of een migratie faalt. Die melding staat bovenaan de log. |
| Aanmelden lukt niet, de pagina laadt opnieuw | De sessiecookie is *secure*. Controleer dat je via `https://` werkt en dat `APP_TRUSTED_PROXIES` het NPM-netwerk bevat. |
| Geen e-mail | <ul><li>Platformbeheer → testmail.</li><li>`docker compose logs cron`.</li><li>Kloppen `MAIL_SMTP_*`?</li><li>In test: staat het adres op `MAIL_ALLOWLIST`?</li></ul> |
| Geen nachtelijke dump | `docker compose logs backup`. Is de schijf vol (`df -h`)? |
| Schijf vol | Ruim oude images op met `docker image prune` en kijk de grootte na van `backups/`. |

## 14. Terugvalplan

- **Tijdens een update** gaat iets mis: werk verder op papier (`docs/TERUGVALPLAN.md`). Ga terug
  naar de vorige versie en de dump van vlak voor de update (§ 10).
- **Server onbruikbaar**:
  1. Nieuwe VPS, en dit draaiboek vanaf § 3 met dezelfde `APP_KEY` uit je wachtwoordmanager.
  2. Zet de laatste externe dump terug (§ 9).
  3. Pas de DNS aan.
- **Na de verhuis**: zolang de one.com-installatie nog staat (2 weken, zie
  `docs/VERHUIS-HOSTING.md` § 7), kun je daar terug.
  - Alles wat na de verhuis in Docker verkocht werd, staat dan niet in one.com.
  - Noteer zulke verkopen op papier en zet ze daar opnieuw in.
