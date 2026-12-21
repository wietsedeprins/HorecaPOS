# Beveiliging — HorecaPOS

## Principes

1. **Veilig standaardgedrag**: productie toont nooit technische details; debug wordt in
   `APP_ENV=production` geforceerd uitgeschakeld.
2. **Least privilege**: aparte databasegebruiker per omgeving, alleen rechten op de eigen database.
3. **Geen geheimen in code of Git**: alleen `.env.example` met lege waarden; `.env` staat in `.gitignore`.
4. **Defense in depth**: document root = `public/`; daarnaast `.htaccess`-blokkades op alle interne mappen.
5. **Dataminimalisatie**: log geen persoonsgegevens of geheimen.

## Geïmplementeerd in Sprint 0

| Maatregel | Waar |
|---|---|
| Front controller; enkel `public/` is publiek | `public/index.php`, `public/.htaccess` |
| Blokkade van `app/`, `config/`, `storage/`, `vendor/`, `.env`, dotfiles, root-bestanden | `.htaccess` (root) + `.htaccess` per map |
| Prepared statements, geen emulatie | `app/Core/Database/Database.php` |
| Verbindingsfout zonder host/gebruiker/wachtwoord in de boodschap | `DatabaseConnectionException` |
| Centrale foutafhandeling met referentiecode; geen stacktrace/paden/SQL naar de gebruiker | `app/Core/ErrorHandler.php` |
| PHP-warnings worden exceptions | `ErrorHandler::register()` |
| Logging met redactie van gevoelige sleutels (password, token, pin, email, iban, …), DSN-maskering, traces zonder argumenten | `app/Core/Logging/Logger.php` |
| Security headers: CSP, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, COOP, HSTS (enkel via HTTPS) | `SecurityHeadersMiddleware` |
| Header-injectie onmogelijk (CR/LF gestript) | `Response::setHeader()` |
| Sessies: HttpOnly, Secure, SameSite, strict mode, geen trans-sid, idle- en absolute timeout, ID-regeneratie | `app/Core/Session/SessionManager.php` |
| CSRF-token per sessie, constant-time vergelijking | `SessionManager`, `CsrfMiddleware` |
| Wachtwoord-/PIN-hashing via Argon2id (fallback bcrypt) | `app/Services/Security/PasswordHasher.php` |
| Healthcheck lekt geen versie, paden, hosts of foutdetails | `HealthController`, `HealthService` |
| Logs automatisch verwijderd na 30 dagen (`LOG_RETENTION_DAYS`), zonder cron | `Logger::prune()` |
| Geen `X-Powered-By`-header (PHP-versie) | `Response::send()` |
| Template-escaping (`$e()`), template-namen gevalideerd | `app/Core/View.php` |
| Migraties alleen via CLI of handmatig; geen webinstallateur | `scripts/migrate.php` (weigert niet-CLI) |
| Geen standaardaccounts of -wachtwoorden | — |

## Authenticatie en autorisatie (Sprint 1, geïmplementeerd)

