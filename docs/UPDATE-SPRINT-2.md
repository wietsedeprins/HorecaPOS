# Update naar Sprint 2 (catalogus) op pos.omewiet.be — stappenplan voor macOS

Duur: ongeveer 15–20 minuten. Je bestaande gebruikers, toestellen en instellingen blijven behouden.
Deel nergens wachtwoorden of sleutels.

## Wat je nodig hebt

- De update-kit: `horecapos-release-….zip`, `02-migraties-sprint-2.sql` en (optioneel)
  `voorbeeld-catalogus.csv`.
- phpMyAdmin en Cyberduck (SFTP), zoals bij de installatie.

## Volgorde (belangrijk)

Eerst de database, dan de bestanden. De nieuwe tabellen storen de huidige versie niet, dus de
kassa blijft werken tot je de nieuwe bestanden uploadt.

---

## Stap 1 — Back-up van de database

phpMyAdmin → klik links op je database → tabblad **Exporteren** → methode *Snel*, formaat *SQL*
→ **Starten**. Bewaar het bestand op je Mac (en buiten one.com). Zo kun je altijd terug.

## Stap 2 — Database bijwerken

1. phpMyAdmin → je database → tabblad **Importeren** → kies `02-migraties-sprint-2.sql` → **Starten**.
2. Controle (tabblad **SQL**):

   ```sql
   SELECT version, applied_by FROM POS_schema_migrations ORDER BY id;
   ```

   Je moet nu **12 rijen** zien (6 van de installatie + 6 nieuwe).

   ```sql
   SELECT label, rate_basis_points FROM POS_tax_rates ORDER BY label;
   ```

   Verwacht: A 2100, B 1200, C 600, D 0 (= 21 %, 12 %, 6 %, 0 %).

> Krijg je een foutmelding, stop dan en stuur de melding aan Claude. Zet zo nodig de back-up
> van stap 1 terug (tabblad Importeren).

## Stap 3 — Bestanden uploaden

1. Pak `horecapos-release-….zip` uit op je Mac (map `horecapos`).
2. Verbind met Cyberduck (SFTP) en open op de server de map `horecapos`.
3. Upload uit de nieuwe map **alleen deze mappen**, en kies bij de vraag om te vervangen
   **Overschrijven**:
   `app`, `config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor`
4. **Niet** uploaden of vervangen: het bestand `.env` en de map `storage` (daar staan je
   instellingen, logbestanden en sessies).

## Stap 4 — Controleren

1. `https://pos.omewiet.be/api/health` → `"status":"ok"`.
2. `https://pos.omewiet.be/beheer` → aanmelden → er is een nieuw tabblad **Catalogus**.
   Zie je het niet? Herlaad de pagina met **⌘ + Shift + R**.
3. Op de tablet/kassa: herlaad `https://pos.omewiet.be/kassa` één keer.

## Stap 5 — Catalogus vullen

- Snelst: **Catalogus → Importeren**, open `voorbeeld-catalogus.csv` in Numbers of Excel, pas
  aan naar je eigen kaart, exporteer als CSV, kies het bestand, **Controleren**, dan **Importeren**.
- Of handmatig: eerst **Categorieën**, daarna **Producten**.
- Btw-labels: **A** = 21 %, **B** = 12 %, **C** = 6 %, **D** = 0 %. Typisch: gerecht B/C,
  frisdrank en koffie A/C, alcohol A/A. **Laat dit nakijken door je boekhouder.**

## Als er iets misgaat

- Foutpagina met referentiecode → stuur de code aan Claude; details staan in
  `horecapos/storage/logs/` (via SFTP).
- Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de vorige release-zip.
