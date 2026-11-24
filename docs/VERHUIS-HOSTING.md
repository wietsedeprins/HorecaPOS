# Draaiboek: verhuis naar andere hosting (`app.omewiet.be`)

Doel: HorecaPOS van one.com (`pos.omewiet.be`) naar een server met cron en meer capaciteit
verhuizen, zonder gegevens te verliezen en met zo kort mogelijk een onderbreking voor Café De
Hoek.

- **Wie kiest de hosting:** jij. Zie `docs/datamodel/sprint-10-voorstel.md` § 2 voor de
  vergelijking.
- **Duur:** een avond voorbereiden. De omschakeling zelf duurt 30 tot 60 minuten op een moment
  zonder verkoop (bv. maandagvoormiddag).
- **Niets hiervan gebeurt automatisch.** Elke stap voer je zelf uit.

## 0. Vooraf beslissen

| Vraag | Advies |
|---|---|
| Nieuw adres | `app.omewiet.be` |
| Oud adres | `pos.omewiet.be` blijft daarna doorverwijzen naar het nieuwe adres |
| Moment | Na een Z-rapport, en vóór de eerste dienst van de dag |
| Terugweg | De oude installatie blijft 2 weken onaangeroerd staan (zie § 7) |

## 1. Nieuwe server klaarzetten (dagen vooraf, geen onderbreking)

1. **Software**:
   - PHP 8.3 of nieuwer, met `pdo_mysql`, `mbstring`, `openssl`, `curl` en `sodium`;
   - MariaDB 10.6 of nieuwer, of MySQL 8.
2. **Webserver**: de document root wijst naar de map `public/` (zoals in `DEPLOYMENT.md`).
3. **DNS**: `app.omewiet.be` (A/AAAA-record) naar de nieuwe server. Wacht tot dat overal
   werkt.
4. **HTTPS-certificaat** voor `app.omewiet.be`, bv. Let's Encrypt. Zonder https werken de
   webhooks van Mollie niet.
5. **Lege database** met een eigen gebruiker. Het wachtwoord komt alleen in `.env`.
6. **Release** uploaden: dezelfde versie als op one.com.
7. **`.env` op de nieuwe server**: kopieer het oude `.env` en pas aan:
   - `APP_URL=https://app.omewiet.be`;
   - `DB_*`: de nieuwe database.

   **`APP_KEY` blijft hetzelfde.** Daarmee zijn de sleutels van de betaalterminal en de geheimen
   van de tweestapsverificatie versleuteld; met een andere sleutel werken ze niet meer.
8. **Cron**, elke 10 minuten: `php /pad/naar/horecapos/scripts/cron.php`.
9. **Back-ups**: dagelijks een export van de database, minstens 30 dagen bewaard, op een andere
   plaats dan de server. Probeer één keer een back-up terug te zetten.
10. **Proef met een kopie**: zet een export van de one.com-database in de nieuwe database en
    open `https://app.omewiet.be/api/health`. Je moet `"status":"ok"` zien.
    - Meld je aan in Beheer en bekijk de rapporten. Verkoop **niet**.
    - Wis daarna de database weer.

## 2. Omschakelen (de dag zelf)

1. **Kassa's sluiten**: Z-rapport, alle lades gesloten.
2. **one.com op alleen lezen zetten**, zodat er niets meer bijkomt. Twee manieren:
   - in phpMyAdmin een gebruiker zonder schrijfrechten gebruiken; of eenvoudiger:
   - op de oude server in `.env` `MAINTENANCE_MODE=true` zetten. Elke aanvraag krijgt dan een
     onderhoudsmelding (HTTP 503), behalve `/api/health`.
3. **Export** van de one.com-database (phpMyAdmin → Exporteren → *SQL*).
4. **Import** in de nieuwe database. Controleer:
   ```sql
   SELECT COUNT(*) FROM POS_schema_migrations;
   SELECT COUNT(*) FROM POS_tickets;
   ```
   Beide getallen moeten gelijk zijn aan die op one.com.
5. **Mollie-webhooks**: lopende abonnementen kennen nog het oude adres. Op de nieuwe server:
   ```bash
   php scripts/mollie-webhooks.php
   ```
6. **Betaalterminal**: Beheer → Betaalterminal → **Verbinding testen**. Nieuwe betalingen
   gebruiken vanzelf het nieuwe adres.
7. **Doorverwijzing**: laat `pos.omewiet.be` met een 301-doorverwijzing naar
   `https://app.omewiet.be` wijzen. Dat kan in het one.com-configuratiescherm of met
   `.htaccess` in de document root.

## 3. Toestellen

- **Kassa en keukenscherm**: open `https://app.omewiet.be/kassa` en zet die opnieuw op het
  beginscherm.
  - Een koppeling is gebonden aan het adres (cookie). Koppel elk toestel dus **opnieuw** met
    een nieuwe koppelcode (Beheer → Toestellen).
  - Trek daarna de oude toestellen in.
- **Print-bridge** op de pc: stop de bridge, verwijder `print-bridge.json` en koppel opnieuw
  met het nieuwe adres en een nieuwe koppelcode (`PRINTERS.md`).
- **Beheer**: aanmelden op het nieuwe adres. De tweestapsverificatie blijft geldig, want
  `APP_KEY` is dezelfde.

## 4. Controlelijst na de verhuis

- [ ] `https://app.omewiet.be/api/health` toont `"status":"ok"`.
- [ ] Een proefbestelling en afrekening (cash) lukken, en de bon wordt afgedrukt.
- [ ] Een kaartbetaling via de terminal (of manueel) lukt.
- [ ] Een X-rapport toont de proef, en die proef storneer je met een creditticket.
- [ ] Platformbeheer → *Klaar voor de lancering?*: e-mail (testmail), periodieke taken en
      back-up staan op groen.
- [ ] `https://pos.omewiet.be` verwijst door naar het nieuwe adres.
- [ ] In het Mollie-dashboard staat bij een abonnement de nieuwe webhook.

## 5. Daarna

- **Platformbeheer**: maak op de nieuwe server opnieuw een platformbeheerder aan als dat nodig
  is. Die staat al in de database als je alles exporteerde.
- `.env`: zet `SIGNUP_ENABLED` en `SITE_PUBLIC` **pas** op `true` als de controlelijst in
  platformbeheer volledig groen is.

## 6. Als het misgaat tijdens de omschakeling

Werk verder op papier (het terugvalplan). Lukt de nieuwe server niet binnen het uur:
1. Zet de oude installatie weer open: `MAINTENANCE_MODE=false` en de doorverwijzing weg.
2. Koppel de toestellen opnieuw aan `pos.omewiet.be`.
3. Er is niets verloren, want one.com stond op alleen lezen. Plan een nieuwe poging.

## 7. Opruimen (na 2 weken zonder problemen)

- Maak een laatste export van de one.com-database en bewaar die.
- Verwijder daarna pas de bestanden en de database op one.com. Laat de doorverwijzing staan.
