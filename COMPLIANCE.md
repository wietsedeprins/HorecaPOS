# Compliance — HorecaPOS (België)

> Dit document is een **technische inventaris van aandachtspunten**, geen juridisch advies.
> Regels en drempels wijzigen; alles hieronder moet vóór productiegebruik worden geverifieerd
> bij de FOD Financiën, een boekhouder/fiscalist en de officiële documentatie.
> **Status per punt: "te verifiëren"** tenzij anders vermeld.

## 1. Geregistreerd kassasysteem (GKS / SCE — "witte kassa")

Belangrijkste punt voor een Belgische horeca-kassa.

- Horecazaken die boven een omzetdrempel voor restaurant- en cateringdiensten zitten
  (historisch: > € 25.000 excl. btw per jaar, exclusief dranken) zijn verplicht een
  geregistreerd kassasysteem te gebruiken. **Drempel en uitzonderingen te verifiëren.**
- Het klassieke GKS bestaat uit: gecertificeerde kassasoftware, een **FDM** (Fiscal Data
  Module / "blackbox") die tickets ondertekent, en een **VSC** (BTW-signeerkaart) per uitbater.
  Er zijn aangekondigde/lopende hervormingen van het systeem; **de actuele technische
  vereisten (en of een nieuwe versie zonder fysieke blackbox van toepassing is) moeten
  worden opgevraagd**.
- Gevolgen voor de architectuur (vanaf nu meegenomen in ontwerp):
  - Software moet mogelijk **gecertificeerd/geregistreerd** worden door de leverancier vóór
    gebruik. Zonder certificering mag het systeem **niet als wettelijke kassa** gebruikt worden
    in een GKS-plichtige zaak.
  - Tickets, pro-forma's, trainingsmodus, terugbetalingen en annuleringen hebben strikte regels
    (o.a. elke handeling registreren; geen stille verwijderingen).
  - **Append-only** opslag van financiële gebeurtenissen; volgnummering zonder gaten; journaal.
    *Stand Sprint 3:* bestelregels zijn append-only (annuleren met reden, wie en goedkeurder),
    elke handeling staat in `POS_order_events`; volgnummer per vestiging per bedrijfsdag. Het
    financiële journaal met hashketen en de tickets volgen in Sprint 4.
  - Mogelijk een **lokale component** voor de FDM-koppeling (zelfde lokale bridge als printers,
    zie `PRINTERS.md`).
  - Registratie van werktijden van personeel kan gekoppeld zijn aan het GKS in de horeca.
  - Offline-werking moet voldoen aan de GKS-regels (wat mag zonder FDM-verbinding?).
- **Actie**: vóór Sprint 4 (afrekenen) juridisch/fiscaal advies inwinnen en de officiële
  technische specificaties van de FOD Financiën bekomen.

### Update 2026-11-23: doelgroep verenigingen (beslissing uitbater)

- HorecaPOS is **voorlopig alleen bedoeld voor verenigingen die niet btw-plichtig zijn**, en is
  **geen officiële kassa**. Er komt **geen GKS-integratie**.
- De btw-logica, de interface `FiscalDevice` en het Sprint 6-voorstel (GKS 2.0) **blijven
  bewaard**, voor het geval dit later nodig is (bv. een btw-plichtige klant).
- Nog na te gaan per vereniging: of ze echt niet btw-plichtig is (bv. vrijstelling voor kleine
  ondernemingen of voor bepaalde activiteiten van een vzw). Dat is de verantwoordelijkheid van de
  vereniging en haar boekhouder.

### Update 2026-11-21: GKS 2.0 (zie `docs/datamodel/sprint-4-voorstel.md` § 1 met bronnen)

- **GKS 2.0 is verplicht sinds 1 juli 2026** voor GKS-plichtige horecazaken; bestaande kassa's
  schakelen gefaseerd over (uiterlijk 1 juli 2027, 1 juli 2028 of 1 januari 2029, volgens de
  aankoopdatum). In GKS 2.0 berekent een **gecertificeerde FDM** de btw, verbonden met de cloud van
  de FOD Financiën; elk btw-kasticket krijgt een QR-code. **Kassasoftware én FDM moeten
  gecertificeerd zijn.**
- **Stand Sprint 4 (E1):** HorecaPOS draait in fiscale modus `none` en zet op elk ticket
  "GEEN GELDIG BTW-KASTICKET — HorecaPOS is (nog) niet GKS-gecertificeerd". De interface
  `FiscalDevice` is klaar voor een adapter naar een gecertificeerde FDM (velden `fiscal_*` op het
  ticket). Certificering is een apart traject.
- Geïmplementeerd: tickets append-only met nummering zonder gaten (verkoop, terugbetaling en
  pro forma elk een eigen reeks), creditticket met verwijzing, pro forma genummerd en in het
  journaal, Z-rapport doorlopend genummerd en onveranderlijk, financieel journaal met hashketen.
- **Uitbater (2026-11-21):** GKS-plicht "nog niet van toepassing"; te bevestigen door de boekhouder.

## 2. Btw

- Tarieven horeca (historisch): **12 %** maaltijden ter plaatse, **21 %** dranken,
  **6 %** meeneemvoeding (take-away). Wijzigingen zijn mogelijk en aangekondigd geweest.
- Ontwerp: btw-tarieven zijn **data** (tabel `POS_tax_rates` met geldigheidsperiode), geen code.
  Het toegepaste tarief en het btw-bedrag worden per ticketregel bewaard.
