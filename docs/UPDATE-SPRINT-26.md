# Update naar Sprint 26 (kiosk B)

Sprint 26 breidt de kiosk uit en brengt **menu's met een eigen prijs** naar de kassa:

- betalen met een **QR-code** (Bancontact via Mollie) op de kiosk;
- de kiosk in het **Nederlands, Frans en Engels**, met vertalingen van de kaart in Beheer;
- **menu's** (bv. burger + frieten + drank voor € 12,00) aan de kassa en op de kiosk;
- **suggesties** op de kiosk ("Maak er een menu van?", "Iets erbij?");
- de print-bridge meldt een **printer zonder papier**.

Wie geen kiosk en geen menu's gebruikt, merkt bijna niets: in de catalogus komen de tabbladen
**Menu's** en **Vertalingen** erbij.

## Docker (eigen server)

Zoals bij elke update, in de map van de stack:

```bash
docker/update.sh ~/horecapos-<versie>.tar.gz
```

De migratie `2026_12_26_000001_kiosk_b.sql` loopt automatisch. Doe het eerst op de
**testomgeving**.

Controle (in de databank van die omgeving):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht: **43**.

## one.com (phpMyAdmin)

1. Back-up: Beheer → Instellingen → Back-up, en een export in phpMyAdmin.
2. Bestanden uploaden zoals bij de vorige update (zonder `.env` en `storage/` te overschrijven).
3. Het SQL-script maak je lokaal met:

   ```bash
   php scripts/migrate.php sql --after=2026_12_24_000001
   ```

   Voer het uit in phpMyAdmin (tabblad SQL). Controle: `SELECT COUNT(*) FROM POS_schema_migrations;`
   geeft **43**.

## Print-bridge

Werkt de print-bridge op een pc of Raspberry Pi, vervang dan ook daar `scripts/print-bridge.php`
(versie 1.1) en herstart ze. De oude versie blijft werken, maar meldt geen papierproblemen.

## Na de update

- QR-betaling op de kiosk: Beheer → Betaalterminal → *QR-code op de kiosk* → de API-sleutel van
  Mollie (eerst een `test_`-sleutel). `APP_URL` moet een https-adres zijn.
- Per kiosk: betaalwijze en standaardtaal in Beheer → Toestellen.
- Vertalingen en menu's: Beheer → Catalogus.

## Terug

Zet de back-up van vóór de update terug. De nieuwe kolommen en tabellen hinderen de oude code niet,
maar menu's en vertalingen die je intussen maakte, gebruikt de oude code niet. Een verkocht menu
blijft als gewone regels in de rapporten staan.
