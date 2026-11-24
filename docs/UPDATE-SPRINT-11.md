# Update Sprint 11 (marktintroductie): stappenplan

Duur: ongeveer 15 minuten. Je gegevens blijven behouden. Voor Café De Hoek verandert er aan de
kassa niets.

## Wat er verandert

- **Nieuwe startpagina** op `https://pos.omewiet.be/`, in plaats van de oude pagina
  "Kassa: Gepland".
  - Ze toont wat HorecaPOS doet, de prijs en knoppen naar **Beheer** en **Kassa**.
  - De knop *Gratis proberen* verschijnt pas als zelf aanmelden open staat.
  - Zoekmachines tonen de pagina niet zolang `SITE_PUBLIC=false`.
- **Hulp** op `/help`: 10 korte artikels met een zoekvak. In Beheer opent de knop **? Hulp** het
  artikel bij het tabblad waar je bent.
- **Facturen voor het abonnement**: na elke betaling via Mollie een factuur. Je bekijkt ze,
  drukt ze af of bewaart ze als PDF.
  - **Dit staat uit** tot je de gegevens van je onderneming in `.env` invult (zie hieronder).
  - Café De Hoek is gratis en krijgt dus nooit een factuur.
- **Facturatiegegevens** in Beheer → Abonnement: officiële naam, adres en
  ondernemingsnummer van een vereniging. Je ziet ze alleen bij een betalend abonnement.
- **Platformbeheer**:
  - *Klaar voor de lancering?*: een controlelijst die niets aanzet;
  - *Facturen*: per kwartaal, met CSV voor de boekhouding en creditnota's.
- **Voor de verhuis later**:
  - het draaiboek `docs/VERHUIS-HOSTING.md`;
  - een onderhoudsmodus (`MAINTENANCE_MODE`);
  - het script `scripts/mollie-webhooks.php`.
- **Welkomstmail** voor nieuwe verenigingen.

## Voorwaarde

**Sprint 10 staat online.** Doe die update eerst als dat nog niet gebeurd is. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **27**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `12-migraties-sprint-11.sql`.
- phpMyAdmin en Cyberduck, zoals altijd.

---

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `12-migraties-sprint-11.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT COUNT(*) FROM POS_invoices;
```

Verwacht: **28** en **0**.

### Stap 3: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

### Stap 4: `.env` aanvullen
Voeg onderaan toe (rechtsklik → *Bewerken* in Cyberduck):

```
SITE_PUBLIC=false
MAINTENANCE_MODE=false
INVOICE_SELLER_NAME=
INVOICE_SELLER_LEGAL_FORM=
INVOICE_SELLER_ADDRESS=
INVOICE_SELLER_POSTCODE=
INVOICE_SELLER_CITY=
INVOICE_SELLER_COMPANY_NUMBER=
INVOICE_SELLER_VAT_NUMBER=
INVOICE_SELLER_IBAN=
INVOICE_SELLER_EMAIL=
INVOICE_VAT_MODE=exempt
```

Laat de `INVOICE_SELLER_…`-regels **leeg** tot je onderneming bestaat. Zolang ze leeg zijn,
maakt HorecaPOS geen facturen.

### Stap 5: Controle
1. Open `https://pos.omewiet.be/`: je ziet de nieuwe startpagina. **Aanmelden** brengt je naar
   Beheer.
2. Open `https://pos.omewiet.be/help` en zoek bv. op *drankkaart*.
3. In Beheer: **? Hulp** rechtsboven opent het artikel van het tabblad.
4. **Herlaad de kassa** op elk toestel. Aan de kassa verandert er niets.

---

## Later: facturen aanzetten (als de onderneming bestaat)

1. Vraag je boekhouder:
   - Val je onder de **vrijstellingsregeling kleine ondernemingen** (`INVOICE_VAT_MODE=exempt`)
     of ben je **btw-plichtig** (`liable`, dan is € 20 inclusief 21 % btw)?
   - Is de vermelding `INVOICE_EXEMPT_NOTE` juist?
   - Moet er nog iets op de factuur, bv. RPR en rechtbank bij een vennootschap? Zet dat bij
     `INVOICE_SELLER_LEGAL_FORM`, bv. `BV, RPR Gent`.
   - Is **Peppol** nodig voor jouw klanten?
2. Vul de `INVOICE_SELLER_…`-regels in.
3. Platformbeheer → *Klaar voor de lancering?*: "Gegevens van de onderneming" wordt groen.
4. De volgende Mollie-betaling krijgt een factuur `JJJJ-0001`. Elk jaar begint de nummering
   opnieuw. Een fout corrigeer je **nooit** door te wijzigen: maak een **creditnota** in
   platformbeheer.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| De startpagina ziet er kaal uit (geen afbeeldingen) | De map `public` is niet (volledig) geüpload. Stap 3 opnieuw. |
| `/help` geeft "niet gevonden" | De map `resources` is niet geüpload. Stap 3 opnieuw. |
| Alles toont "onderhoud" | `MAINTENANCE_MODE=true` staat in `.env`: zet het op `false`. |
