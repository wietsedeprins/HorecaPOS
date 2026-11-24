# Update Sprint 13 (Beheer opruimen): stappenplan

Duur: ongeveer 15 minuten. Je gegevens blijven behouden.

> **Let op: drankkaart en ledenbeheer staan na deze update UIT.** Gebruik je aan de toog de
> drankkaart (kaart met vakjes), zet ze dan meteen na de update weer aan (stap 4). Anders
> verdwijnen de drankkaart-producten en de betaling "Drankkaart" van de kassa. Er gaat niets
> verloren: alles komt terug zodra je ze aanzet.

## Wat er verandert

- **Nieuwe indeling van Beheer**: zeven tabbladen, met de onderdelen eronder.

  | Tabblad | Daaronder |
  |---|---|
  | Start | de startcontrole |
  | Verkoop | Catalogus · Zaalplan · Voorraad |
  | Cijfers | Dagafsluiting (X/Z) · Rapporten · Activiteit |
  | Vereniging | Evenementen · Kasboek · Aanwezigheden · Leden · Drankkaart en ledenprijzen |
  | Team | Personeel · Rollen |
  | Toestellen | Kassa's en schermen · Printers · Betaalterminal |
  | Instellingen | Organisatie en functies · Abonnement · Audit-log |

  - **Btw** en **naam op het ticket** staan nu bij *Instellingen → Organisatie en functies*
    (vroeger onderaan *Start*).
  - **Mijn account** (wachtwoord, PIN, tweestapsverificatie): tik bovenaan op **je naam**.
- **Functies aan/uit** (alleen de eigenaar): *Drankkaart*, *Ledenbeheer*, *Ledenprijzen*,
  *Evenementen*, *Voorraad*. Wat uit staat, verdwijnt uit Beheer en van de kassa.
- **Verwijderen** van personeel, toestellen en alles in de catalogus (producten, categorieën,
  keuzegroepen, productiezones):
  - nooit gebruikt: het wordt echt gewist;
  - al gebruikt (tickets, bestellingen, audit-log …): het wordt **verborgen**, zodat de
    rapporten blijven kloppen. Met **Toon verwijderd** zie je het terug, en met **Terughalen**
    zet je het terug.
- **Gang** bij het bestellen blijft zoals het is.

## Voorwaarde

Sprint 12 (of 12b) staat online. Controle (phpMyAdmin, tabblad SQL):

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
```

Verwacht nu: **29**.

## Wat je nodig hebt

- De update-kit:
  - `horecapos-release-….zip`;
  - `14-migraties-sprint-13.sql`.
- phpMyAdmin en Cyberduck.

---

## Deel A: de update

### Stap 1: Back-up
phpMyAdmin → je database → **Exporteren** → *Snel*, *SQL* → **Starten**.

### Stap 2: Database
phpMyAdmin → **Importeren** → `14-migraties-sprint-13.sql` → **Starten**. Controle:

```sql
SELECT COUNT(*) FROM POS_schema_migrations;
SELECT name, feature_tokens, feature_members, member_prices_enabled, feature_events, feature_stock FROM POS_organizations;
```

Verwacht: **30**, en per vereniging drankkaart en ledenbeheer **0**, evenementen en voorraad
**1** (ledenprijzen blijft zoals het was).

### Stap 3: Bestanden
Pak de release-zip uit. Upload met Cyberduck **alleen** de mappen `app`, `config`,
`database`, `docs`, `public`, `resources`, `scripts`, `vendor` (kies **Overschrijven**).
**Niet**: `.env` en `storage`.

### Stap 4: Functies instellen
Meld je aan in Beheer → **Instellingen** → **Organisatie en functies** → onderaan *Functies*.
Vink aan wat je gebruikt (bv. **Drankkaart**) → **Functies bewaren**.

Daarna: **herlaad de kassa op elk toestel**.

---

## Deel B: controleren

1. Beheer toont bovenaan de zeven tabbladen. Tik op **Verkoop**: je ziet Catalogus, Zaalplan
   en (als voorraad aan staat) Voorraad.
2. Tik bovenaan op **je naam**: *Mijn account* opent.
3. Aan de kassa: bestel een pils en reken af zoals altijd. Staat de drankkaart aan, dan zie je
   bij het afrekenen weer **Drankkaart**.
4. Iets proberen te verwijderen (bv. een testproduct dat nooit verkocht werd): **Verkoop →
   Catalogus** → **Verwijderen**. De melding zegt of het *gewist* of *verborgen* werd.

## Als er iets misgaat

| Probleem | Oplossing |
|---|---|
| Import stopt met een fout | Niets doen. Stuur de foutmelding (geen wachtwoorden). De back-up is je vangnet. |
| De drankkaart is weg van de kassa | Stap 4: zet *Drankkaart* aan en herlaad de kassa. |
| Een tabblad ontbreekt | Je ziet alleen wat je rol mag. *Voorraad* verdwijnt ook als die functie uit staat. Herlaad Beheer (stap 3 opnieuw als het blijft). |
| "… staat uit (Beheer → Instellingen → Functies)" | Die functie staat uit. De eigenaar zet ze aan in stap 4. |
| Iemand per ongeluk verwijderd | Vink **Toon verwijderd** aan en kies **Terughalen**. Was die persoon nooit gebruikt, dan is ze echt gewist: maak ze opnieuw aan. |

Terug naar de vorige versie: zet de back-up van stap 1 terug en upload de bestanden van de
vorige kit (zie `docs/TERUGVALPLAN.md`).
