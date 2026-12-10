# Back-up en terugzetten (Sprint 20)

## Wat HorecaPOS zelf doet

- **Automatisch**, zonder cron: de achtergrondtaak `backup` (die meeloopt na gewone aanvragen,
  of via `scripts/cron.php` als je toch een cron hebt) maakt een back-up van **alle tabellen
  `POS_…`** van de database:
  - 's nachts tussen 2 en 7 uur (Brussel), als de vorige minstens 20 uur oud is;
  - na een Z-rapport (de dag is af, het is rustig), als de vorige minstens 12 uur oud is;
  - in elk geval als de laatste geslaagde back-up ouder is dan 30 uur.

  Mislukt hij, dan wacht HorecaPOS een uur voor het opnieuw probeert. De bewaking stuurt dan een
  e-mail (hoogstens één per dag).
- **In stappen** van ongeveer één seconde: elke stap schrijft een stuk bij in het bestand. Zo duurt
  geen enkele aanvraag lang, ook niet op gedeelde hosting. Een databaseslot (`GET_LOCK`) zorgt
  ervoor dat er nooit twee stappen tegelijk lopen. Krijgt een back-up meer dan een uur geen
  stap meer, dan wordt hij als mislukt gemarkeerd en is zijn bestand weg.
- **Formaat**: één `.sql.gz`-bestand (`horecapos-backup-JJJJMMDD-UUMMSS-xxxxxx.sql.gz`) met per
  tabel `DROP TABLE IF EXISTS`, `CREATE TABLE` en `INSERT`'s. Binaire kolommen staan er als
  `0x…`. Het bestand bestaat uit meerdere gzip-delen na elkaar. Dat is gewone, geldige gzip:
  `gunzip`, 7-Zip en phpMyAdmin lezen het volledig.
- **Bewaard**: de laatste 7, en daarnaast de nieuwste van elke week tot 4 weken terug. Oudere
  bestanden worden verwijderd. De lijst (`POS_backups`) blijft bestaan met "opgeruimd".
- **Plaats**: `storage/backups/`, met een `.htaccess` "Require all denied". De map staat
  sowieso buiten `public/`.
- **Download**: alleen voor platformbeheerders (met tweestapsverificatie), via
  `/platform` → **Bewaking en back-ups** → *Downloaden*. Elke download staat in het
  platform-auditlog (`platform.backup_downloaded`).
- **Zonder platformbeheerder**: de bestanden staan ook in `storage/backups/` op de server. Je
  kunt ze met Cyberduck naar je computer kopiëren.
- **Met de hand**: dezelfde pagina, knop **Nu back-up maken**. Het scherm zet de stappen na
  elkaar en toont "tabel X van Y".

### Wat er níét in zit

- De tabel `POS_backups` zelf (alleen de structuur).
- Andere tabellen in dezelfde database die niet met `POS_` beginnen.
- Bestanden: `.env`, `storage/logs`, de app zelf. **Bewaar je `.env` (met `APP_KEY`) apart en
  veilig.** Zonder dezelfde `APP_KEY` zijn de versleutelde gegevens (tweestapsgeheimen,
  betaalsleutels) na het terugzetten onleesbaar.

### Geen momentopname tot op de seconde

Omdat de back-up in stappen loopt, kan een ticket dat tijdens de back-up wordt afgerekend in de
ene tabel wel en in een andere tabel niet staan. Daarom start de automatische back-up 's nachts
of na de Z. Wil je een sluitend exemplaar, maak dan een back-up met de hand als de zaak dicht is.

## Download er geregeld een

Een back-up die alleen op dezelfde server staat, helpt niet als die server of het
hostingaccount weg is. Download minstens **één keer per week** een back-up en bewaar die op een
andere plaats (bv. een versleutelde map of USB-stick). Het bestand bevat persoonsgegevens
(leden, personeel) en de hele kassageschiedenis: behandel het vertrouwelijk.

## Terugzetten (phpMyAdmin, one.com)

1. **Zet HorecaPOS in onderhoud**: in `.env` `MAINTENANCE_MODE=true`.
2. **Maak eerst een back-up van de huidige toestand** (phpMyAdmin → *Exporteren*), voor het geval
   je terug wil.
3. phpMyAdmin → je database → *Importeren* → kies het `.sql.gz`-bestand → *Start*.
   Elke tabel in de back-up wordt eerst verwijderd en daarna opnieuw aangemaakt.
   - Is het bestand groter dan de uploadlimiet van phpMyAdmin (bij one.com meestal 50 MB of
     meer), pak het dan uit en splits het, of vraag one.com om de import.
   - Tabellen die na de back-up bijkwamen (een latere update), blijven staan. Zet je een back-up
     van vóór een update terug, verwijder dan eerst **alle** `POS_`-tabellen
     (phpMyAdmin → *Structuur* → alles selecteren → *Verwijderen*) en zet daarna ook de code van
     die versie terug.
4. Controleer met `SELECT COUNT(*) FROM POS_schema_migrations;` dat het aantal migraties klopt
   met de versie van de code.
5. Zet `MAINTENANCE_MODE=false` en meld je aan. Kijk op de Start-pagina van Beheer of de
   laatste tickets er zijn.
6. Ga in `/platform` → **Lancering** en klik **Back-up gecontroleerd** (geldig 90 dagen).

## Getest

- PHPUnit (`tests/Integration/Sprint20Test.php`): back-up in stappen → alles kapot maken →
  terugzetten → elke tabel identiek (aantal rijen + `CHECKSUM TABLE`), met lastige tekst
  (aanhalingstekens, regeleinden, backslashes, emoji) en meer dan 1 000 rijen over meerdere
  stappen; slot tegen gelijktijdige stappen; vastgelopen back-up; wanneer automatisch; opruimen;
  download alleen voor platformbeheer met audit; padcontrole.
- Met de hand op een kopie van het live-schema met een jaar testgegevens, na de update naar
  Sprint 20 (10 december 2026, 781 841 rijen, 85 tabellen):
  - 20 stappen, traagste 0,63 s, samen 5,6 s, piekgeheugen 27 MB, 18,3 MB gzip;
  - terugzetten in een lege database (`gunzip -c … | mysql`, 10 s): schema en gegevens van alle
    84 tabellen identiek (aantal rijen + controlesom per tabel); `POS_backups` leeg, zoals
    bedoeld.
  - Na de update startte de automatische back-up vanzelf en liep hij stukje per stukje mee met
    de aanvragen van de browsertest; `scripts/cron.php` maakte hem af (805 464 rijen, 18,5 MB).
  - Een eerdere meting tijdens het bouwen gaf 21 stappen, traagste 1,1 s, 19,2 MB.
- **Niet getest**: terugzetten via phpMyAdmin bij one.com zelf (uploadlimiet, tijdslimiet van de
  import). Doe dit één keer op een lege testdatabase bij one.com voor je erop rekent.
