# Update naar Sprint 3 (bestellen, keukenscherm, tweestapsverificatie) — stappenplan voor macOS

Duur: ongeveer 25–30 minuten. Gebruikers, toestellen en catalogus blijven behouden.
Deel nergens wachtwoorden, sleutels of codes uit je authenticator-app.

## Wat je nodig hebt

- De update-kit: `horecapos-release-….zip`, `03-migraties-sprint-3.sql`.
- Je telefoon met een **authenticator-app**: de app **Wachtwoorden** (iPhone, iOS 18+), Google
  Authenticator, Microsoft Authenticator of 1Password.
- phpMyAdmin en Cyberduck (SFTP), zoals bij de vorige updates.

## Belangrijk vooraf

- Na deze update is **tweestapsverificatie verplicht** voor iedereen die in `/beheer` werkt
  (eigenaar en managers). Bij je eerstvolgende aanmelding stel je ze in (stap 5). Bestaande
  aanmeldingen in beheer vervallen.
- De kassa-PIN op tablets blijft gewoon werken (geen extra code).
- Je `APP_KEY` wordt nog belangrijker: zonder die sleutel werken PIN's én tweestapsverificatie
  niet meer. Controleer dat je ze in je wachtwoordbeheerder hebt.

---

## Stap 1 — Back-up

phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**. Bewaar het bestand.

## Stap 2 — Database bijwerken

1. phpMyAdmin → je database → **Importeren** → `03-migraties-sprint-3.sql` → **Starten**.
2. Controle (tabblad **SQL**):

   ```sql
   SELECT COUNT(*) FROM POS_schema_migrations;
   ```

   Verwacht: **16**.

## Stap 3 — Bestanden uploaden

Zoals vorige keer: pak de zip uit en upload met Cyberduck **alleen** de mappen
`app`, `config`, `database`, `docs`, `public`, `resources`, `scripts`, `vendor`
(kies **Overschrijven**). **Niet**: `.env` en `storage`.

## Stap 4 — Controleren

`https://pos.omewiet.be/api/health` → `"status":"ok"`.

## Stap 5 — Tweestapsverificatie instellen (eigenaar)

1. Open `https://pos.omewiet.be/beheer` en meld je aan met e-mail en wachtwoord.
2. Je ziet **Tweestapsverificatie instellen** met een QR-code.
3. iPhone: open de camera of de app **Wachtwoorden** → je account voor pos.omewiet.be → *Stel
   verificatiecode in* → scan de QR-code. (Andere apps: "account toevoegen" → QR scannen.)
4. Geef de 6-cijferige code uit de app in → **Instellen**.
5. Je krijgt **10 herstelcodes**. Bewaar ze in je wachtwoordbeheerder (of print ze) en klik
   **Ik heb ze bewaard**. Je ziet ze maar één keer.
6. Managers doen hetzelfde bij hun eerstvolgende aanmelding.

Telefoon kwijt? Meld je aan met een **herstelcode** in plaats van de 6 cijfers. Een eigenaar
kan de tweestapsverificatie van een manager resetten (Personeel → **MFA reset**). Ben je zelf
alles kwijt, vraag Claude om een reset-SQL voor phpMyAdmin.

## Stap 6 — Zaalplan en keukenscherm

1. **Beheer → Zaalplan**: er staat een zone **Zaal**. Voeg tafels toe (bv. van 1 tot 20) en
   eventueel een zone **Terras**. Controleer **Bedrijfsdag wisselt om** (standaard 05:00).
2. **Beheer → Toestellen**: maak een toestel van type **Keuken-/barscherm** aan, koppel het
   scherm in de keuken via `https://pos.omewiet.be/koppelen`. Het scherm opent dan `/kds`.
   Met **Afdelingen** kies je wat het scherm toont (bv. alleen "Keuken"); niets gekozen = alles.
3. Op de tablet: herlaad `https://pos.omewiet.be/kassa` (⌘/vernieuwen). Na de PIN zie je nu
   het tafeloverzicht.

## Stap 7 — Proefbestelling

1. Tablet: kies een tafel → tik producten → **Versturen**.
2. Keukenscherm: de bon verschijnt binnen enkele seconden. Tik **Start** (kok meldt zich aan met
   PIN) en daarna **Klaar**.
3. Tablet: de tafel kleurt oranje (**KLAAR**) → open de tafel → **Opgediend**.
4. Annuleer een regel (✕): wie geen manager is, krijgt de vraag om de PIN van een manager.

> Afrekenen komt in Sprint 4. Proefbestellingen ruim je op met **Bestelling annuleren**
> (reden "test"). De kassa is nog **niet** bedoeld voor echte verkoop.

## Stap 8 — Belastingstest (buiten de openingsuren, optioneel maar aanbevolen)

1. Beheer → Toestellen → nieuw toestel **Belastingstest**, type **Keuken-/barscherm** → noteer de code.
2. Open Terminal, ga naar de uitgepakte map en start:

   ```bash
   cd ~/Downloads/horecapos
   ```

   ```bash
   bash scripts/loadtest.sh https://pos.omewiet.be ABCD-EFGH 120 6
   ```

   (vervang `ABCD-EFGH` door je code). Dit bootst 6 schermen na die 2 minuten lang elke
   seconde de server bevragen — zwaarder dan in een drukke dienst.
3. Trek daarna het toestel **Belastingstest** in (Toestellen → Intrekken).
4. Stuur de 4 regels onder "Resultaat" naar Claude (verzoeken, statuscodes, fouten, antwoordtijd).

## Als er iets misgaat

- Foutpagina met referentiecode → stuur de code; details in `horecapos/storage/logs/`.
- Terug: back-up van stap 1 terugzetten en de vorige release-zip uploaden. Let op: na
  terugzetten moet tweestapsverificatie bij een volgende update opnieuw ingesteld worden.
