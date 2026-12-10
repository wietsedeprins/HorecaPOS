# Sprint 21: kassa zonder internet — voorstel

Status: **goedgekeurd (2026-12-10)** en **opgeleverd** (21A en 21B, nog niet live), in twee delen. Antwoorden:
1. **(b)** offline wisselen met PIN voor wie de laatste 24 uur op dit toestel aanmeldde (niet
   eigenaars en managers);
2. **Cash en Kaart (manueel)**;
3. de dagafsluiting **waarschuwt**; laat doorgestuurde verkopen gaan naar de volgende dag;
4. keuken: **voorstel** (roep af; bij doorsturen alleen de laatste 15 minuten naar de keuken);
5. **twee delen**: 21A en 21B.

## Het probleem

Het terugvalplan zegt nu: "Zonder internet kan de kassa niet bestellen of afrekenen." Op een fuif,
in een feesttent of in een zaal met slechte wifi is dat het grootste risico: dan valt alles terug
op papier en moet achteraf alles opnieuw ingegeven worden.

## Doel

Valt de verbinding weg, dan kan een kassa die al open stond **verder bestellen en cash afrekenen**.
Zodra de verbinding terug is, stuurt het toestel alles één keer door. Niets gaat verloren, niets
telt dubbel, en het geld dat ontvangen is, staat altijd in de cijfers.

Dit is technisch de zwaarste sprint tot nu toe. Daarom eerst dit voorstel.

---

## Wat er nu al is (en helpt)

- Een bestelling en een verzending krijgen hun nummer (UUID) **op het toestel**, en de server
  verwerkt dezelfde verzending nooit twee keer (`batch_uuid`).
- Een afrekening heeft ook een nummer van het toestel (`ticket_uuid`); een tweede poging geeft
  hetzelfde ticket.
- Het kasticket wordt al in de browser opgemaakt (`receipt.js`).

## Wat nu alleen online kan

| Onderdeel | Waarom server | Wat het voorstel ermee doet |
|---|---|---|
| De kassapagina laden | Er is geen offline-opslag van de pagina | **Service worker**: de kassa (pagina, scripts, stijl, iconen) blijft op het toestel en opent ook zonder internet |
| Catalogus, prijzen, tafels | Bij elke start opgehaald | Laatste versie op het toestel bewaard (IndexedDB) en gebruikt zolang er geen verbinding is |
| Aanmelden met PIN | De PIN wordt op de server gecontroleerd | Zie vraag 1 |
| Afrekenen | Verwijst naar regels met een nummer van de server | Nieuwe manier: bestelling + regels + betaling samen doorsturen ("offline verkoop") |
| Ticketnummer en journaal | Doorlopende nummering en hashketen per vestiging | Het toestel drukt een **voorlopig nummer** (bv. `T2-0007`); het echte ticketnummer komt bij het doorsturen. Beide blijven bewaard |
| Keukenbon en keukenscherm | Printers en keukenscherm lezen bij de server | Zie vraag 4 |
| Kaart via de terminal, QR-bestellen, drankkaart, leden, terugbetalen, X/Z | Hebben de server of de betaalprovider nodig | **Blijven online.** Zonder verbinding grijs met de uitleg waarom |

## Hoe het werkt (voor de gebruiker)

1. De verbinding valt weg. Bovenaan verschijnt een oranje balk: **"Geen verbinding: je werkt
   offline. 0 verkopen wachten."**
2. Bestellen gaat gewoon verder: op een nieuwe tafel, aan de toog, of op een tafel die al open
   stond op dit toestel.
3. Afrekenen: **Cash** of **Kaart (manueel)**, met de reden "offline" ingevuld (de klant betaalt
   met de SumUp-app of de losse terminal, zoals in het terugvalplan).
4. Het ticket toont het voorlopige nummer en "offline".
5. De verbinding komt terug: de balk wordt groen, **"7 verkopen doorgestuurd"**. Het toestel stuurt
   ze in de volgorde waarin ze gebeurden.
6. Lukt er één niet (zie "Conflicten"), dan blijft die in een lijst op het toestel én in Beheer
   staan tot een manager ze bekijkt. Ontvangen geld gaat nooit verloren.

