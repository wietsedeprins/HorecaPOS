# Update Sprint 17 (meerdere vestigingen): stappenplan

Duur: ongeveer 10 minuten. Je gegevens blijven behouden. Aan de kassa verandert er niets.

## Wat er verandert

- **Beheer → Instellingen → Vestigingen** (alleen de eigenaar):
  - vestigingen toevoegen, wijzigen, sluiten, heropenen;
  - verwijderen kan alleen als er nooit iets mee gebeurde.
- **Prijs**:
  - de eerste vestiging zit in het abonnement;
  - elke extra actieve vestiging kost **€ 10 per maand**, vanaf de volgende betaling;
  - de module QR-bestellen telt **per vestiging** waar QR-bestellen aan staat;
  - de nieuwe maandprijs zie je vooraf en moet je bevestigen; je krijgt ook een e-mail.
- **Tijdens de proef** werk je met één vestiging.
- **Team → Personeel → Rollen**: per vestiging een rol of "geen toegang".
- **Rapporten → "Alle vestigingen (samen)"**: de omzet per vestiging en in totaal.
- **Facturen** met meerdere onderdelen (abonnement, extra vestigingen, QR-module) krijgen een
  regel per onderdeel.
- **Platformbeheer**: kolom *Vestigingen* en een knop **Vestigingen** per vereniging (toeslag,
  gratis, maximum).

Voor Café De Hoek (gratis) verandert er niets aan de prijs: extra vestigingen zijn er ook
gratis.

## Voorwaarde

Sprint 16 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **33**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `18-migraties-sprint-17.sql`.
- phpMyAdmin en Cyberduck.

---

## Stap 1: Back-up

phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

## Stap 2: Database

phpMyAdmin → **Importeren** → `18-migraties-sprint-17.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT location_price_cents, locations_complimentary FROM POS_subscriptions;
```

Verwacht:
- **34**;
- per vereniging één rij met `location_price_cents` = **1000** en `locations_complimentary` = **0**.

## Stap 3: Bestanden

Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

## Stap 4: Controle

1. Beheer → Instellingen → **Vestigingen**: je ziet je vestiging.
2. Wil je meteen een tweede vestiging?
   - **+ Vestiging**, naam en adres;
   - toestellen toevoegen bij Toestellen (kies de vestiging);
   - personeel een rol geven met **Rollen** bij Team → Personeel.

## Optioneel (`.env`)

```
SAAS_LOCATION_PRICE_CENTS=1000
MAX_LOCATIONS=10
```

- Dit zijn de standaardwaarden; zonder deze regels gelden ze ook.
- De toeslag geldt voor nieuwe verenigingen.
- Per vereniging pas je de toeslag aan in platformbeheer → **Vestigingen**.

---

## Goed om te weten

- **Sluiten**:
  - De kassa en de toestellen van die vestiging werken niet meer.
  - Tickets, Z-rapporten en het journaal blijven bewaard en te bekijken bij Rapporten.
  - Je betaalt de vestiging niet meer vanaf de volgende betaling.
  - Sluiten kan pas als de kassalade afgesloten is en er geen open bestellingen zijn.
- **Leden en drankkaarten** zijn gedeeld: een lidkaart werkt in alle vestigingen.
- **Kassa (X/Z), journaal en archief** blijven per vestiging.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| Geen tab "Vestigingen" | Alleen voor de eigenaar. Stap 3 opnieuw (`resources`, `public`), herlaad met Ctrl+F5. |
| "+ Vestiging" kan niet | Proef: start eerst het abonnement. Of het maximum is bereikt (platformbeheer → Vestigingen). |
| "Bevestig de nieuwe maandprijs" | De prijs veranderde intussen (bv. door een andere beheerder): herlaad en probeer opnieuw. |

Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de bestanden van de
vorige kit (zie `docs/TERUGVALPLAN.md`).
