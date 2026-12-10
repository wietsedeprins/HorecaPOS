# Update Sprint 18 (snelheid en verharding): stappenplan

Duur: ongeveer 10 minuten. Je gegevens blijven behouden.

## Wat er verandert

- **Sneller**:
  - afrekenen, zaalplan en keukenscherm blijven snel, ook na jaren;
  - een jaararchief (ZIP) lukt weer;
  - de kassa doet minder aanvragen en pauzeert als het scherm uit staat;
  - Beheer laadt één script in plaats van 19, en alles wordt gecomprimeerd en bewaard in de
    browser.
- **Veiliger**:
  - **Eigenaars en managers krijgen een PIN van 6 cijfers.** Wie nu een kortere PIN heeft, meldt
    zich één keer aan op de **kassa** met de oude PIN: de kassa vraagt dan meteen een nieuwe van
    6 cijfers (twee keer intikken). Op het keukenscherm gaat dat niet: daar staat een melding om
    het op de kassa te doen.
  - Foute PIN's: de blokkade loopt op (5 min, 30 min, 4 uur). Vanaf de 3e keer op een dag krijgt
    de eigenaar een e-mail. In **Team → Personeel** staat dan een knop **Blokkade opheffen**.
  - Aanmelden in Beheer: iemand anders kan de eigenaar niet meer buitensluiten door expres foute
    wachtwoorden in te geven.
  - Veelgebruikte wachtwoorden (bv. `Password1234!`) worden geweigerd bij een nieuw wachtwoord.
    Bestaande wachtwoorden blijven werken.
  - QR-bestellen: hoogstens 10 bestellingen per uur per tafel per gsm.
  - Dagelijkse e-mail als er blokkades waren; tabblad **Start** toont ze ook.

## Voorwaarde

Sprint 17 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **34**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `19-migraties-sprint-18.sql`.
- phpMyAdmin en Cyberduck.

---

## Stap 1: Back-up

phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

## Stap 2: Database

phpMyAdmin → **Importeren** → `19-migraties-sprint-18.sql` → **Starten**.

Dit voegt twee indexen toe. Bij veel bestelregels kan het een halve minuut duren: wacht tot
phpMyAdmin klaar is. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SHOW INDEX FROM POS_order_lines WHERE Key_name LIKE 'ix_pos_order_lines_%';
```

Verwacht:
- **35**;
- onder meer `ix_pos_order_lines_created` en `ix_pos_order_lines_voided`.

## Stap 3: Bestanden

Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

Let op: `public/.htaccess` is gewijzigd. Overschrijf hem ook.

## Stap 4: Controle

1. Open `https://pos.omewiet.be/`. Zie je een witte pagina met **500 Internal Server Error**?
   Zie "Als er iets misgaat" hieronder.
2. Meld je aan in Beheer. Het laden voelt sneller aan; vanaf het tweede bezoek nog sneller.
3. Op een kassa: meld je aan als **eigenaar of manager** met je huidige PIN. Kies een nieuwe PIN
   van 6 cijfers en tik hem twee keer.
4. Optioneel, op een pc met een terminal (het is ook goed zonder deze stap):

   ```bash
   curl -sI -H 'Accept-Encoding: gzip' https://pos.omewiet.be/assets/js/kassa.js
   ```

   Verwacht in het antwoord:
   - `Content-Encoding: gzip`;
   - `Cache-Control: public, max-age=31536000, immutable`.

---

## Goed om te weten

- **Personeel met een PIN van 4 of 5 cijfers** (geen eigenaar of manager) hoeft niets te doen.
- **Nieuw personeel** met de rol eigenaar of manager krijgt meteen een PIN van 6 cijfers;
  Beheer weigert een kortere.
- **E-mails** (blokkades, dagmelding) gaan via de gewone e-mailwachtrij. Er komt alleen iets als
  er echt blokkades waren.
- 's Nachts (tussen 2 en 7 uur) werkt HorecaPOS één keer per week de statistieken van de
  databank bij. Dat duurt een paar seconden en merk je niet.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| **500 Internal Server Error** op elke pagina na stap 3 | De hosting staat een regel in `public/.htaccess` niet toe. Open `public/.htaccess` in Cyberduck (Bewerken), verwijder de regel `LimitRequestBody 12582912` en bewaar. Werkt het nog niet? Zet de `.htaccess` van de vorige kit terug. PHP weigert te grote aanvragen hoe dan ook zelf. |
| Kassa: "kies een nieuwe PIN van 6 cijfers" | Normaal voor eigenaar en manager: tik twee keer dezelfde nieuwe PIN van 6 cijfers. |
| Keukenscherm: "Je PIN moet 6 cijfers worden" | Meld je één keer aan op een kassa of tablet; daarna werkt de nieuwe PIN ook op het keukenscherm. |
| Iemand is geblokkeerd op de kassa | Beheer → Team → Personeel → **Blokkade opheffen**, of wacht tot de blokkade voorbij is. |
| Beheer ziet er vreemd uit na de update | Herlaad met Ctrl+F5. |

Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de bestanden van de
vorige kit (zie `docs/TERUGVALPLAN.md`). De twee indexen mogen blijven staan; ze storen de
vorige versie niet.