## Conflicten en hoe ze opgelost worden

| Situatie | Oplossing (voorstel) |
|---|---|
| Twee toestellen bestellen offline op **dezelfde tafel** | Elk toestel heeft zijn eigen rekening. Bij het doorsturen wordt de tweede een **aparte rekening op die tafel** (zoals tafel 5A/5B, Sprint 14). Niets wordt samengevoegd zonder dat iemand het vraagt. |
| Een tafel was al open (van vóór de storing) en een **ander toestel** heeft er intussen online iets aan gedaan | De offline regels worden een aparte rekening op die tafel als de oorspronkelijke al afgesloten is; anders worden ze gewoon toegevoegd. |
| Een tafel wordt offline afgerekend, maar dezelfde regels werden **intussen online betaald** | De betaling wordt toch geboekt (het geld is ontvangen). Het ticket krijgt de markering **"mogelijk dubbel betaald"** en verschijnt in Beheer → Cijfers → *Offline verkopen*, waar een manager kan terugbetalen. |
| De **prijs is intussen gewijzigd** | Het ticket houdt de prijs die de klant betaalde. Beheer toont het verschil. |
| Een product is intussen **verwijderd of uitverkocht** | Wordt gewoon geboekt (het is verkocht). |
| De **dag is al afgesloten** (Z-rapport) voor de offline verkopen binnen zijn | Zie vraag 3. |
| De **kassalade** van het toestel is intussen gesloten | Cash gaat naar de volgende lade van dit toestel; is er geen, dan in een aparte regel "offline cash" in de dagafsluiting. |
| Het personeelslid is **gedeactiveerd** in de tussentijd | Wordt geboekt (gebeurd is gebeurd), met de markering *medewerker niet actief* in Beheer. Een personeelslid dat helemaal niet (meer) bestaat: geweigerd en bewaard voor manueel boeken. |
| Het toestel is **ontkoppeld** in de tussentijd | *Correctie na goedkeuring:* een ontkoppeld toestel kan zich niet meer aanmelden bij de server, dus het kan niets doorsturen. De verkopen blijven op het toestel staan (zichtbaar in de wachtrij) en moeten met de hand geboekt worden. Ontkoppel een toestel dus pas als de wachtrij leeg is. |
| Er is bij het doorsturen niemand aangemeld op het toestel | Het doorsturen wacht tot iemand zich met PIN aanmeldt (zoals elke andere kassa-actie). Wie alleen het toestel heeft maar geen PIN kent, kan zo niets op naam van een ander boeken. |

## Grenzen (veiligheid)

- Offline werken kan **hoogstens 12 uur** na de laatste verbinding. Daarna moet het toestel eerst
  weer online.
- Hoogstens **500 offline verkopen** per toestel tot ze doorgestuurd zijn.
- Op het toestel staan geen persoonsgegevens van leden: ledenprijzen en de drankkaart blijven
  online.
- De gegevens op het toestel zijn niet versleuteld (dat kan een browser niet betrouwbaar). Ze
  bevatten alleen bestellingen en betalingen van die avond, en ze worden gewist zodra ze
  doorgestuurd zijn.
- De server controleert bij het doorsturen alles opnieuw: dat het toestel gekoppeld was, dat het
  personeelslid mocht afrekenen, dat de bedragen kloppen met de regels. Een vervalst bedrag wordt
  niet geweigerd (het geld is wat het is) maar wel **gemarkeerd**.
- Het doorsturen gebruikt dezelfde toestelkoppeling en CSRF-bescherming als de rest van de kassa.

## Wat er technisch bijkomt

- **Service worker** (`public/sw.js`): bewaart de kassa-bestanden; alleen voor `/kassa`. De CSP
  blijft strikt (`worker-src 'self'`).
- **Opslag op het toestel** (IndexedDB): catalogus, tafels, open bestellingen van dit toestel, en
  de wachtrij van offline verkopen.
- **Nieuwe API** `POST /api/v1/pos/offline` met een pakket per verkoop: bestelling (UUID),
  regels (product, variant, opties, prijs zoals aangerekend), betaling, tijdstip, personeelslid,
  voorlopig nummer. Idempotent op `ticket_uuid`.
