# Update naar Sprint 25 (kiosk)

Sprint 25 voegt de betalende module **Kiosk** toe: zelf bestellen en betalen aan een zuil met
aanraakscherm. Wie geen kiosk neemt, merkt bijna niets: er komen twee vinkjes bij in de
catalogus (**Op de kiosk** en **Bevat alcohol**) en je kunt een foto per product toevoegen.

## Docker (eigen server)

Zoals bij elke update: nieuwe code op de server, dan

```bash
docker compose up -d --build
```

De migratie `2026_12_24_000001_kiosk.sql` loopt automatisch. Doe het eerst op de **testomgeving**
en kijk na of de kassa nog werkt.

## one.com (phpMyAdmin)

1. Back-up: Beheer → Instellingen → Back-up, en een export in phpMyAdmin.
2. Bestanden uploaden zoals bij de vorige update (zonder `.env` en `storage/` te overschrijven).
3. Het SQL-script maak je lokaal met:

   ```bash
   php scripts/migrate.php sql --after=2026_12_22_000001
   ```

   Voer het uit in phpMyAdmin (tabblad SQL).
4. Controle in phpMyAdmin:

   ```sql
   SELECT COUNT(*) FROM POS_schema_migrations;
   ```

   Verwacht: **42**.

## Na de update

- Vink **Bevat alcohol** aan bij elk product met alcohol, ook als je (nog) geen kiosk gebruikt.
- Een kiosk erbij: zie het hulpartikel *Kiosk* en `docs/KIOSK.md`.

## Terug

Zet de back-up van vóór de update terug. De nieuwe kolommen en tabellen hinderen de oude code niet,
maar een kiosk die je intussen maakte, werkt dan niet meer.
