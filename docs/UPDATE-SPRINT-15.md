# Update Sprint 15 (QR zonder tafel, nieuwe startpagina): stappenplan

Duur: ongeveer 15 minuten. Je gegevens blijven behouden. Aan de kassa verandert er niets.

## Wat er verandert

- **QR-punten zonder tafel**: één QR-code voor de toog, een feesttent of een evenement. De gast
  geeft zijn voornaam, krijgt een bestelnummer en haalt af aan de toog. Aan de kassa wordt het een
  toogbestelling met zijn naam.
- **Nieuwe startpagina** (`https://pos.omewiet.be/`), ook in het **Frans** (`/fr`) en het
  **Engels** (`/en`):
  - een **mini-demo** van de kassa: tik op producten en het ticket rekent mee;
  - **"Scan mij"**: een QR-code naar een demotafel (pas zichtbaar als je de demovereniging
    aanmaakt, deel C);
  - "in 3 stappen aan de slag", veelgestelde vragen, de prijs met de QR-module;
  - een accent per seizoen (kerst, carnaval, zomer, nieuw clubjaar) en een donker thema;
  - een eigen lettertype, van je eigen server (niets naar Google).
- Zoekmachines zien de pagina pas als `SITE_PUBLIC=true` (zoals vroeger).
- **Verlopen sessie**: is je sessie in Beheer verlopen (30 minuten niets gedaan of 12 uur
  aangemeld), dan kom je meteen op het aanmeldscherm, in plaats van verder te kunnen bladeren.

## Voorwaarde

Sprint 14 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **31**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `16-migraties-sprint-15.sql`.
- phpMyAdmin en Cyberduck.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `16-migraties-sprint-15.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT COUNT(*) FROM POS_qr_points;
```

Verwacht: **32** en **0**.

### Stap 3: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

Open daarna `https://pos.omewiet.be/`: je ziet de nieuwe startpagina. Probeer ook `/fr` en `/en`.

---

## Deel B: een QR-punt (als je QR-bestellen gebruikt)

1. Beheer → Verkoop → **QR-bestellen** → onderaan **QR-punten zonder tafel**.
2. Naam, bv. "Feesttent"; eventueel **Alleen tijdens** een evenement → **+ QR-punt**.
3. **QR-kaartjes afdrukken**: het punt komt als grote affiche op een eigen blad.
4. Proef: kassalade open, scan de affiche, geef je voornaam, bestel. Aan de kassa: **QR** →
   "Feesttent · *naam*" → **Aanvaarden**. Op je gsm verschijnt het bestelnummer.

## Deel C (optioneel): "Scan mij" op de startpagina

Pas nodig als je de startpagina wilt tonen aan andere verenigingen.

1. Meld je aan op `https://pos.omewiet.be/platform`.
2. Onder de lijst met verenigingen: **Demovereniging aanmaken**.
3. Herlaad de startpagina: de groene band **Scan mij** verschijnt met een QR-code.

De demovereniging heet "Café De Proef (demo)". Ze heeft geen gebruikers (niemand kan erop
aanmelden) en maakt geen echte bestellingen. Een bestelling is meteen "bevestigd" en na 20
seconden "klaar". Elke dag worden de demobestellingen gewist.

## Deel D (optioneel): een getuigenis op de startpagina

Alleen met een **echte** uitspraak en de **toestemming** van de persoon. Voeg onderaan `.env`
toe (Cyberduck → rechtsklik → *Bewerken*):

```
SITE_TESTIMONIAL_QUOTE="Op de fuif ging alles vlot: geen rij aan de toog."
SITE_TESTIMONIAL_NAME=Voornaam Naam
SITE_TESTIMONIAL_ORG=Naam van de vereniging
```

Leeg laten = geen getuigenis op de pagina.

---

## Goed om te weten

- Het accent per seizoen wisselt vanzelf. Bekijken kan met `/?seizoen=winter`, `carnaval`,
  `zomer` of `seizoen`; `/?seizoen=geen` toont de pagina zonder.
- De hulp- en juridische pagina's en de bestelpagina blijven in het Nederlands.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| De startpagina ziet er "kaal" uit (geen opmaak) | Stap 3 opnieuw, vooral `public` en `resources`; herlaad met Ctrl+F5. |
| Geen band "Scan mij" | Maak de demovereniging aan (deel C). |
| "Scan mij" werkt, maar de browser waarschuwt | `APP_URL` in `.env` moet met `https://` beginnen. |
| Gast aan een QR-punt ziet "kan alleen tijdens …" | Het punt hoort bij een evenement dat niet actief is. Zet het evenement actief of kies "altijd". |

Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de bestanden van de
vorige kit (zie `docs/TERUGVALPLAN.md`).
