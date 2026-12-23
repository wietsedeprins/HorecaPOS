# Kiosk (Sprint 25): installatie en controlelijst

Klanten bestellen en betalen zelf aan een zuil met aanraakscherm. Wat de uitbater in Beheer
instelt, staat in het hulpartikel **Kiosk: zelf bestellen en betalen** (`/help/kiosk`). Dit
document gaat over de server, de Raspberry Pi en het testen.

## Hoe het werkt

1. De kiosk is een **gekoppeld toestel** van het type `kiosk`. Bij het aanmaken krijgt het een
   technische medewerker "Kiosk <naam>" (zonder PIN, wachtwoord of rol; niet in Team). Die staat
   als verkoper op het ticket en in de audit-log. Personeel kan op een kiosk niet aanmelden.
2. De kiosk vraagt `GET /api/v1/kiosk`: open of gesloten (met de reden) en de kaart. Op de kaart
   staan alleen producten met **Op de kiosk**, en nooit producten met **Bevat alcohol**,
   drankkaarten, lidgeld of losse waarborgen. De server controleert dat ook bij het bestellen.
3. `POST /api/v1/kiosk/orders`: de **server rekent** de prijs (meeneemprijs en btw-label bij
   meenemen, evenementprijs, extra's, waarborg die aan een drank hangt), controleert het maximum
   en start de betaling op de terminal van de kiosk. Er gaat nog niets naar de keuken.
4. De kiosk vraagt elke seconde `GET /api/v1/kiosk/orders/{uuid}`. Is de betaling geslaagd, dan
   maakt de server in **één transactie** de bestelling (keukenbon/KDS), het ticket (betaald met de
   terminal, zonder kassalade) en het afhaalnummer. Daarna komt de klantenbon op de printer van de
   kiosk.
5. Valt de kiosk weg na het betalen, dan doet de **cron-taak `kiosk`** (elke minuut) hetzelfde.
   Alles is idempotent: de bestelling, de verzending en het ticket hebben vaste UUID's die van de
   kioskbestelling afgeleid zijn. Twee keer afwerken geeft geen dubbele bestelling.
6. Lukt het afwerken niet (bv. net uitverkocht), dan blijft de bestelling "betaald" met de fout.
   De klant ziet "Ga met dit scherm naar de toog"; aan de kassa staat de betaling bij **Betaald
   zonder ticket**. Na 10 pogingen stopt de cron-taak.

Terugbetalen gebeurt altijd aan de kassa. Een kiosk neemt geen cash aan.

## Aanrekening

Per kiosk per maand (standaard € 15, `POS_subscriptions.module_kiosk_price_cents`). Elk
kiosktoestel dat niet verwijderd is, telt, ook een ingetrokken kiosk. Platformbeheer kan de prijs
per vereniging aanpassen of kiosken gratis zetten (knop **Kiosken**). Een kiosk erbij of eraf past
het Mollie-abonnement aan vanaf de volgende betaling, en de eigenaar krijgt een e-mail (zoals bij
een vestiging).

## Raspberry Pi

Ontwerp: Raspberry Pi 5 (4 GB), Raspberry Pi OS **Lite** (Bookworm, 64-bit), 27" USB-aanraakscherm
staand (1080 × 1920), bekabeld netwerk.

1. Zet Raspberry Pi OS Lite op de SD-kaart met *Raspberry Pi Imager*. Stel daar een gebruikersnaam,
   wachtwoord en (als je ssh wilt) een ssh-sleutel in.
2. Kopieer `scripts/kiosk-pi-setup.sh` naar de Pi en start het:

   ```bash
   sudo bash kiosk-pi-setup.sh https://pos.example.be 90
   ```

   Het laatste getal is de draaiing van het scherm: `90` (staand, standaard), `270`, `180` of `0`.
3. Start opnieuw op (`sudo reboot`). Op het scherm verschijnt "Deze kiosk is niet gekoppeld" →
   **Koppelen** → de code uit Beheer → Toestellen.

Het script installeert `cage` (een minimale omgeving voor één app), Chromium in kioskmodus en
`wlr-randr`. Het maakt een gebruiker `kiosk` zonder wachtwoord die alleen op het scherm automatisch
aanmeldt, en het start de Pi elke nacht om 05:00 opnieuw op. Het vraagt of bewaart geen
wachtwoorden of sleutels; de koppeling (een cookie) staat in het Chromium-profiel van `kiosk`.

**Niet getest op echte hardware.** Controleer zeker dat het scherm goed gedraaid is, dat de
aanraking dezelfde kant op draait, en dat je niet uit Chromium kunt (geen adresbalk, geen
toetsenbord aangesloten).

## Databank

Migratie `2026_12_24_000001_kiosk.sql`:

- toesteltype `kiosk`;
- kolommen `POS_devices.kiosk_user_id`, `kiosk_closed` en `kiosk_max_cents`;
- kolom `POS_users.is_system`;
- kolommen `POS_products.on_kiosk` en `contains_alcohol` (bestaande producten: allebei uit);
- tabellen `POS_product_images` (foto's, mee in de back-up) en `POS_kiosk_orders`;
- kolommen voor de prijs per kiosk in `POS_subscriptions`.

**Docker**: `docker compose up -d --build` voert de migratie automatisch uit. **one.com
(phpMyAdmin)**: het SQL-script maak je met:

```bash
php scripts/migrate.php sql --after=2026_12_22_000001
```

Neem eerst een back-up (Beheer → Instellingen → Back-up).

> **Na de update**: vink in de catalogus **Bevat alcohol** aan bij elk product met alcohol. Doe
> dat ook als je (nog) geen kiosk gebruikt: dan staat het goed als je er later een neemt.

## Testen

Geautomatiseerd (`tests/Integration/KioskTest.php`):

- technische medewerker: niet in Team, geen PIN, geen naamtegels;
- de kaart toont alleen kioskproducten, nooit alcohol, ook niet als het in de databank verkeerd
  staat;
- eerst betaald, dan pas keuken en ticket (meeneemprijs, btw C, geen kassalade);
- dubbele tik en opnieuw opvragen geven niets dubbel;
- geweigerde betaling: niets naar de keuken;
- de kiosk valt weg: cron werkt af;
- sluiten, maximumbedrag en annuleren door de klant;
- aanrekening per kiosk, en verwijderen.

Met de hand, op de testomgeving met de **oefenterminal** (bedragen die op ,13 eindigen worden
geweigerd):

1. Een kiosk aanmaken, koppelen in een browser (`/koppelen`), oefenterminal en bonprinter
   eraan hangen.
2. Producten op de kiosk zetten, met en zonder foto; één product met **Bevat alcohol**.
3. Bestellen ter plaatse en om mee te nemen; nakijken op de KDS of keukenbon, de klantenbon
   (nummer bovenaan) en het ticket in de rapporten.
4. Een geweigerde betaling en een geannuleerde betaling.
5. Tijdens het betalen het tabblad sluiten: binnen de minuut komt de bestelling toch door
   (cron-container).
6. Kiosk sluiten in Beheer; dagafsluiting (Z) maken: de kiosk toont "gesloten".

Met de echte hardware: zie de controlelijst in `STRESSTEST.md` (betaalterminal met € 1 en
terugbetalen aan de kassa).

## Later (Sprint 26)

Betalen met een QR-code op het scherm (Mollie, Bancontact), talen NL/FR/EN, menu's met een eigen
prijs, suggesties, en een melding als het papier op is.