- **Migratie**: bij `POS_tickets` de kolommen `offline_ref` (voorlopig nummer), `sold_at`
  (wanneer het echt gebeurde) en `offline_flags`; een kleine tabel `POS_offline_issues` voor de
  markeringen die een manager moet bekijken.
- **Beheer** → Cijfers → *Offline verkopen*: lijst met markeringen, en per toestel wanneer het
  laatst offline was.
- **Dagafsluiting**: waarschuwt als een toestel nog verkopen heeft die niet doorgestuurd zijn
  (het toestel meldt dat bij elke verbinding).

## Testen

- PHPUnit: elk conflict hierboven, twee keer hetzelfde pakket, volgorde, vervalste bedragen,
  dag gesloten, lade gesloten, ontkoppeld toestel, journaal blijft een geldige keten.
- Playwright: de verbinding van de browser afsluiten (Playwright `setOffline`), de kassa
  herladen, bestellen en afrekenen, verbinding terug, controleren dat alles één keer in de
  rapporten staat. Ook met twee toestellen op dezelfde tafel.
- Niet te testen in deze omgeving: echte slechte wifi in een feesttent, oudere gsm's met weinig
  opslag, en Safari op iPhone (Playwright test Chromium). Safari kan opgeslagen gegevens wissen
  als de kassa lang niet gebruikt is; daarom de grens van 12 uur.

## Wat er niet in zit

- Kaartbetaling via de gekoppelde terminal zonder internet: de terminal zelf heeft internet nodig.
- Het keukenscherm offline laten werken: zie vraag 4.
- Twee kassa's die offline rechtstreeks met elkaar praten (zonder server): te complex voor nu.

## Grootte

Groot: ongeveer twee keer een gewone sprint. Voorstel om het in twee delen op te leveren, elk
apart getest en met een eigen kit:
- **21A**: de kassa opent zonder internet, bestellen en cash/kaart-manueel afrekenen, doorsturen,
  conflicten, Beheer → Offline verkopen.
- **21B**: PIN-wissel offline (vraag 1), keuken (vraag 4), waarschuwing bij de dagafsluiting
  (vraag 3), handleiding en terugvalplan aanpassen.

---

## Vragen

1. **Personeel wisselen zonder internet.** De PIN wordt nu op de server gecontroleerd.
   - **(a)** Alleen wie al aangemeld was, kan verder. Vergrendelt de kassa, dan moet je wachten
     op de verbinding. Veiligst, maar lastig als meerdere vrijwilligers één toestel delen.
   - **(b)** *(voorstel)* Wie de laatste 24 uur op **dit toestel** aanmeldde, kan offline wisselen
     met zijn PIN. Het toestel bewaart daarvoor een afgeleide van de PIN (niet de PIN zelf).
     Eigenaars en managers niet: die blijven online. Risico: wie het toestel steelt én de opslag
     uitleest, kan een PIN van 4 cijfers raden. Die persoon heeft dan wel al het toestel.
2. **Betaalwijzen offline**: alleen **Cash**, of *(voorstel)* **Cash en Kaart (manueel)**?
3. **Offline verkopen die pas na het Z-rapport binnenkomen.**
   - *(voorstel)* De dagafsluiting **waarschuwt** zolang een toestel nog verkopen heeft die niet
     doorgestuurd zijn. Sluit je toch af, dan komen ze bij de volgende bedrijfsdag, met hun echte
     tijdstip en de markering "laat doorgestuurd".
   - Of: de dagafsluiting **weigert** tot alles doorgestuurd is (kan een avond blokkeren als een
     toestel kwijt is).
4. **Keuken tijdens een storing**: offline bestellingen bereiken het keukenscherm en de printer
   niet.
   - *(voorstel)* De kassa toont "Geen verbinding: roep de bestelling af" bij elke verzending. Bij
     het doorsturen gaan alleen bestellingen van de laatste **15 minuten** nog naar de keuken; oudere
     worden als geserveerd geboekt (anders komt er een stapel oude bonnen uit).
   - Of: alles alsnog naar de keuken sturen.
5. **In twee delen (21A, 21B)** of alles in één keer?
