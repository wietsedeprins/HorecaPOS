# Kiosk (Sprint 25 en 26): installatie en controlelijst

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

## Sprint 26: QR-code, talen, menu's, suggesties, papier

### Betalen met een QR-code (Bancontact via Mollie)

- De klant kiest op de kiosk **kaart** (terminal) of **QR-code**. Per kiosk stel je in Beheer →
  Toestellen in wat mag: kaart en QR-code, alleen kaart of alleen QR-code.
- De QR-code bevat de betaallink van Mollie (`_links.checkout.href`, methode `bancontact`). De
  klant scant ze met de Bancontact- of bankapp en betaalt op de gsm. Daarna stuurt Mollie de gsm
  naar `APP_URL/betaald` (een bedankpagina in NL/FR/EN), en de kiosk toont het nummer.
- De server vraagt de status zelf op (elke seconde via de kiosk, elke minuut via cron, en meteen
  bij de **webhook** van Mollie). De inhoud van de webhook vertrouwt hij niet: hij haalt de
  betaling opnieuw op bij Mollie.
- **Sleutel**: Beheer → Betaalterminal → *QR-code op de kiosk* → API-sleutel van Mollie (begin met
  `test_…`). Is je terminal van Mollie, dan gebruikt de QR-code dezelfde sleutel. Met een SumUp-
  terminal kan de Mollie-sleutel er gewoon naast. De sleutel wordt versleuteld bewaard en nooit
  teruggetoond.
- **Voorwaarde**: `APP_URL` moet een **https**-adres zijn (Mollie moet de klant kunnen terugsturen
  en de webhook kunnen bereiken). Zonder https toont de kiosk geen QR-knop.
- Na 3 minuten zonder betaling annuleert de kiosk de QR-betaling.
- Met de **oefenterminal** als aanbieder toont de kiosk een oefen-QR (verwijst naar niets) die na
  4 s "betaald" is.
- Terugbetalen gebeurt aan de kassa (ticket → terugbetalen → kaart via terminal). De server betaalt
  terug via de aanbieder van de oorspronkelijke betaling (Mollie), ook als de kassa een SumUp-
  terminal heeft.

### Talen

- De kiosk kent **Nederlands, Frans en Engels**. De standaardtaal stel je per kiosk in (Beheer →
  Toestellen); de klant kan op het startscherm wisselen. Na elke bestelling (of 90 s niets) gaat
  de kiosk terug naar de standaardtaal.
- De vaste teksten van de kiosk zijn vertaald. Namen en omschrijvingen van producten, categorieën,
  varianten, extra's en menu's vertaal je in Beheer → Catalogus → **Vertalingen**. Zonder
  vertaling toont de kiosk het Nederlands. Bonnen en keukenbonnen blijven in het Nederlands.

### Menu's met een eigen prijs (kassa en kiosk)

- Beheer → Catalogus → **Menu's**: naam, categorie (waar de tegel staat), menuprijs, eventueel een
  meeneemprijs, en 2 tot 6 **onderdelen** (bv. burger, bijgerecht, drank) met per onderdeel de
  producten die mogen, eventueel met een **meerprijs**.
- Verkocht wordt een menu als gewone regels per onderdeel: keuken, bar, voorraad, btw en rapporten
  blijven per product. De menuprijs wordt **verdeeld over de onderdelen** in verhouding tot hun
  gewone prijs (zo krijgt elk onderdeel zijn deel van de korting, met zijn eigen btw-tarief).
  Meerprijzen en extra's komen erbovenop. In de rapporten staan die regels met prijsbron `menu`.
- Een menu annuleer je als geheel: één onderdeel annuleren annuleert alle onderdelen.
- Op de kiosk mag een menu geen alcohol, waarborg, drankkaart of lidgeld bevatten. Een onderdeel
  hoeft zelf niet *Op de kiosk* te staan (bv. frieten alleen in een menu).
- Zonder internet (kassa) blijft de prijs die de kassa toonde; verschillen worden gemarkeerd zoals
  bij gewone verkoop.
- Een menu dat al verkocht werd, kun je archiveren maar niet verwijderen.

### Suggesties

- Kiest de klant een product dat in een kioskmenu zit, dan vraagt de kiosk **"Maak er een menu
  van?"** (het product wordt het eerste onderdeel).
- Anders toont de kiosk de producten die je bij dat product instelt (Beheer → Catalogus → Menu's →
  *Suggesties op de kiosk*, hoogstens 4).

### Printer zonder papier

- De print-bridge (versie 1.1) vraagt elke 30 s de **papiersensor** van een gewone
  netwerkprinter (ESC/POS `DLE EOT 4`). *Papier op* staat als fout bij Beheer → Printers;
  *papier bijna op* als waarschuwing. Printers die de vraag niet kennen of via ePOS-Print werken,
  melden alleen of ze bereikbaar zijn.
- Heeft de bonprinter van de kiosk een fout, dan zegt de kiosk na het betalen "Er is geen bon.
  Onthoud je nummer". Zonder bonprinter: "Onthoud je nummer".
- **Niet getest op een echte printer.** Werk de print-bridge bij op de pc of Pi waar ze draait
  (`scripts/print-bridge.php` vervangen en de dienst herstarten).

### Databank (Sprint 26)

Migratie `2026_12_26_000001_kiosk_b.sql`:

- `POS_terminal_payments`: kolommen `channel` (`terminal`/`qr`), `provider` en `qr_url`;
  `terminal_id` mag leeg zijn bij een QR-betaling;
- `POS_devices`: `kiosk_pay` (`card`/`qr`/`both`) en `kiosk_language` (`nl`/`fr`/`en`);
- `POS_kiosk_orders.pay_method`;
- tabellen `POS_translations`, `POS_menus`, `POS_menu_slots`, `POS_menu_slot_options` en
  `POS_product_suggestions`;
- `POS_order_lines`: `menu_id`, `menu_group` en `menu_name`; prijsbron `menu`.

### Testen (Sprint 26)

Geautomatiseerd: `tests/Integration/Sprint26Test.php` (verdeling van de menuprijs, menu's beheren,
menu aan de kassa en annuleren als geheel, ongeldige menu's, kiosk met menu, suggesties,
vertalingen en oefen-QR, QR via een nagebootste Mollie met webhook en terugbetaling, QR
annuleren), `tests/Unit/PrintBridgePaperTest.php` (papiersensor) en de browsertest
`tests/e2e/s26-e2e.js`.

**Niet getest**: een echte Mollie-account (QR scannen met een echte Bancontact-app, webhook van
buitenaf) en een echte printer zonder papier. Test eerst met een `test_`-sleutel op de
testomgeving: Mollie toont dan een testpagina waar je "betaald" of "mislukt" kiest.