- **Geïmplementeerd (Sprint 2):** labels **A 21 %, B 12 %, C 6 %, D 0 %** (zelfde indeling als het
  GKS), per product een label voor ter plaatse en voor meenemen. **De tarieven en de keuze per
  product moeten door de boekhouder bevestigd worden** vóór de kassa rekent (Sprint 3–4).
- Ter plaatse vs. meenemen kan per product én per bestelling verschillen.
- Afronding: **per btw-label op ticketniveau** (E10). In GKS 2.0 berekent de FDM de btw.
- **Btw 2026:** bronnen spreken elkaar tegen over de wijzigingen per 1 maart 2026 (meeneemmaaltijden,
  niet-alcoholische dranken). **Uitbater (2026-11-21): voorlopig alle producten op label D (0 %)**
  in afwachting van de boekhouder; zie `docs/UPDATE-SPRINT-4.md` stap 3.
- **Cash-afronding** op 5 cent bij cashbetaling (kaart niet): bevestigd door de uitbater; het
  afrondingsverschil staat apart op het ticket en in het Z-rapport, de btw wordt berekend op het
  niet-afgeronde bedrag.
- **Fooien**: apart per betaling, buiten omzet en btw (uitbater: "voorlopig los van alle fiscale
  regels"); apart in X/Z-rapporten. Fiscale behandeling te bevestigen.
- Bedragen intern als gehele eurocenten.

## 3. Facturatie

- Klanten kunnen een factuur vragen (B2B). **Verplichte B2B e-facturatie via Peppol** in België
  vanaf 2026 — te verifiëren hoe dit van toepassing is op horeca-facturen en of een koppeling
  met boekhoudsoftware volstaat.
- Factuurnummering doorlopend; verplichte vermeldingen volgens het btw-wetboek.

## 4. Betalingen

- Consumenten moeten (sinds 2022) elektronisch kunnen betalen — te verifiëren voor het concrete
  geval. Integratie met betaalterminals verloopt via een PSP; kaartgegevens worden **nooit**
  door HorecaPOS verwerkt of opgeslagen (PCI DSS buiten scope houden).
- Fooien: aparte registratie (fiscale/sociale behandeling te verifiëren).
- **Stand Sprint 7:** SumUp Solo via de Cloud API. De kaart wordt alleen op de terminal gelezen;
  HorecaPOS bewaart geen kaartgegevens (PCI DSS blijft buiten scope). Kaart-terugbetalingen lopen
  via SumUp en krijgen een creditticket.

## 5. Gegevensbescherming (GDPR/AVG)

- Persoonsgegevens: personeel (naam, PIN-hash, werktijden), klanten (reservaties, facturen),
  logs (IP-adressen).
- Maatregelen: dataminimalisatie, geen persoonsgegevens in logs (redactie geïmplementeerd),
  bewaartermijnen per gegevenssoort, verwerkingsregister, recht op inzage/verwijdering
  (behalve waar fiscale bewaarplicht primeert).
- Hosting in de EU (one.com, bevestigd); **verwerkersovereenkomst met one.com nog op te vragen**
  (en later met klanten als SaaS-leverancier).
- Datalekprocedure (melding GBA binnen 72 u).

## 6. Bewaarplicht

- Boekhoudkundige stukken en kassagegevens: in principe **7 jaar** (te verifiëren, inclusief
  specifieke GKS-bewaarregels en het formaat waarin gegevens aan de fiscus voorgelegd moeten
  kunnen worden).
- Gevolg: geen fysieke verwijdering van financiële data; archivering en exportfunctie.
- De back-ups van one.com worden maar **7 dagen** bewaard: ze dekken de bewaarplicht niet.
  Eigen archivering buiten de hosting is nodig (zie `DATABASE.md` § Back-ups).
- **Sprint 8:** Beheer → Rapporten → Boekhouding & archief maakt een ZIP per maand of jaar
  (CSV + JSON + `CONTROLE.txt` met de hashketen en SHA-256 per bestand). Zolang de vorige maand
  niet gedownload is, toont Beheer een herinnering. **Bewaar elk archief buiten de hosting**
  (bv. een externe schijf én een clouddienst). Of dit formaat volstaat voor een controle door de
  fiscus, is nog te verifiëren.

## 7. Voedselinformatie

- Allergeneninformatie (EU-verordening 1169/2011) moet beschikbaar zijn voor klanten.
  Ontwerp: allergenen als gestructureerde productdata (Sprint 2).

## 8. Toegankelijkheid en taal

- Interface in het Nederlands; Frans (en eventueel Engels/Duits) voorzien via vertaalbestanden
  — relevant voor commerciële uitrol in heel België.
- Toegankelijkheid: WCAG 2.1 AA als richtlijn voor beheerschermen.

## 9. Commercieel product (later)

- Algemene voorwaarden, SLA, verwerkersovereenkomst met klanten.
- Certificering van de software per versie (indien GKS-plicht) → releasebeleid moet daarop
  afgestemd zijn (gecertificeerde versies, wijzigingsbeheer).

## Openstaande verificaties

| # | Vraag | Bij wie |
|---|---|---|
| 1 | Is de zaak GKS-plichtig? Welke versie/specificatie van het GKS is momenteel van toepassing? | Boekhouder / FOD Financiën |
| 2 | Welke certificeringsprocedure geldt voor eigen kassasoftware en wat kost ze? | FOD Financiën |
| 3 | Actuele btw-tarieven horeca en afrondingsregels | Boekhouder |
| 4 | Peppol-verplichting voor horeca-facturen | Boekhouder |
| 5 | Verwerkersovereenkomst one.com (datacenter EU: bevestigd; opvragen door opdrachtgever) | one.com |
