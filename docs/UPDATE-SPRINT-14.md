# Update Sprint 14 (bestellen via QR, tafels splitsen): stappenplan

Duur: ongeveer 15 minuten, plus het afdrukken van de QR-kaartjes. Je gegevens blijven behouden.
**Zonder dat je iets instelt, verandert er aan de kassa bijna niets**: QR-bestellen staat uit.
Er komen alleen twee knoppen bij een tafel bij: **Naam** en **Splitsen**.

## Wat er verandert

- **Een tafel splitsen**: aan de kassa een tafel openen → **Splitsen**. Je kiest wat naar een
  aparte rekening gaat. De tafel toont dan "2 rekeningen" (5A en 5B), elk apart af te rekenen.
  Tot 4 delen per tafel.
- **Een naam per rekening**: **Naam** (bv. "Jan"). De naam staat op de tegel, de keukenbon en
  het keukenscherm, niet op het ticket. Ze wordt 30 dagen na het afrekenen gewist.
- **Tafelnamen** mogen nu tot 40 tekens lang zijn (Beheer → Verkoop → Zaalplan).
- **Bestellen via QR** (module, voor Café De Hoek **gratis**):
  - gasten scannen een QR-code op hun tafel en bestellen met hun gsm;
  - aan de kassa verschijnt een rode knop **QR**: aanvaarden (gaat naar keuken en bar) of
    weigeren;
  - betalen blijft aan de toog of aan tafel.

## Voorwaarde

Sprint 13 staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **30**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `15-migraties-sprint-14.sql`.
- phpMyAdmin en Cyberduck.
- Voor QR-bestellen: een printer voor de kaartjes, en tafelstandaards of een plastificeermachine.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `15-migraties-sprint-14.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT organization_id, complimentary, module_qr_complimentary FROM POS_subscriptions;
```

Verwacht: **31**, en voor Café De Hoek `complimentary` = **1** en `module_qr_complimentary` =
**1** (de module is gratis).

### Stap 3: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

Kijk in `.env` (Cyberduck → rechtsklik → *Bewerken*) of `APP_URL` met **https://** begint (bv.
`APP_URL=https://pos.omewiet.be`). Die link komt in de QR-codes.

Daarna: **herlaad de kassa op elk toestel**.

---

## Deel B: tafels splitsen proberen

1. Kassa: open een tafel en bestel twee dingen.
2. **Splitsen** → vink één regel aan → naam "Test" → **Nieuwe rekening**.
3. Terug naar de tafels: de tafel toont "2 rekeningen". Tik erop en kies A of B.
4. Reken beide delen af zoals altijd.

## Deel C (als je QR-bestellen wilt gebruiken)

### Stap 4: Aanzetten
Beheer → **Verkoop** → **QR-bestellen**:
1. Je ziet "De module QR-bestellen is gratis voor je vereniging".
2. Vink **QR-bestellen aan in deze vestiging** aan. Laat **De bediening bevestigt elke
   QR-bestelling** en **Alleen zolang er een kassa open is** aangevinkt.
3. **Bewaren**.

### Stap 5: Wat staat er op het menu?
Alle actieve producten, behalve drankkaarten, lidgeld en producten met een verplichte keuze.
Wil je iets niet op het QR-menu (bv. personeelsbier): Verkoop → **Catalogus** → product → vinkje
**Op het QR-menu** uit. Een **omschrijving** en **allergenen** bij een product zien de gasten
ook.

### Stap 6: Kaartjes afdrukken
Verkoop → QR-bestellen → **QR-kaartjes afdrukken** → **Afdrukken**. Knip ze uit en zet ze op de
tafels.

### Stap 7: Proef
1. Open de kassalade aan de kassa (anders kan er niet besteld worden).
2. Scan met je eigen gsm het kaartje van tafel 1. Bestel een pils.
3. Aan de kassa kleurt de knop **QR** rood. Tik erop → **Aanvaarden**. De bar krijgt de bon.
4. Op je gsm staat nu "Bevestigd", en later "Klaar" als de bar het meldt.

---

## Goed om te weten

- Een kaartje kwijt of een foto gedeeld? Verkoop → QR-bestellen → bij die tafel **Nieuwe code**,
  en druk het kaartje opnieuw af. Het oude werkt niet meer.
- Een tafel zonder bediening (bv. buiten): **QR uit** bij die tafel.
- Een QR-bestelling die niemand binnen 30 minuten bevestigt, vervalt; de gast ziet dat.
- Gasten geven geen naam of e-mail. Er worden geen persoonsgegevens bewaard.
- Andere verenigingen betalen € 10 per maand voor de module (Instellingen → Abonnement); in de
  proef is ze inbegrepen.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| Gast ziet "De zaak is nu gesloten" | Open de kassalade, of zet **Alleen zolang er een kassa open is** uit. |
| Gast ziet "momenteel niet beschikbaar" | QR staat uit voor de vestiging of de tafel. Kijk Verkoop → QR-bestellen. |
| Gast ziet "Deze QR-code is niet (meer) geldig" | Er werd een nieuwe code gemaakt: druk dat kaartje opnieuw af. |
| De browser van de gast waarschuwt voor een onveilige site | `APP_URL` in `.env` begint niet met `https://`. Pas aan en druk de kaartjes opnieuw af. |
| Geen knop QR aan de kassa | Herlaad de kassa. De knop verschijnt pas als QR-bestellen aan staat. |
| "Deze tafel is gesplitst: kies de rekening" | Kies bij **Aanvaarden** de juiste rekening (A of B). |

Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de bestanden van de
vorige kit (zie `docs/TERUGVALPLAN.md`).
