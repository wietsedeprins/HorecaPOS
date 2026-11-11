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

## Gepland: authenticatie en autorisatie (Sprint 1)

- **Beheerders**: e-mail + sterk wachtwoord (min. 12 tekens, check tegen gelekte wachtwoorden
  waar mogelijk), optioneel TOTP-2FA; verplicht voor eigenaars.
- **Personeel op de kassa**: persoonlijke PIN (4–6 cijfers) op een **geregistreerd toestel**.
  PIN alleen geldig in combinatie met een apparaattoken; rate limiting en tijdelijke lockout.
- **Apparaten** (kassa, tablet, KDS): koppeling via eenmalige code door een beheerder;
  apparaat krijgt een intrekbaar token (opgeslagen als hash).
- **Eerste beheerdersaccount**: aangemaakt via een CLI-commando (`scripts/create-admin.php`)
  dat het wachtwoord interactief vraagt, of via een eenmalige setup-token uit `.env` die na
  gebruik vervalt. **Nooit** via een publieke installatiepagina.
- **Autorisatie**: rollen (eigenaar, manager, kelner, bar, keuken) → permissies
  (bv. `orders.void`, `reports.view`). Gecontroleerd in middleware én in de use case.
  Gevoelige acties (annuleren na versturen, korting > x %, lade openen zonder verkoop)
  vereisen managerrechten en komen in de audit-log.
- **Tenant-isolatie**: elke query filtert op `organization_id` uit de sessie/het token, nooit
  uit client-invoer.
- **Rate limiting**: in de database (geen Redis beschikbaar), op login en PIN. Ook nodig om
  de 4 gelijktijdige PHP-processen te beschermen tegen misbruik (brute force bezet capaciteit).
- **Sessies**: `session.save_path` naar `storage/sessions` (buiten webroot) of database-sessies,
  te beslissen na verificatie van one.com.

## Checklist productie

- [ ] HTTPS actief op `pos.omewiet.be` en HTTP → HTTPS-redirect ingeschakeld in het controlepaneel.
- [ ] PHP herkent HTTPS: response op `https://pos.omewiet.be/` bevat `Strict-Transport-Security`
      (zo niet: zie `DEPLOYMENT.md`, installatie stap 9, vóór `APP_TRUST_PROXY` aan te zetten).
- [ ] Indien het project binnen de webroot van omewiet.be staat: de blokkades ook testen via
      `https://omewiet.be/<projectmap>/.env`, `/config/app.php`, enz.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`.
- [ ] `.env` niet bereikbaar: `https://<domein>/.env` geeft 403/404.
- [ ] `https://<domein>/config/app.php`, `/storage/logs/`, `/vendor/autoload.php`, `/composer.json` geven 403/404.
- [ ] Databasegebruiker heeft alleen rechten op de eigen database.
- [ ] phpMyAdmin-toegang beschermd met sterk wachtwoord (one.com-account met 2FA).
- [ ] Bestandsrechten: mappen 755, bestanden 644, `.env` 600 (indien instelbaar).
- [ ] Back-ups getest (terugzetten op testdatabase).

## Kwetsbaarheden melden

Meld beveiligingsproblemen niet via publieke issues maar rechtstreeks aan de projecteigenaar.
