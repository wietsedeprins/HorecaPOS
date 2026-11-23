# Sprint 8: rapportage, boekhoudexport, archief en voorraad: voorstel

Status: **goedgekeurd (2026-11-23)**: I1–I14, met twee aanpassingen van de uitbater:
- **voorraad voor alle producten** (I10 aangepast);
- **nieuw onderdeel E "Activiteit"**: opzoeken wie wat ingaf, bv. wie welke tafel bediende.

Boekhoudexport: het algemene dagboek (I6).

## 1. Wat er nu is

- **X- en Z-rapport per bedrijfsdag**, de Z-rapporten ook als CSV, plus tickets zoeken en het
  journaal controleren (Sprint 4).
- Alle gegevens voor rapporten liggen al vast. Elke ticketregel heeft:
  - product, variant, aantal, bedrag, korting en btw-label (momentopname);
  - via de bestelregel de link naar product en categorie.

  Elk ticket heeft tijdstip, medewerker, toestel en betalingen (met fooi en terminal).
- **Rapporten (onderdeel A) en export (onderdeel B) hebben geen nieuwe tabellen nodig.** Alleen
  de voorraad (onderdeel D) wel.

## 2. Onderdelen

### A. Rapporten in Beheer (tabblad "Rapporten")
Periode kiezen: vandaag, gisteren, deze week, vorige week, deze maand, vorige maand, of
van–tot. Altijd per **bedrijfsdag** (met het wisseluur van de vestiging), zoals het Z-rapport.

| Rapport | Inhoud |
|---|---|
| **Overzicht** | Omzet, aantal tickets, gemiddeld ticket, kortingen, terugbetalingen, fooien, cash-afronding. Elk cijfer met de vergelijking met de vorige periode van dezelfde lengte |
| **Producten** | Per product (en variant): aantal, omzet, aandeel. Sorteren op aantal of omzet. Per categorie samengevat |
| **Tijd** | Omzet en tickets per uur van de dag en per weekdag (staafgrafiek) |
| **Personeel** | Per medewerker: tickets, omzet, fooien, kortingen, annuleringen (aantal en bedrag), terugbetalingen |
| **Betalingen** | Per betaalwijze; kaart opgesplitst in *terminal (SumUp)* en *manueel*; terminalbetalingen zonder ticket |
| **Btw** | Per btw-label: maatstaf, btw, totaal (verkoop min terugbetaling) |

Elk rapport is te downloaden als **CSV** (scheidingsteken `;`, decimale komma, UTF-8 met BOM,
zodat Excel het goed opent).

### B. Export voor de boekhouding
- **Dagboek per bedrijfsdag** (CSV/Excel): één regel per dag, met:
  - omzet per btw-label (maatstaf en btw);
  - ontvangsten per betaalwijze, fooien, afronding;
  - terugbetalingen;
  - Z-nummer.

  Dat is het gebruikelijke formaat om een kassa in te boeken.
- **Detailexport**: alle tickets en regels van de periode.
- Een rechtstreekse koppeling met een boekhoudpakket (Exact, Octopus, Yuki, …) **nog niet**. Eerst
  vragen welk formaat je boekhouder wil (§ 5).

### C. Archief voor de bewaarplicht (7 jaar)
- **ZIP per maand of jaar**, te downloaden in Beheer, met:
  - tickets, ticketregels, btw, betalingen;
  - Z-rapporten;
  - het financiële journaal met de hashketen;
  - kasbewegingen en terminalbetalingen;

  telkens als CSV én JSON, plus `LEESMIJ.txt` en `CONTROLE.txt`. `CONTROLE.txt` bevat de
  SHA-256 van elk bestand en de uitslag van de journaalcontrole bij het maken.
- Bewaar die ZIP zelf **buiten one.com** (bv. cloudopslag en een usb-stick). De back-ups van
  one.com blijven maar 7 dagen.
- Een **herinnering** in Beheer als de vorige maand nog niet gedownload werd.

### D. Eenvoudige voorraad (alleen voor producten die je aanduidt)
- Per product een vinkje **"Voorraad bijhouden"**, met eenheid en minimum.
- Een verkochte (en verstuurde) regel **telt automatisch af**; een annulering telt terug op.
- **Levering** en **telling** ingeven in Beheer. Een telling zet de voorraad op het getelde
  aantal en bewaart het verschil.
- **Melding** in Beheer en op de kassa als de voorraad onder het minimum zakt.
- Optioneel per product: **automatisch uitverkocht bij 0**.
- Alles **append-only** (bewegingen); de stand is de som.

### E. Activiteit: wie deed wat (nieuw, op vraag van de uitbater)
- **Zoeken** op periode, medewerker, tafel, toestel en soort handeling. Soorten:
  - tafel geopend;
  - versturen;
  - regel geannuleerd;
  - bestelling geannuleerd;
  - verplaatst;
  - samengevoegd;
  - afgerekend;
  - terugbetaald;
  - korting;
  - lade;
  - terminal.
