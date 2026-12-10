# Beveiligingsaudit HorecaPOS (december 2026)

Uitgevoerd op 3 december 2026, op de code van Sprint 17 (commit `906ccc6`).
Doel: de kans op misbruik zo klein mogelijk maken. Het verslag zegt wat goed zit, wat beter
kan, en hoe je het oplost. Er is **niets gewijzigd** aan de code of aan pos.omewiet.be.

## Samenvatting

HorecaPOS is degelijk beveiligd. Er is **geen kritiek of hoog risico** gevonden:

- geen SQL-injectie;
- geen cross-site scripting (XSS);
- geen ontbrekende aanmeldcontrole;
- geen gelekte geheimen;
- geen kwetsbare bibliotheken.

Er zijn **3 punten met een middelgroot risico** en **6 kleine punten**. Geen enkel punt
geeft een aanvaller toegang tot gegevens. Ze gaan over:

- **overbelasting**: de site onbereikbaar maken;
- **raden van een PIN**: alleen mogelijk op een gekoppeld toestel;
- **beschikbaarheid**: QR-bestellen en het aanmelden van de eigenaar.

| # | Punt | Risico | Werk |
|---|---|---|---|
| B1 | Geen limiet op de grootte van een aanvraag: één aanvaller kan de 4 PHP-processen bezet houden | Middel | Klein (`.htaccess` + 5 regels code) |
| B2 | QR-bestellen: 10 per uur per IP-adres blokkeert gasten op dezelfde café-wifi | Middel (beschikbaarheid) | Klein |
| B3 | PIN raden op een gekoppeld toestel: ± 1 440 pogingen per dag per persoon, zonder melding | Middel | Klein |
| B4 | Iedereen kan de aanmelding van de eigenaar 15 minuten blokkeren (5 foute pogingen) | Laag | Klein |
| B5 | Vier verschillende CSV-functies; twee laten een formule door in Excel | Laag | Klein |
| B6 | Statische bestanden (JS/CSS) zonder CSP- en HSTS-header | Laag | Klein (`.htaccess`) |
| B7 | Platformbeheer (`/platform`) is vanaf elk IP-adres bereikbaar | Laag | Klein (optioneel) |
| B8 | Geen controle op gelekte wachtwoorden | Laag | Middel (optioneel) |
| B9 | Geen melding bij verdachte activiteit (blokkades, veel foute PIN's) | Laag | Middel |

Aanbevolen: B1 tot B5 samen in één kleine sprint (± 1 dag), daarna B6 tot B9 waar gewenst.

---

## Werkwijze

| Onderdeel | Hoe |
|---|---|
| Alle routes | Script dat **alle 282 routes** laadt en per route de middleware oplijst: aanmelding, CSRF, sessie. |
| Elke route zonder aanmelding | Een voor een nagelezen (106 regels, waarvan de helft dubbel; 53 unieke publieke routes). |
| Elke wijzigende route zonder CSRF | Een voor een nagelezen (7 routes). |
| SQL | Alle queries met een variabele in de SQL-tekst gezocht en nagekeken (18 plaatsen). |
| JavaScript | Gezocht naar `innerHTML`, `eval`, `document.write`, `new Function` en gevaarlijke links. |
| Server-HTML | Alle `<?= ... ?>` in de views nagekeken op escaping. |
| Aanmelden | Wachtwoord, tweestapsverificatie, PIN, koppelcode, wachtwoord vergeten, setup-pagina's, platformbeheer. |
| Cryptografie | Hashing, versleuteling, tokens, cookies, sessies. |
| Webhooks | Mollie (abonnement, hardware, terminal), SumUp, Epson Server Direct Print. |
| Uploads en exports | Afbeeldingen, CSV-import, CSV-export, archief-ZIP. |
| Bibliotheken | `composer audit` op `composer.lock`. |
| Werkende server | Lokale testserver met `curl`: headers, foutmeldingen, ontbrekende CSRF, geen aanmelding. |
| Bestaande tests | De isolatietest tussen verenigingen (`TenantIsolationTest`) en de CSRF-test bestaan al en slagen (281 tests, Sprint 17). |

**Niet gedaan** (eerlijk gemeld):
- **pos.omewiet.be is niet van buitenaf gescand**: het netwerk van deze werkomgeving blokkeert
  die site. Zie "Zelf nakijken" onderaan.
- **Geen echte penetratietest** door een derde partij, en geen fuzzing.
- **Niet na te kijken vanuit de code**: de instellingen bij one.com (account, FTP, phpMyAdmin,
  back-ups).

Schaal: **Kritiek** = nu misbruikbaar, gegevens in gevaar. **Hoog** = misbruikbaar met weinig
moeite. **Middel** = misbruikbaar onder voorwaarden, of beschikbaarheid in gevaar. **Laag** =
verbetering, klein risico.

---

## Wat goed zit (getoetst)

| Onderwerp | Bevinding | Bewijs |
|---|---|---|
| SQL-injectie | Alle queries gebruiken echte prepared statements (`ATTR_EMULATE_PREPARES = false`). De 18 plaatsen met een variabele tabel- of kolomnaam gebruiken altijd een vaste lijst in de code, nooit invoer van buiten. | `app/Core/Database/Database.php:124`, bv. `SubscriptionService::adminUpdate`, `ClubRepository::featureOn` |
| XSS in het scherm | De JavaScript gebruikt nergens `innerHTML`, `eval` of `document.write`. Alles gaat via `textContent`. Links uit de databank (hardware) moeten met `https://` beginnen. | `resources/js/*`, `HardwareService.php:251` |
| XSS op de server | Alle uitvoer in de views gaat via `$e()` (htmlspecialchars). De twee uitzonderingen zijn tekst die al door `LegalText` ge-escaped is. | `app/Views/**` |
| Content-Security-Policy | Streng: alleen eigen scripts en stijlen, geen inline code, geen frames (`frame-ancestors 'none'`). Ook als er toch ergens XSS zou insluipen, wordt die code niet uitgevoerd. | `SecurityHeadersMiddleware.php` |
| CSRF | Elke wijzigende route met een sessie heeft `CsrfMiddleware`. De 7 uitzonderingen zijn terecht: webhooks, de printer, QR-gasten en de hardware-aanvraag. Die werken zonder cookie en controleren zelf (token in de URL, ophalen bij Mollie, rate limit). | route-overzicht |
| Aanmeldcontrole | Elke API-route met gegevens heeft een aanmeld-middleware. De 53 publieke routes zijn bedoeld publiek: pagina's zonder gegevens, inloggen, webhooks, gast-QR, hardware-site. | route-overzicht |
| Isolatie tussen verenigingen | Elke query filtert op `organization_id`. De bestaande isolatietest overloopt automatisch alle routes met een id (Sprint 17: ook vestigingen). | `TenantIsolationTest` |
| Wachtwoorden | Argon2id (19 MiB, t=2). Minstens 12 tekens. Even lange responstijd voor bestaande en onbestaande accounts (geen opsporing van e-mailadressen). | `PasswordHasher.php`, `BackofficeAuth.php:84` |
| Tweestapsverificatie | Verplicht voor iedereen in Beheer en in platformbeheer. Het TOTP-geheim staat versleuteld (libsodium). Elke code kan maar één keer gebruikt worden. | `MfaService`, `SecretBox.php` |
| PIN's | HMAC met `APP_KEY` en daarna Argon2id: een gelekte databank alleen is niet genoeg om PIN's te kraken. Triviale PIN's (1111, 1234) worden geweigerd. | `PinHasher.php` |
| Sessies | `HttpOnly`, `Secure`, `SameSite=Lax`, strikte modus, een nieuwe sessie-id na aanmelden. Time-out na 30 minuten inactiviteit en na 12 uur. Bestanden buiten de webmap (0700). | `NativeSessionStore.php`, `SessionManager.php` |
| Toestellen | 256-bit token in een cookie `HttpOnly; Secure; SameSite=Strict`. In de databank staat alleen de SHA-256. Koppelcode 10 minuten geldig, 10 pogingen per kwartier. Intrekken werkt meteen. | `DeviceAuth.php` |
| Tokens in e-mails | Alleen de hash staat in de databank; eenmalig bruikbaar; verlopen na 1 uur. | `EmailTokens.php` |
| Setup-pagina's | Alleen met een lang token uit `.env`, vergeleken met `hash_equals`, rate-limited. Definitief uit zodra er een account bestaat. | `SetupService.php`, `PlatformSetupService.php` |
| Webhooks | Mollie: de app gelooft de webhook niet, maar haalt de betaling zelf op bij Mollie (`GET payments/{id}`). Het id-formaat wordt gecontroleerd. | `SubscriptionService::handlePayment` |
| Uploads | Alleen afbeeldingen (jpeg/png/webp, gecontroleerd met `getimagesizefromstring`), alleen door platformbeheer, opgeslagen in de databank (niet als bestand in de webmap). | `HardwareService.php:273` |
| E-mail | Geen header-injectie: ontvanger gevalideerd, CR/LF verwijderd uit onderwerp en naam. | `Mail/Message.php` |
| Foutmeldingen | In productie nooit technische details, ook niet bij een configuratiefout (`APP_DEBUG` wordt geforceerd uit). Databasefouten tonen geen host of gebruiker. | `Bootstrap.php`, `Database.php:133` |
| Logboek | Wachtwoorden, tokens, e-mailadressen en telefoonnummers worden gemaskeerd. 30 dagen bewaard. | `Logger.php` |
| Healthcheck | Alleen `ok`/`fail`, geen versies of paden. | `/api/health` |
| Bestanden afschermen | Document root = `public/`. Extra `.htaccess` in elke map, verborgen bestanden en `.env`, `.sql`, `.log`, ... geblokkeerd. Geen `X-Powered-By`. | `public/.htaccess`, `Response.php:95` |
| Bibliotheken | Maar één bibliotheek in productie (`chillerlan/php-qrcode` 5.0.5). `composer audit`: **geen bekende kwetsbaarheden**. De release bevat geen testbibliotheken (`--no-dev`). | `composer.lock`, `build-release.sh` |
| Rate limiting | Op aanmelden, PIN, koppelcode, MFA, wachtwoord vergeten, aanmelden als vereniging, QR, hardware-aanvragen, webhooks en managergoedkeuring. | `RateLimiter.php` en 15 aanroepers |
| HTTPS | One.com stuurt door naar HTTPS. HSTS en Secure-cookies zijn op productie eerder geverifieerd (`DEPLOYMENT.md`, regel 22). | |

---

## Bevindingen

### B1. Geen limiet op de grootte van een aanvraag — Middel

**Wat**: elke aanvraag leest de volledige inhoud in het geheugen (`file_get_contents('php://input')`),
ook vóór de aanmeldcontrole. De hosting staat `post_max_size = 256 MB` toe. Er is geen
`LimitRequestBody`.

**Waarom een risico**: one.com Beginner heeft **4 PHP-processen**. Iemand zonder account kan
langzaam 4 grote aanvragen tegelijk sturen. Dan zijn alle processen bezet en wacht de kassa,
zolang de aanvaller doorgaat. Daar is geen geavanceerde kennis voor nodig.

**Bewijs**: `app/Core/Http/Request.php:60`; `public/.htaccess` (geen limiet); `DEPLOYMENT.md:20`.

**Oplossing**:
1. In `public/.htaccess`: `LimitRequestBody 12582912` (12 MB). Apache weigert dan grotere
   aanvragen nog vóór PHP start.
2. In `Request::fromGlobals`: als `Content-Length` groter is dan 12 MB, de inhoud niet lezen
   en meteen 413 antwoorden.

12 MB is ruim genoeg voor de CSV-import en de hardwarefoto's.

### B2. QR-bestellen: limiet per IP-adres treft alle gasten op de café-wifi — Middel (beschikbaarheid)

**Wat**: na **10 QR-bestellingen per uur vanaf hetzelfde IP-adres** wordt dat IP-adres een uur
geblokkeerd.

**Waarom een risico**: alle gasten op de wifi van het café hebben hetzelfde publieke IP-adres.
Ook mobiele providers zetten veel klanten achter één adres. Op een drukke dag met QR-bestellen
op de wifi:
- weigert de 11e bestelling binnen het uur;
- daarna kan **niemand op die wifi** nog een uur via QR bestellen.

Iemand met kwade bedoelingen kan dat ook expres doen, met 10 kleine bestellingen.

**Bewijs**: `app/Modules/Qr/QrService.php:213` en `:279`; staat ook zo in `SECURITY.md:205`.

**Oplossing**:
- De limiet per IP-adres optrekken naar bv. 60 per uur, en als sleutel de tafel samen met het
  IP-adres gebruiken. De bestaande limieten blijven: één bestelling per 30 s per tafel, en een
  maximumbedrag per bestelling.
- Zo nodig de limiet instelbaar maken per vestiging.

### B3. PIN raden op een gekoppeld toestel — Middel

**Wat**: na 5 foute PIN's wordt die persoon op dat toestel **5 minuten** geblokkeerd. Daarna
kan het opnieuw. Dat geeft ± 1 440 pogingen per dag. Een PIN van 4 cijfers (± 10 000
mogelijkheden) is zo gemiddeld na ± 3,5 dagen gevonden. De blokkades staan in de audit-log,
maar niemand krijgt een melding.

**Waarom een risico**: alleen met een **gekoppeld toestel** van de zaak (een tablet aan de toog
of een gestolen tablet). Met een PIN kan iemand verkopen, annuleren of terugbetalen op naam van
een collega.

**Bewijs**: `app/Modules/Auth/StaffAuth.php:25-27` en `:63-86`.

**Oplossing**:
- **Oplopende blokkade**: 5 min, dan 30 min, dan 4 uur, met een teller die pas na 24 uur zonder
  fouten terug op nul gaat.
- Na bv. 3 blokkades op één dag krijgt de eigenaar een e-mail, en een melding op het tabblad
  Start.
- Voor managers en eigenaars eventueel 6 cijfers verplicht maken.

### B4. De aanmelding van de eigenaar blokkeren — Laag

**Wat**: 5 foute wachtwoorden voor een e-mailadres blokkeren dat adres 15 minuten, **van
overal**. Wie het e-mailadres van de eigenaar kent, kan Beheer zo onbereikbaar houden, met 5
aanvragen per kwartier. De kassa werkt gewoon verder (toestel + PIN).

**Bewijs**: `app/Modules/Auth/BackofficeAuth.php:39-42` en `:93`.

**Oplossing**:
- De blokkade per combinatie e-mailadres + IP-adres zetten (5 pogingen).
- Daarnaast een ruimere limiet per e-mailadres alleen (bv. 50 per uur), tegen raden vanaf
  veel adressen.
- De bestaande limiet per IP-adres (30) blijft.

### B5. CSV-exports: niet overal dezelfde bescherming — Laag

**Wat**: er zijn vier aparte stukjes code die CSV maken. Alleen `Analytics\Csv` beschermt
volledig tegen formules in Excel en tegen regeleinden in een veld.

**Verschillen**:
- `ReportService.php:183` (Z-rapport) laat een waarde door die met een cijfer begint, bv.
  `-1+...`;
- `MemberService.php:323` en `InvoiceService.php:193` zetten een veld met een regeleinde niet
  tussen aanhalingstekens;
- `AnalyticsController.php:152` (alle vestigingen) beschermt de naam van de vestiging niet.

**Waarom een risico**: klein.
- De waarden komen van het eigen personeel of uit een import: productnamen, ledennamen,
  notities, de naam van een vestiging.
- Een veld dat met `=`, `+` of `@` begint, wordt nu bijna overal al onschadelijk gemaakt.
- De gaten:
  - een waarde als `-1+...` in het Z-rapport;
  - een regeleinde in een ledenveld, dat de rijen in Excel door elkaar schuift;
  - een vestigingsnaam die met `=` begint.

**Oplossing**: overal `App\Modules\Analytics\Csv::build()` gebruiken, met één test.

### B6. Statische bestanden zonder CSP en HSTS — Laag

**Wat**: Apache serveert JS/CSS/afbeeldingen rechtstreeks. Die krijgen alleen `nosniff` en
`Referrer-Policy`, geen `Content-Security-Policy` en geen `Strict-Transport-Security`.

**Waarom een risico**: klein. Een SVG die je rechtstreeks opent, kan zonder CSP script bevatten.
Er staan alleen eigen SVG's in `public/assets/`, dus dit is een verdediging voor later.

**Oplossing**: in `public/.htaccess` voor statische bestanden:
- `Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'`;
- `Strict-Transport-Security: max-age=31536000`.

### B7. Platformbeheer vanaf elk IP-adres bereikbaar — Laag

**Wat**: `/platform` (alle verenigingen, abonnementen, facturen) is beschermd met een
wachtwoord, verplichte tweestapsverificatie en een rate limit. Het aanmeldscherm staat wel
open voor heel het internet.

**Oplossing (optioneel)**: in `.env` een lijst met toegelaten IP-adressen voor
`/api/v1/platform/*`, bv. het vaste IP van thuis of kantoor. Alleen nuttig met een vast
IP-adres. Anders volstaat de huidige bescherming.

### B8. Geen controle op gelekte wachtwoorden — Laag

**Wat**: de enige regel is minstens 12 tekens. `Welkom2026!!` mag dus.

**Oplossing (optioneel)**: een lijst met de 10 000 meest gebruikte wachtwoorden meeleveren
(± 80 kB) en die weigeren. Geen externe dienst nodig. Door de verplichte tweestapsverificatie
is het risico al klein.

### B9. Geen melding bij verdachte activiteit — Laag

**Wat**: blokkades worden gelogd, maar niemand krijgt een melding:
- `auth.login.locked`;
- `auth.pin.locked`;
- veel foute koppelcodes;
- foute setup-tokens.

**Oplossing**: een dagelijkse samenvatting per e-mail naar de eigenaar (of het platform) als
er blokkades waren. Dat kan met de bestaande taak `TaskRunner`.

---

## Wat je zelf best nakijkt (buiten de code)

Een groot deel van het risico zit niet in de code, maar in de accounts errond:

| Wat | Waarom | Hoe |
|---|---|---|
| **Tweestapsverificatie op je one.com-account** | Wie je one.com-wachtwoord heeft, heeft alles: bestanden, `.env`, databank | one.com → Account → Beveiliging |
| **Tweestapsverificatie op Mollie en je e-mail** | Via je e-mail kan iemand het wachtwoord van Beheer resetten (de tweestapsverificatie blijft wel nodig) | Mollie Dashboard, Gmail |
| **SFTP, geen gewoon FTP** in Cyberduck | FTP verstuurt je wachtwoord leesbaar | Cyberduck → bladwijzer → protocol "SFTP" |
| **`.env` niet leesbaar voor anderen** | Bevat `APP_KEY` en het databankwachtwoord | Cyberduck → Info → rechten **600** of **640** |
| **`APP_KEY` veilig bewaren**, buiten de server | Zonder deze sleutel werken PIN's, versleutelde MFA-geheimen en QR-tokens niet meer na een verhuis | Wachtwoordbeheerder |
| **Back-ups** | Bescherming tegen fouten en ransomware | one.com back-up + af en toe een export via phpMyAdmin, versleuteld bewaard |
| **Headers van de live site** | Bevestigen dat alles ook op productie klopt | Open `https://securityheaders.com` en `https://developer.mozilla.org/observatory` met `pos.omewiet.be`. Verwacht: A of A+. |
| **Oude toestellen intrekken** | Een tablet die weg is, heeft nog een geldige cookie | Beheer → Toestellen → Intrekken |

Snelle controle vanaf je eigen computer (alleen lezen, verandert niets):

```bash
curl -sI https://pos.omewiet.be/beheer
```

```bash
curl -s -o /dev/null -w "%{http_code}\n" https://pos.omewiet.be/.env
```

Verwacht bij de eerste: `content-security-policy`, `strict-transport-security`,
`x-frame-options: DENY` en géén `x-powered-by`. Bij de tweede: `403` of `404`.