| Onderdeel | Uitwerking | Code |
|---|---|---|
| Back-office-login | E-mail + wachtwoord (min. 12 tekens); gelijke foutmelding en responstijd voor onbekend account en fout wachtwoord; vereist `backoffice.access` | `BackofficeAuth` |
| Hashing | Argon2id 19 MiB / t=2 / p=1 (afgestemd op 128 MB en 4 processen); automatische herhashing bij gewijzigde parameters | `PasswordHasher` |
| Kassa-PIN | 4–6 cijfers, triviale PIN's geweigerd; HMAC-SHA256 met `APP_KEY` (pepper, alleen in `.env`) vóór Argon2id; alleen geldig op een gekoppeld toestel | `PinHasher`, `StaffAuth` |
| Toestellen | Eenmalige koppelcode (8 tekens, 10 min geldig, alleen SHA-256 opgeslagen); 256-bit token in cookie `HttpOnly; Secure; SameSite=Strict`; intrekken werkt onmiddellijk | `DeviceAuth`, `DeviceAdminService` |
| Sessies | PHP-bestandssessies in `storage/sessions`; read-only geopend en direct gesloten (geen sessielock); ID vernieuwd bij login/PIN/logout; idle 30 min, absoluut 12 u; `session_version` per gebruiker maakt alle sessies ongeldig bij uitschakelen of wachtwoord-/PIN-wijziging | `SessionManager`, `NativeSessionStore` |
| Kassa-vergrendeling | Na 60 s inactiviteit (instelbaar per vestiging), server- én clientzijdig | `StaffAuth::current()` |
| CSRF | Token per sessie op alle state-wijzigende API-routes, ook login en koppelen | `CsrfMiddleware` |
| Rate limiting | Login 5/15 min per e-mail en 30/15 min per IP; PIN 5/5 min per gebruiker per toestel; koppelen 10/15 min per IP; sleutels gehasht; opruimen zonder cron | `RateLimiter` |
| Autorisatie | Rechten per vestiging via rol; controle in middleware (aangemeld + `backoffice.access`) én in elke use case | `Authorizer`, `AuthContext` |
| Geen privilege-escalatie | Rol toekennen alleen als alle rechten ervan ook rechten van de beheerder op die vestiging zijn; gebruikers met meer rechten (bv. eigenaar) niet wijzigbaar door een manager; eigenaarsrol niet wijzigbaar; laatste eigenaar niet te verwijderen; jezelf niet uitschakelen | `Authorizer`, `UserService`, `RoleService` |
| Tenant-isolatie | Elke query filtert op `organization_id` uit de sessie/het toestel; samengestelde FK's in de database; objecten van een andere organisatie geven 404 | repositories, migraties |
| Audit | Alle aanmeldingen (ook mislukte), blokkeringen, gebruikers-, rol- en toestelwijzigingen; details gesanitized (nooit wachtwoorden, PIN's, tokens of e-mail) | `AuditLogger` |
| Eerste eigenaar | Eenmalige setup-pagina `/setup`, alleen beschikbaar als `SETUP_TOKEN` (min. 32 tekens) in `.env` staat **én** er nog geen organisatie bestaat; token vergeleken met `hash_equals`, 5 foute pogingen per IP → 1 uur blokkade; DB-lock tegen gelijktijdige installaties; daarna definitief 404. Formulier weigert te versturen zonder HTTPS. Alternatief: lokaal script → SQL met alleen een hash | `SetupService`, `scripts/bootstrap-organization.php` |
| Wachtwoordherstel | Lokaal script genereert SQL met alleen een hash, uit te voeren in phpMyAdmin | `scripts/reset-password.php` |
| Catalogus (Sprint 2) | `catalog.manage` (eigenaar, manager) voor producten/prijzen; `catalog.availability` (ook bar en keuken) voor uitverkocht, vanaf de kassa alleen met aangemelde medewerker (PIN); prijswijzigingen in de audit-log met oud/nieuw bedrag; CSV-import alles-of-niets, max. 1 MB/2000 regels | `CatalogService`, `CsvImporter` |
| Tweestapsverificatie (Sprint 3) | TOTP (RFC 6238) verplicht voor iedereen met back-office-toegang; geheim versleuteld met libsodium (sleutel via HKDF uit `APP_KEY`); elke code één keer bruikbaar; 10 eenmalige herstelcodes (HMAC-hash); half aangemelde sessie max. 5 min en zonder rechten; sessies van vóór MFA vervallen; 5 foute codes → 15 min blokkade; reset door eigenaar of offline-script; kassa-PIN valt er bewust niet onder (toestel + PIN = 2 factoren) | `MfaService`, `Totp`, `SecretBox`, `BackofficeAuth` |
| Bestellingen (Sprint 3) | Verstuurde regels nooit gewijzigd of verwijderd, alleen geannuleerd met reden, wie en goedkeurder (audit + gebeurtenis); annuleren zonder `orders.void` vraagt de PIN van een manager (rate limited); idempotente verzendingen; tenant- en vestigingscontrole op elk toestelverzoek | `OrderService` |
| Afrekenen (Sprint 4) | Tickets, ticketregels, btw en betalingen worden nooit gewijzigd of verwijderd; correcties alleen via creditticket met verwijzing, reden en `payments.refund` (of manager-PIN); korting met reden en `orders.discount` (of manager-PIN); idempotent op `ticket_uuid`; nummering zonder gaten in dezelfde transactie; afrekenen na een Z-rapport geweigerd | `CheckoutService` |
| Financieel journaal (Sprint 4) | Elke ticket-, lade- en Z-gebeurtenis krijgt een volgnummer per vestiging en `SHA-256(vorige hash, vestiging, nr, type, inhoud)`; de kop van de keten wordt per vestiging vergrendeld (geen vork bij gelijktijdig afrekenen); de controle herberekent de keten én vergelijkt tickets en Z-rapporten met het journaal, zodat ook een wijziging rechtstreeks in phpMyAdmin opvalt. Beperking: wie databasetoegang heeft, kan de hele keten herberekenen; bewaar daarom de CSV van elk Z-rapport ook buiten de server | `FiscalJournal`, `JournalCheck` |
| Kassalade (Sprint 4) | Eén open lade per toestel (database-sleutel); bewegingen append-only met reden; opname groter dan de inhoud geweigerd; sluiten met telling en verschil in audit en journaal | `CashService` |
| Printen (Sprint 5) | De print-bridge is een gekoppeld toestel (type `print_bridge`, cookie-token zoals een tablet) en ziet alleen jobs van haar eigen printers; bevestigen kan alleen voor een job die zij geclaimd heeft; printeradressen beperkt tot lokale netwerken (geen sturen naar internet); `printers.manage` voor beheer; herdruk in de audit-log; `print-bridge.json` (toestelsleutel) staat alleen op de pc en in `.gitignore`. Printen mag afrekenen nooit doen mislukken (fout wordt gelogd) | `PrintingController`, `PrintService` |
| GDPR | Anonimiseren i.p.v. verwijderen (naam, e-mail, hashes gewist; id blijft voor historiek) | `UserService::anonymize()` |

Nog open (volgende sprints): wachtwoordherstel per e-mail (B8; `mail()` is aanwezig op het
pakket, aankomst nog te testen), rotatie van apparaattokens.

## Kassa als app en instellingen per toestel (Sprint UI)

- Het webmanifest en de iconen zijn statische bestanden. Er is **geen service worker**: niets
  van bestellingen, prijzen of tickets wordt in een cache op het toestel bewaard.
- `localStorage` bevat alleen weergave-instellingen (thema, lettergrootte, wachttijdgrenzen van
  het keukenscherm). Geen namen, PIN's, sessies of toestelsleutels.
- De Content-Security-Policy blijft ongewijzigd (`script-src 'self'`, `style-src 'self'`):
  productkleuren worden via JavaScript (CSSOM) gezet, niet via `style="…"`.
- **iPhone/iPad**: een app op het beginscherm heeft normaal een eigen opslag, los van Safari.
  Vraagt de app om te koppelen, koppel ze dan met een nieuwe code en trek de oude koppeling (in
  Safari) in via Beheer → Toestellen.

## Betaalterminal (Sprint 7)

- **Geen kaartgegevens** in HorecaPOS: de kaart wordt alleen op de SumUp Solo gelezen. HorecaPOS
  ziet alleen bedrag, status en de transactiecode van SumUp.
- De **API-sleutel en affiliate key** van SumUp staan versleuteld in de database (`SecretBox`,
  sleutel afgeleid van `APP_KEY`, apart doel per geheim). Beheer kan ze niet teruglezen, alleen
  vervangen. Ze staan niet in logs of de audit-log.
- **Webhook**: het adres bevat een willekeurig geheim van 256 bit; in de database staat de hash
  om op te zoeken en een versleutelde kopie om het adres mee te sturen. De inhoud van een
  webhook wordt **niet vertrouwd**: de server vraagt de status altijd zelf op bij SumUp. Rate
  limit per IP.
- Een terminalbetaling hangt **in dezelfde transactie** als het ticket aan dat ticket; de unieke
  sleutel op `POS_ticket_payments.terminal_payment_id` en een voorwaardelijke update verhinderen
  dubbel gebruik.
- Uitgaande verzoeken alleen naar `https://api.sumup.com` (of `SUMUP_BASE_URL`, dat buiten
  local/testing https moet zijn), met korte time-outs (8 s).
- Rechten: terminal-betaling met `payments.take`; aanbieder, terminals en "betaald zonder ticket"
  met `terminals.manage` (eigenaar, manager), per vestiging gecontroleerd.

## Rapporten, archief en activiteit (Sprint 8)

- Rapporten, exports, archief en activiteit vereisen `reports.view` voor die vestiging; voorraad
  wijzigen vereist `stock.manage`. Elke query filtert op organisatie en vestiging.
- CSV-cellen die met `=`, `+`, `-`, `@`, tab of CR beginnen, krijgen een `'` ervoor (geen
  formule-injectie in Excel).
- Archiefdownloads komen in de audit-log (`archive.downloaded`, met de periode).
- Het archief bevat geen wachtwoorden, PIN-hashes, sleutels of geheimen van de betaalterminal,
  alleen kassagegevens en namen van medewerkers.
- De periode is begrensd (400 dagen voor rapporten, één maand of jaar voor het archief) om de
  4 PHP-processen van de hosting niet te blokkeren.

## Live-sprint

- Het btw-regime en de naam op het ticket wijzigen vereist `organization.manage` (eigenaar), met
  audit (oud → nieuw).
- De startcontrole leest alleen. Ze toont aantallen, namen van personeel, toestellen en printers en
  "ja/nee" voor https, maar geen hashes, sleutels, paden of serverinstellingen (getest).
- De nulstelling is **geen knop in de app**: alleen een script dat de uitbater zelf in phpMyAdmin
  uitvoert, met drie beveiligingen en één transactie. Het verandert niets aan de audit-log en voegt
  er `trial.reset` aan toe.

## Vereniging (Sprint 9)

- Evenementen, kascategorieën, vakjeswaarde en ledenprijzen wijzigen: `club.manage` (eigenaar,
  manager) per vestiging. Rapport, kasboek en aanwezigheden bekijken: ook `reports.view`. Alles
  met audit.
- **Drankkaart**: de server berekent zelf welke regels met vakjes betaald kunnen worden en weigert
  elk ander bedrag; een drankkaart kan niet met vakjes betaald worden.
- **Vrijwilligers**: snel toevoegen op de kassa vereist `users.manage` van de aangemelde
  medewerker; de PIN volgt dezelfde regels als altijd. De rol is altijd *Bediening*. Na de
  einddatum telt de gebruiker overal als niet actief: PIN, wachtwoord en lopende sessies worden
  geweigerd. Niemand kan een einddatum op het eigen account zetten.

## HorecaPOS als dienst (Sprint 10)

- **Abonnement**: de status wordt berekend uit datums (geen cron nodig). Na proef/betaling +
  14 dagen respijt weigeren de middlewares elke wijziging met HTTP 402; lezen, exporteren, het
  archief, aanmelden en het abonnement in orde brengen blijven mogelijk. De Mollie-webhook
  vertrouwt de inhoud niet: de server vraagt de betaling zelf op; dubbele meldingen tellen één keer.
- **E-maillinks** (wachtwoord vergeten, aanmelding bevestigen): 256 bits, alleen de SHA-256-hash
  bewaard, eenmalig, 1 uur resp. 24 uur geldig, beperkt per IP en per e-mailadres. Het antwoord
  verraadt nooit of een account bestaat. Aanmeldgegevens in de link staan versleuteld; verstuurde
  e-mails bewaren geen tekst.
- **Zelf aanmelden** staat uit (`SIGNUP_ENABLED=false`) tot de marktintroductie.
- **Platformbeheer**: aparte accounts (`scripts/platform-user.php` maakt SQL, geen standaard-
  wachtwoord), verplichte tweestapsverificatie, eigen sessiesleutel, afmelden na 30 minuten. Geen
  toegang tot kassagegevens; meekijken alleen met toestemming van de eigenaar (24 uur, intrekbaar),
  gelogd bij de organisatie én in het platformlog.
- **Isolatie** tussen organisaties: zie `ARCHITECTURE.md` §10 (test over alle routes).
- **Export** bevat geen geheimen; **nulstellen** vraagt export, naam en wachtwoord; **verwijderen**
  kan alleen na opzegging en bewaartermijn.

## Marktintroductie (Sprint 11)

- **Facturen** zijn onveranderlijk (er is geen code die ze wijzigt, behalve *verstuurd op*);
  correctie alleen met een creditnota via platformbeheer, gelogd. Een eigenaar ziet alleen de
  facturen van de eigen organisatie (isolatietest dekt de nieuwe routes). De CSV-export
  neutraliseert formules (`=`, `+`, `-`, `@`).
- **Startpagina en hulp** laden geen scripts van derden, zetten geen cookies en zijn `noindex`
  tot `SITE_PUBLIC=true`; Beheer, Kassa, Platform en de API blijven altijd `noindex`
  (`robots.txt` laat alleen de publieke pagina's toe).
- **Onderhoudsmodus** (`MAINTENANCE_MODE=true`): elke aanvraag 503, behalve `/api/health`; de
  veiligheidsheaders blijven.
- **Lancering**: de controlelijst zet niets aan; zelf aanmelden en vindbaarheid blijven
  schakelaars in `.env`.

## Eerste platformbeheerder via de browser (Sprint 12b)

`/platform/setup` volgt dezelfde regels als `/setup` (Sprint 1):
- alleen beschikbaar met `PLATFORM_SETUP_TOKEN` (min. 32 tekens) in `.env`, door de uitbater zelf
  gezet, en alleen zolang er geen platformbeheerder bestaat. Daarna antwoordt de pagina 404, ook
  met het token nog in `.env`;
- het token wordt vergeleken met `hash_equals`;
- foute tokens: 5 per 15 minuten per IP-adres, daarna 1 uur blokkade; elke poging staat in het
  platformlog;
- een databaseslot voorkomt dat twee gelijktijdige pogingen allebei slagen;
- geen standaardwachtwoord; wachtwoord minstens 12 tekens; de tweestapsverificatie wordt bij de
  eerste aanmelding verplicht ingesteld; de pagina werkt alleen via https (of lokaal).

## Leden (Sprint 12)

- Zo weinig mogelijk gegevens; geen adres of rijksregisternummer. Op de kassa alleen "Voornaam
  N." en het lidnummer; op het ticket alleen het lidnummer. Geen rapport met verbruik per lid.
- **Lidkaart**: 128 bits willekeurige code; in de database als SHA-256 (opzoeken) en versleuteld
  met de app-sleutel (opnieuw afdrukken). Een nieuwe kaart maakt de oude ongeldig. Lidkaarten
  maken gaat via POST (geen bijwerking bij een GET).
- **Saldo** is geld van het lid: nooit onder nul (voorwaardelijke update in de database, ook bij
  twee kassa's tegelijk), elke wijziging in een logboek, correcties alleen in Beheer met reden,
  anonimiseren geweigerd zolang er saldo is.
- **Bewaartermijn**: 2 jaar na het einde van het lidmaatschap automatisch geanonimiseerd.
- Camera: `Permissions-Policy: camera=(self)` (alleen de eigen site, voor het scannen).

## Beheer opruimen (Sprint 13)

- Functies aan/uit: alleen met `organization.manage` (eigenaar), in de audit-log. Een uitgezette
  functie wordt **op de server** geweigerd (409), niet alleen verborgen in het scherm.
- Verwijderen van personeel: niet jezelf, niet de laatste eigenaar; verbergen schakelt de
  gebruiker uit en verhoogt `session_version` (alle sessies ongeldig). Een verborgen toestel wordt
  eerst ingetrokken. Terughalen zet personeel terug als **uitgeschakeld**.
- Echt wissen alleen zonder geschiedenis, in een transactie; botst het toch op een foreign key,
  dan wordt verborgen. Audit-log, tickets en rapporten blijven altijd intact.

## Bestellen via QR (Sprint 14)

- De gast heeft geen account en krijgt **geen sessie of cookie**. De QR-code is een willekeurige
  code van 128 bits; in de database staat alleen de SHA-256 (opzoeken) en een versleutelde kopie
  (opnieuw afdrukken). Een nieuwe code maakt de oude ongeldig.
- Raden: na 20 onbekende codes per IP-adres 15 minuten geblokkeerd. Misbruik: max. 20 stuks per
  bestelling, een maximumbedrag, één bestelling per 30 s per tafel, 10 per uur per IP-adres, een
  honeypot-veld.
- Niets gaat zonder bevestiging naar de keuken, tenzij de vestiging dat uitzet; ook dan alleen
  via een aangemelde kassa. Standaard alleen zolang er een kassa open is.
- De gast ziet alleen de status van de eigen bestelling (willekeurige id van 128 bits, gebonden aan
  de tafel) en de open rekening van zijn tafel.
- Bewaard: geen persoonsgegevens; ingekort IP-adres en opmerkingen 30 dagen; namen van rekeningen
  30 dagen na afrekenen. `Referrer-Policy: no-referrer` en `noindex` op de bestelpagina.
- APP_URL moet met `https://` beginnen, anders staat er een onveilige link in de QR-code.
- Sprint 15, QR-punten zonder tafel: zelfde geheime code (voorvoegsel P), grens per IP-adres per
  punt (veel gasten delen één code), voornaam verplicht en na 30 dagen gewist; een punt bij een
  evenement werkt alleen zolang dat evenement actief is.

## Startpagina en demo (Sprint 15)

- De startpagina laadt alleen eigen bestanden (CSP ongewijzigd); het lettertype staat op de eigen
  server, dus geen IP-adressen naar Google.
- De demovereniging heeft **geen gebruikers** (niemand kan aanmelden), geen kassa en geen echte
  bestellingen. Ze is gratis, staat los van andere verenigingen en wordt dagelijks gewist. Een
  demo-QR-code geeft alleen toegang tot het menu van de demotafel; de grenzen tegen misbruik
  gelden (per IP-adres).
- Een getuigenis komt alleen uit `.env` (de uitbater vult ze zelf in, met toestemming).

## Verlopen sessie in het scherm

- De server weigert na 30 minuten zonder activiteit of na 12 uur (ongewijzigd). Het scherm volgt
  dat nu ook: bij een 401 `unauthenticated` of als de tijd om is, meldt Beheer (en
  platformbeheer) zich af op de server en laadt de pagina opnieuw, zodat er geen menu's of oude
  gegevens meer zichtbaar zijn. De tijden komen van de server (relatief, los van de klok van het
  toestel); het scherm meldt een minuut vroeger af.

## Meerdere vestigingen (Sprint 17)

- Vestigingen beheren kan alleen de eigenaar (`organization.manage`).
- Een **gesloten** vestiging is alleen nog te lezen: rapporten, journaal en audit-log. Toestellen
  worden bij het sluiten ingetrokken; kassa, toestellen, zaalplan, printers en QR zijn er niet meer
  te gebruiken of te wijzigen. Nieuwe rollen in een gesloten vestiging: geweigerd.
- Een prijsverhoging gebeurt nooit stilzwijgend: de server weigert een nieuwe of heropende
  vestiging zonder bevestiging van het juiste nieuwe maandbedrag. Elke prijswijziging staat in de
  audit-log (`billing.price_changed`, oud en nieuw bedrag) en komt per e-mail bij de eigenaar.
- De isolatietest dekt de nieuwe routes (`/api/v1/organization/locations/{id}/…`).

## Verharding na de audit (Sprint 18)

Zie `docs/audit/2026-12-beveiliging.md` (B1–B9).
- **B1 Grootte van aanvragen**: `LimitRequestBody` 12 MB in `public/.htaccess`; in PHP een 413
  boven 12 MB of boven `post_max_size` (wat lager is), zonder de inhoud te lezen.
- **B2 QR-bestellen**: hoogstens 10 per uur per tafel en IP-adres, 60 per uur per IP-adres.
- **B3 PIN**:
  - blokkade na 5 foute PIN's, oplopend 5 min → 30 min → 4 uur (blokkades in 24 uur sinds de
    laatste opheffing, uit de audit-log);
  - vanaf de 3e blokkade een e-mail aan de eigenaar(s);
  - opheffen in Beheer (`POST /api/v1/users/{id}/pin-unlock`, recht `users.manage`), voor alle
    toestellen, in de audit-log (`auth.pin.unlocked`);
  - eigenaars en managers: PIN van precies 6 cijfers. Een oudere, kortere PIN geeft
    `409 pin_change_required` en moet bij die aanmelding vervangen worden (`new_pin`).
- **B4 Aanmelden in Beheer**: blokkade per e-mailadres + IP-adres (5 per 15 min), plus 50 per
  uur per e-mailadres (1 uur blokkade), plus de bestaande limiet per IP-adres. Een aanvaller kan
  de eigenaar dus niet buitensluiten vanaf een ander adres.
- **B5 CSV**: alle exports via `Csv::build` (formules geneutraliseerd, BOM voor Excel).
- **B6 Statische bestanden**: ook CSP en HSTS.
- **B9 Dagmelding**: taak `security.digest` (dagelijks): blokkades per vereniging naar de
  eigenaar(s), één samenvatting naar platformbeheer; geen IP-adressen, PIN's of wachtwoorden in de
  e-mail. Tabblad Start toont het aantal van de laatste 7 dagen.
- **Wachtwoorden**: `PasswordPolicy` weigert de ± 10 000 meest gebruikte wachtwoorden (ook met
  cijfers of tekens ervoor of erna, herhaalde tekens, alleen cijfers), overal waar een wachtwoord
  gekozen wordt (aanmelden, setup, wachtwoord vergeten, platform, personeel, scripts).
- Status 419 (verlopen CSRF-token) krijgt een volledige statusregel: Apache maakte er anders 500
  van.

## Docker-installatie

- **Geen gepubliceerde poorten.** Alleen de reverse proxy (Nginx Proxy Manager) bereikt de app,
  via het Docker-netwerk van NPM. De database is alleen bereikbaar in het interne netwerk.
- **`APP_TRUSTED_PROXIES`**:
  - met een lijst worden `X-Forwarded-For` en `X-Forwarded-Proto` alleen aanvaard als
    `REMOTE_ADDR` in die lijst staat;
  - het client-IP is het eerste adres van rechts in de keten dat geen proxy is. Wat de client
    zelf vooraan zet, telt dus niet;
  - ongeldige ingangen vertrouwen niets;
  - zonder lijst blijft het oude gedrag (`APP_TRUST_PROXY`), voor one.com.
- **Geheimen**:
  - `docker/init-env.sh` maakt ze met `openssl rand` op de server, schrijft `.env` met rechten
    600 en toont ze niet;
  - ze komen niet in het image (`.dockerignore`) en niet in Git;
  - de app krijgt ze als omgevingsvariabelen. Wie de groep `docker` heeft, kan ze lezen.
- **Als gewone gebruiker.** Apache draait als `www-data`; alleen `storage/` is schrijfbaar.
  Opcache controleert geen bestanden (code verandert alleen bij een nieuwe build).
- **Back-ups**:
  - dumps in `./backups` (map 700, bestanden 640);
  - het databasewachtwoord gaat via `MYSQL_PWD`, niet op de opdrachtregel;
  - externe kopie versleutelen met rclone crypt (aangeraden in `docs/DOCKER.md`).
- **Testomgeving**:
  - oranje rand, zodat niemand er per vergissing verkoopt;
  - `MAIL_ALLOWLIST`: in staging altijd, lege lijst = geen mail;
  - de kopie van productie wist en deactiveert de sleutels van betaalaanbieders en gebruikt een
    eigen `APP_KEY`. Versleutelde geheimen van productie zijn daar dus onleesbaar.
- **Healthcheck** in de container: `/api/health` (alleen ok/degraded).

## Waarborgen en jaaroverzicht (Sprint 23 en 24)

- Teruggave van leeggoed:
  - recht `payments.take`;
  - cash alleen als er een lade open is en genoeg cash in zit;
  - vakjes alleen voor een lid met een digitale drankkaart;
  - een tweede poging met dezelfde `uuid` boekt niets opnieuw.
- Afboeken van waarborgen: recht `club.manage`. Leeggoed bij leveranciers: recht `stock.manage`.
  Alles per organisatie (samengestelde sleutels, test in `TenantIsolationTest`).
- Jaaroverzicht:
  - lezen en exporteren: `reports.view`, met audit `report.annual.export`;
  - boekjaar wijzigen: `organization.manage`;
  - rubrieken wijzigen: `club.manage`, met audit `report.annual.settings`;
  - alleen eigen vestigingen;
  - CSV-cellen worden beschermd tegen formules (zoals de andere CSV-exports); in de xlsx staat
    tekst als *inline string*, nooit als formule.

## Wisselen met PIN zonder internet (Sprint 21B)

- Keuze van de uitbater (1b), met het risico erbij: wie het toestel in handen heeft én de opslag
  van de browser kan uitlezen, kan een PIN van 4 cijfers offline raden (10 000 mogelijkheden; met
  PBKDF2 met 100 000 rondes: gemeten 25 ms per poging in Chromium, dus alle PIN's van 4 cijfers
  in ongeveer 4 minuten op één pc-kern). Die persoon heeft dan wel al het toestel,
  en kan daarmee alleen offline verkopen op naam van die medewerker boeken, die pas binnenkomen als
  iemand zich **met internet** aanmeldt.
- Beperkingen: alleen bediening/vrijwilligers (niet eigenaar of manager), alleen op het toestel
  waar ze de laatste 24 uur online aanmeldden, nooit na de einddatum van een vrijwilliger; 5 foute
  pogingen offline = geblokkeerd tot er internet is.
- Op het toestel: zout, afgeleide (PBKDF2-SHA-256), naam, rechten, geldig-tot en het kenmerk.
  Nooit de PIN. Het kenmerk (`offline_tag`) is een HMAC met een afgeleide van `APP_KEY` over
  toestel-id, gebruiker, PIN-hash, sessieversie en einddatum (16 hex-tekens): het verraadt niets
  over de PIN, verschilt per toestel en verandert bij een nieuwe PIN, een nieuwe sessieversie of
  een andere einddatum. Bij elke verbinding wist de kassa gegevens met een ander of ontbrekend
  kenmerk: ook wie gedeactiveerd is, het kassarecht verloor of manager werd (geen kenmerk meer).
  Andere rechtenwijzigingen gelden offline pas na de volgende aanmelding met internet (hoogstens
  24 uur); de server markeert bij het doorsturen wat iemand niet (meer) mocht.
- De lijst met naam-tegels stuurt geen PIN-hash of andere interne velden (test).
- Na een wissel zonder internet weet de server dat niet: zodra het internet terug is, vergrendelt
  de kassa eerst op de server en vraagt opnieuw aan te melden. Tot dan gaan schrijfacties niet naar
  de server (ze komen in de wachtrij met de juiste naam, of geven "meld je opnieuw aan").
- Audit: `auth.pin.offline` (wie, hoeveel handelingen); `permission`-markering als een eigenaar of
  manager toch offline aanmeldde.
- `X-Offline-Pending` is alleen een getal (en een tijdstip) van een gekoppeld toestel; ongeldige
  waarden worden genegeerd. Het beïnvloedt alleen de waarschuwing bij de dagafsluiting.

## Kassa zonder internet (Sprint 21A)

- **Doorsturen vraagt een aangemelde medewerker**: `POST /api/v1/pos/offline` zit achter
  sessie, CSRF, toestel en personeel (PIN), alleen voor kassatoestellen. Een toestelcookie
  zonder PIN kan niets boeken. Een ontkoppeld toestel kan niet meer doorsturen: de verkopen
  blijven op het toestel staan (zichtbaar als "te versturen").
- Elke handeling vermeldt wie ze deed; de server controleert dat die medewerker bestaat in deze
  organisatie (anders "niet geboekt") en markeert inactieve medewerkers en ontbrekende rechten.
  Prijzen en totalen worden door de server opnieuw berekend; een ander bedrag wordt gemarkeerd,
  nooit stil overgenomen. Tijdstippen in de toekomst (> 5 min) of ongeldig: markering `clock`.
- Hoogstens 50 handelingen per aanvraag; elke handeling is idempotent (`batch_uuid`,
  `ticket_uuid`, regel-`uuid`).
- **Op het toestel**: catalogus, zaalplan, open bestellingen en de wachtrij staan in IndexedDB
  (`horecapos-offline`) van die browser. Geen wachtwoorden, PIN's of sleutels. Wie het toestel
  in handen heeft, ziet de open bestellingen; dat was online al zo.
- **Service worker** `/kassa-sw` wordt via PHP geserveerd (met de gewone CSP en `no-cache`), en
  bewaart alleen `/kassa` en `/assets/` (geen API-antwoorden).
- Zolang de kassa offline is, vergrendelt ze niet automatisch, tenzij de medewerker offline terug
  kan aanmelden (Sprint 21B).
- **Nagekeken** zetten vraagt het recht Dagafsluiting en komt in de audit-log
  (`offline.resolved`); een geweigerde handeling geeft `offline.rejected`.

## Back-ups, bewaking en handleiding (Sprint 20)

- **Back-upbestanden** bevatten de hele database: wachtwoord-hashes, versleutelde
  tweestapsgeheimen en betaalsleutels (zonder `APP_KEY` onleesbaar), persoonsgegevens en de
  kassageschiedenis.
  - Opslag in `storage/backups/` (buiten `public/`, plus `.htaccess` "Require all denied").
  - Downloaden alleen als platformbeheerder (aangemeld met tweestapsverificatie); de id moet
    bestaan en de bestandsnaam wordt opnieuw gecontroleerd (`horecapos-backup-JJJJMMDD-UUMMSS-xxxxxx.sql.gz`,
    6 hexadecimale tekens, binnen de map; alleen status `done` en niet opgeruimd); elke download staat in het platform-auditlog. Starten en stappen met
    CSRF-token.
  - `.env` zit er bewust niet in: bewaar `APP_KEY` apart.
  - Bewaartermijn: 7 + 4 weken; oudere bestanden worden gewist.
- **Bewaking**: `POS_error_events` bewaart geen foutboodschap, invoer, e-mailadres of
  gebruikers-id; de route wordt genormaliseerd (getallen, lange codes, querystring weg). De
  e-mail bevat alleen soort, plaats en referentie. Details staan alleen in `storage/logs`.
- **Afbeeldingen in de hulp**: alleen een volledige regel `![tekst](img/naam.jpg|png|webp)` met
  een naam uit kleine letters, cijfers en streepjes; geen `..`, `/`, schema of externe adressen;
  alt-tekst ge-escaped. Alleen in hulpartikels, niet in de juridische teksten. De CSP blijft
  ongewijzigd (`img-src 'self'`).
- `tools/handleiding/schermafdrukken.js` maakt gegevens aan en weigert te starten op een
  installatie met een catalogus of ingestelde tweestapsverificatie; wachtwoorden alleen via
  omgevingsvariabelen. Nooit tegen productie gebruiken.

## Beheer v2 en dagtabel (Sprint 19)

- Geen nieuwe aanvalsoppervlakte buiten `GET /api/v1/analytics/dashboard`: aangemeld, recht
  `reports.view` voor die vestiging (anders 403), alleen eigen organisatie (test met een vestiging
  van een andere organisatie).
- De zijbalk is CSP-veilig: iconen als inline SVG-sprite (`<use href="#…">`), balkhoogtes als
  klassen (`h0`…`h100`), geen `style=`, inline scripts of `on…`-attributen (test
  `Sprint19Test`). De CSP is niet versoepeld.
- Initialen van personeel komen via `data-initials` en CSS `attr()`: geen HTML uit gegevens.
- De dagtabel bevat dezelfde gegevens als de tickets (geen persoonsgegevens) en zit in de export,
  het verwijderen en de nulstelling per organisatie.

## Hardware en printen zonder pc (Sprint 16)

- **Printen zonder pc**: de printer gebruikt een adres met een geheime sleutel van 192 bits; in de
  databank staat alleen de SHA-256. Onbekende sleutels tellen als foute poging per IP-adres (20 per
  10 minuten, daarna 15 minuten geblokkeerd). Een printer kan alleen zijn eigen bonnen bevestigen.
  Het antwoord van de printer (XML) wordt gelezen zonder netwerktoegang en zonder externe
  entiteiten; groter dan 100 kB wordt genegeerd. Nieuwe sleutel = oude meteen ongeldig.
- **Aanvragen via de website**: geen account, geen cookies; verborgen veld tegen robots; 5 per uur
  per IP-adres; alleen een ingekort IP-adres bewaard; na een jaar gewist.
- **Partnerlinks**: alleen `https://`-links (geen `javascript:`), getoond met
  `rel="sponsored noopener"` en een uitleg voor de bezoeker.
- **Foto's**: alleen JPEG, PNG of WebP tot 500 kB, gecontroleerd op de inhoud (niet de naam);
  geserveerd met `nosniff` en een eigen strikte CSP. SVG wordt geweigerd.
- **Betalingen**: zoals het abonnement: de webhook wordt niet vertrouwd, de status wordt bij Mollie
  opgevraagd; twee keer dezelfde melding = één factuur. Kopen en huren kan alleen de eigenaar.
- **Huurprinters**: worden bij het afsluiten uitgeschakeld en hun sleutel gewist.
- **Raspberry Pi** (`scripts/pi-setup.sh`): eigen gebruiker zonder aanmelden, alleen de eigen map
  schrijfbaar (systemd `ProtectSystem=strict`), geen wachtwoorden in het script.

## Checklist productie

- [ ] HTTPS actief op `pos.omewiet.be` en HTTP → HTTPS-redirect ingeschakeld in het controlepaneel.
- [ ] PHP herkent HTTPS: response op `https://pos.omewiet.be/` bevat `Strict-Transport-Security`
      (zo niet: zie `DEPLOYMENT.md`, installatie stap 9, vóór `APP_TRUST_PROXY` aan te zetten).
- [ ] Indien het project binnen de webroot van omewiet.be staat: de blokkades ook testen via
      `https://omewiet.be/<projectmap>/.env`, `/config/app.php`, enz.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`.
- [ ] `.env` niet bereikbaar: `https://<domein>/.env` geeft 403/404.
- [ ] `APP_KEY` ingesteld en een kopie veilig bewaard buiten de server.
- [ ] Na de installatie: regel `SETUP_TOKEN` verwijderd uit `.env`; `/setup` geeft 404.
- [ ] Tijdelijk controlebestand (`controle-tijdelijk-….php`) verwijderd.
- [ ] `storage/sessions/` niet bereikbaar via HTTP (403/404).
- [ ] `https://<domein>/config/app.php`, `/storage/logs/`, `/vendor/autoload.php`, `/composer.json` geven 403/404.
- [ ] Databasegebruiker heeft alleen rechten op de eigen database.
- [ ] phpMyAdmin-toegang beschermd met sterk wachtwoord (one.com-account met 2FA).
- [ ] Bestandsrechten: mappen 755, bestanden 644, `.env` 600 (indien instelbaar).
- [ ] Back-ups getest (terugzetten op testdatabase).

## Kwetsbaarheden melden

Meld beveiligingsproblemen niet via publieke issues maar rechtstreeks aan de projecteigenaar.