- **Per tafel (bestelling)**: een tijdlijn van alles wat er gebeurde. Per regel zie je wie hem
  verstuurde en wie annuleerde, met reden en goedkeurder.
- **"Wie bediende welke tafel"**: per bestelling de tafel, geopend door, wie er iets op zette,
  afgerekend door, totaal en duur.
- Bronnen: de bestaande gebeurtenissen (`POS_order_events`), verzendingen, regels, tickets en
  de audit-log. Er is **geen nieuwe tabel** nodig, wel een index op tijd.
- Recht: `reports.view` (eigenaar, manager), want het toont gegevens over personeel.

## 3. Datamodel (alleen voor D)

- `POS_stock_items`:
  - per vestiging en product: `tracked`, eenheid, minimum, automatisch uitverkocht;
  - de stand als som (snel te lezen, bijgewerkt in dezelfde transactie als de beweging).
- `POS_stock_movements` (append-only):
  - soort verkoop, annulering, levering, telling of correctie;
  - aantal (+/−), stand na, reden;
  - wie en welk toestel;
  - verwijzing naar de bestelregel of de levering.
- Recht `stock.manage` (eigenaar, manager); `reports.view` bestaat al voor rapporten en export.

Rapporten en het archief lezen de bestaande tabellen; daarvoor verandert de database niet. Om de
rapporten snel te houden, komen er wel twee indexen bij: op de uitgiftetijd en op de
bedrijfsdag van de tickets.

## 4. Beslissingen

| # | Vraag | Aanbeveling | Alternatief |
|---|---|---|---|
| I1 | Periode | **Per bedrijfsdag** (wisseluur), zoals Z | Per kalenderdag |
| I2 | Welke tickets tellen | **Verkoop min terugbetaling**; pro forma niet | Alleen verkoop |
| I3 | Vergelijking | **Met de vorige periode van dezelfde lengte** | Geen vergelijking |
| I4 | Grafieken | **Eenvoudige staafgrafieken in SVG, zonder externe bibliotheek** | Alleen tabellen |
| I5 | CSV-formaat | **`;`, decimale komma, UTF-8 met BOM** (Excel België) | `,` en punt |
| I6 | Boekhoudexport | **Dagboek per bedrijfsdag + detailexport**; een koppeling met een pakket later | Meteen een pakket kiezen |
| I7 | Archief | **ZIP per maand (en per jaar) met CSV + JSON + controlebestand**, te downloaden door wie `reports.view` heeft | Alleen CSV |
| I8 | Archiefherinnering | **Melding in Beheer als de vorige maand nog niet gedownload is** | Geen |
| I9 | Zware rapporten | **Max. 13 maanden per opvraging; archief per maand of jaar met een begrensde duur** (4 PHP-processen op de hosting) | Onbeperkt |
| I10 | Voorraad: welke producten | ~~Alleen aangevinkte producten~~ → **alle producten** (uitbater). Voorraad mag negatief worden (nog niet geteld); een melding alleen bij producten met een minimum | — |
| I11 | Voorraad: wanneer aftrekken | **Bij versturen** (de bestelling gaat naar bar of keuken); bij annuleren terug | Bij afrekenen |
| I12 | Voorraad: varianten | **Per product, met een factor per variant** (bv. fles = 1, glas = 0,2 fles), standaard 1 | Elke variant apart |
| I13 | Automatisch uitverkocht | **Per product instelbaar, standaard uit** | Altijd |
| I14 | Rechten | **`reports.view` voor rapporten, export en archief; nieuw `stock.manage` voor de voorraad** | Alles onder `reports.view` |

## 5. Vragen aan jou

1. Akkoord met I1–I14? Of onderdeel D (voorraad) nu nog niet?
2. Welk **boekhoudpakket** gebruikt je boekhouder, en wil die een specifiek bestand? Zonder
   antwoord bouw ik het algemene dagboek (CSV/Excel).
3. **Voorraad**: voor welke producten? Bv. alleen wijnflessen en vaten, of ook frisdrank per
   flesje?
4. Mis je een rapport?

## 6. Wat ik test

- Rapporten tegen zelf berekende verwachtingen, met:
  - verkopen, kortingen, terugbetalingen, fooien en cash-afronding;
  - over meerdere bedrijfsdagen, met het wisseluur;
  - bedragen die exact moeten aansluiten op de Z-rapporten van dezelfde dagen.
- CSV: opent correct (BOM, `;`, komma) en is in Excel te lezen.
- Archief:
  - de ZIP bevat alle bestanden;
  - de controlegetallen kloppen;
  - een gewijzigde rij valt op bij de journaalcontrole.
- Voorraad:
  - aftrekken bij versturen, terugzetten bij annuleren;
  - varianten met factor;
  - telling en levering;
  - automatisch uitverkocht;
  - gelijktijdige verkoop op twee toestellen.
- Upgradepad vanaf Sprint 7, en end-to-end in de browser.
