# Module Kiosk: voorstel

> **Status:** Sprint 25 (Kiosk A) en Sprint 26 (Kiosk B: QR-betaling, talen, menu's, suggesties,
> papiersensor) zijn gebouwd; zie `docs/KIOSK.md`.

Een zuil met een groot aanraakscherm waar de klant zelf bestelt en betaalt. De bestelling gaat
naar keuken en bar zoals een kassabestelling, en de klant krijgt een bon met afhaalnummer.
Het is een betalende module, aangerekend per kiosk per maand.

## Gekozen (antwoorden van de uitbater)

| Vraag | Antwoord |
|---|---|
| Doel | Zelf bestellen **en** betalen aan de kiosk |
| Betalen | **Betaalterminal** naast het scherm, en **QR-code op het scherm** (betalen met de gsm) |
| Aanrekenen | **Per kiosk per maand** |
| Scherm en Pi | Voorstel gevraagd; waarschijnlijk **27"** |
| Na betalen | **Bon met afhaalnummer** uit een bonprinter aan de kiosk |
| Bestelling | Naar keukenscherm en printers, zoals een kassabestelling |
| Ter plaatse / meenemen | **Altijd vragen** |
| Talen | **Nederlands, Frans en Engels** |
| Kaart | Dezelfde kaart als de kassa met een vinkje "op de kiosk", plus **foto's** en **suggesties** ("Maak er een menu van?") |
| Alcohol | **Niet op de kiosk** (er is geen leeftijdscontrole); alcohol bestel je aan de toog |
| Menu's | **Echte menu's met een eigen prijs**, ook aan de kassa |
| QR-betaling | Er is **nog geen Mollie-account**: bouwen en testen met een testsleutel van Mollie |
| Toestel | **Raspberry Pi 5** met een 27"-aanraakscherm |

## 1. Voor de klant

1. **Wachtscherm**: grote foto of tekst van de zaak, "Tik om te bestellen", en de knoppen
   NL · FR · EN.
2. **Ter plaatse of meenemen?** Twee grote knoppen.
3. **Kaart**: categorieën links of bovenaan, en artikels als tegels met foto, naam en prijs.
   - Tik op een artikel: aantal, keuzes (bv. bakwijze, saus) en allergenen.
   - Daarna eventueel een **suggestie**: "Maak er een menu van? + frietjes en drank voor € 4,00",
     of "Nog een saus erbij?".
4. **Mandje**: overzicht, aantallen aanpassen, verwijderen, totaal.
5. **Betalen**: "Met kaart (terminal)" of "Met je gsm (QR)".
   - **Kaart**: "Volg de instructies op de terminal". Het bedrag staat al op de terminal.
   - **QR**: een QR-code op het scherm. De klant scant ze met een bank-app of Payconiq by
     Bancontact. Het scherm wacht tot de betaling binnen is.
6. **Klaar**: "Bedankt! Je nummer is **27**." De bon met het nummer komt uit de printer, en na
   10 seconden toont de kiosk weer het wachtscherm.
7. **Niets meer gedaan?** Na 60 s zonder tikken vraagt de kiosk "Ben je er nog?". Na nog 15 s
   wist hij het mandje en toont hij het wachtscherm.

Toegankelijkheid: grote knoppen, hoog contrast, en de belangrijkste knoppen onderaan het scherm,
zodat ook kleinere mensen of rolstoelgebruikers erbij kunnen.

## 2. Voor de zaak (Beheer)

- **Toestellen → nieuw toestel van het type "Kiosk"**: koppelen met een koppelcode, zoals een
  kassa. Per kiosk stel je in:
  - de betaalterminal die naast de kiosk staat;
  - de bonprinter voor de klantenbon;
  - welke betaalwijzen getoond worden (kaart, QR of beide).
- **Catalogus**: per artikel een vinkje **bevat alcohol**. Zo'n artikel komt **nooit** op de
  kiosk, ook niet als iemand het vinkje "op de kiosk" aanzet, en ook niet als onderdeel van een
  menu. Bij het invoeren van de module zet de eigenaar dit vinkje bij de dranken; de kiosk toont
  tot dan alleen wat expliciet "op de kiosk" staat (standaard uit).
- **Catalogus**: per artikel een vinkje **op de kiosk**, een **foto**, en optioneel een vertaling
  van naam en beschrijving in het Frans en Engels. Zonder vertaling toont de kiosk de
  Nederlandse naam.
- **Suggesties**: per artikel "stel ook voor: …". Twee soorten:
  - een losse **extra** aan de gewone prijs (saus, extra kaas);
  - een **menu**: een vaste combinatie met een eigen prijs (burger + frietjes + drank). Op de
    kassa en in de rapporten zie je de onderdelen, met de korting van het menu verdeeld over
    die onderdelen.
- **Kiosk aan of uit**: per kiosk "tijdelijk gesloten". Een sluitingsuur volgt de openingsuren
  van de vestiging.
- **Een artikel is op**: als je het aan de kassa als "niet beschikbaar" markeert, verdwijnt het
  ook van de kiosk.

## 3. Betalen en wat er misloopt

Er staat niemand bij de kiosk. Daarom is de volgorde: **eerst betaald, dan pas naar de keuken**.

1. De kiosk stuurt het mandje naar de server. De **server** berekent de prijzen (nooit de kiosk)
   en bewaart een "kiosk-bestelling in afwachting van betaling".
2. De betaling start:
   - **Terminal**: hergebruikt de bestaande koppeling met SumUp, Mollie en de oefenterminal.
   - **QR**: een betaling bij **Mollie** met Bancontact. Mollie geeft de QR-code terug, en meldt
     met een webhook wanneer de betaling binnen is. Dat werkt alleen als de zaak een eigen
     Mollie-account heeft. Wie alleen SumUp heeft, ziet de QR-knop niet.
     - Er is nog geen account. Gebouwd en getest wordt met een nagebootste Mollie in de tests, en
       daarna met een **testsleutel** van Mollie (`test_…`). Die geeft echte QR-codes, maar er
       gaat geen geld over.
3. Is de betaling gelukt, dan doet de server in één transactie:
   - de bestelling naar keuken en bar sturen (bonnen en keukenscherm);
   - het ticket uitgeven met de kaartbetaling;
   - de klantenbon met afhaalnummer aanmaken.

   Dit is veilig om opnieuw te proberen. Een uniek kenmerk per kiosk-bestelling zorgt dat niets
   dubbel gebeurt, ook als de kiosk het opnieuw vraagt.

Wat er kan mislopen:

| Situatie | Wat er gebeurt |
|---|---|
| Kiosk valt uit **na** een gelukte betaling | De server werkt de bestelling elke minuut zelf af (cron). De bon komt alsnog uit de printer. |
| Betaling geweigerd of geannuleerd | "Betaling niet gelukt", met de keuze opnieuw proberen of annuleren. Er gaat niets naar de keuken. |
| Klant betaalt en loopt weg zonder bon | De bestelling gaat gewoon door. Het nummer staat ook op het keukenscherm en in Beheer. |
| Bonprinter zonder papier | De kiosk toont het nummer groot op het scherm en meldt de printer in Beheer. Ze gaat niet dicht. |
| Geen internet | De kiosk sluit zichzelf ("Bestel aan de toog"). Zonder server kan niet veilig betaald worden; de offline-modus van de kassa is niet voor de kiosk. |
| Terugbetalen | Altijd aan de kassa door een manager (bestaande creditticket en terugbetalen op de kaart). Nooit aan de kiosk. |

## 4. Bon, afhaalnummer en keuken

- **Afhaalnummer**: het bestaande bestelnummer van de dag (#1, #2, …). Kassa en kiosk gebruiken
  dezelfde reeks, zodat er nooit twee keer hetzelfde nummer is.
- **Klantenbon**: groot nummer, ter plaatse of meenemen, de artikels, het totaal en de
  betaalwijze.
- **Keuken en bar**: dezelfde bonnen en hetzelfde keukenscherm als nu, met "KIOSK" en "MEENEMEN"
  er duidelijk op.
- Een **afhaalscherm** met "in voorbereiding" en "klaar" maakt geen deel uit van dit voorstel,
  maar kan later. Het keukenscherm kent "klaar" al.

## 5. Ter plaatse of meenemen

De keuze komt op de bestelling (`service_mode` bestaat al: `eat_in` of `take_away`). De
catalogus kent al per artikel een btw-label voor ter plaatse en voor meenemen.

HorecaPOS richt zich nu op verenigingen zonder btw-plicht (zie `COMPLIANCE.md`). De keuze telt
daarom vooral voor de keuken ("MEENEMEN") en de rapporten. Voor een zaak die wel btw-plichtig
is, kloppen de tarieven al.

## 6. Talen

- De vaste teksten op de kiosk komen in het Nederlands, Frans en Engels, uit een eigen vertaalbestand.
- Artikels en categorieën krijgen een optionele vertaling in Beheer, met het Nederlands als
  terugval.
- De klant kiest de taal op het wachtscherm. Na elke bestelling gaat de kiosk terug naar het
  Nederlands, of naar een standaardtaal die je per kiosk instelt.
- Bonnen en keukenbonnen blijven in het Nederlands, voor het personeel.

## 7. Aanrekening: per kiosk per maand

- Prijs per kiosk, in te stellen in Platformbeheer: een standaard uit `.env`
  (`SAAS_KIOSK_PRICE_CENTS`), en per zaak aan te passen of gratis te geven, zoals bij de QR-module.
- Er wordt geteld hoeveel **gekoppelde, niet ingetrokken** kiosken de zaak heeft. Het
  Mollie-maandbedrag past zich aan vanaf de volgende betaling (zoals nu bij vestigingen en de
  QR-module), met een eigen regel op de factuur ("Kiosk × 2").
- Tijdens de proefperiode werkt de kiosk gratis. Is er niet betaald, dan sluit de kiosk ("Bestel
  aan de toog"), maar kassa en rapporten blijven werken.
- Een kiosk toevoegen vraagt een bevestiging aan de eigenaar, met de prijs erbij.

## 8. Hardware (advies)

| Onderdeel | Advies | Waarom |
|---|---|---|
| Computer | **Raspberry Pi 5, 4 GB**, officiële voeding van 27 W, actieve koeler | Snel genoeg voor de kiosk in Chromium op 1080p |
| Opslag | Een goede microSD van het type "High Endurance", of een NVMe-SSD met een M.2-HAT | Een kiosk draait elke dag uren; een gewone SD-kaart slijt |
| Scherm | **27" aanraakscherm met USB-aanraking (PCAP, 10 punten), 1920×1080**, VESA-bevestiging, **staand** | USB-aanraking werkt zonder stuurprogramma. Kies **geen 4K**: dat is zwaar voor de Pi en niet nodig. |
| Zuil | Vloerstatief of muurbeugel (VESA), met plaats voor de Pi en de printer erin | Kabels en Pi uit het zicht en uit handbereik |
| Bonprinter | Netwerk-bonprinter met **Server Direct Print** (bv. Epson TM-m30III), of een andere via de print-bridge op dezelfde Pi | Werkt al met HorecaPOS (`PRINTERS.md`) |
| Betaalterminal | SumUp Solo of een Mollie-terminal | Al gekoppeld in HorecaPOS |
| Netwerk | Liefst een **kabel**; anders goede wifi bij de zuil | Betalen vraagt een stabiele verbinding |

Gekozen: de Pi. Een "alles-in-één" scherm met Android of Windows kan later ook, want de kiosk is
gewoon een webpagina.

**Installatie op de Pi** (een script `scripts/kiosk-pi-setup.sh`, zoals `pi-setup.sh` voor de
print-bridge):
- Raspberry Pi OS (Bookworm) met Chromium in **kioskmodus** op `https://<zaak>/kiosk`;
- het scherm staand, geen screensaver, geen muispijl, en geen rechtermuisknop of toetscombinaties;
- start vanzelf na stroomuitval, en herlaadt de pagina vanzelf als ze vastloopt;
- een eigen gebruiker zonder wachtwoord. Het script vraagt of bewaart geen wachtwoorden of
  sleutels: de kiosk koppelt zich met een koppelcode op het scherm zelf;
- optioneel de print-bridge op dezelfde Pi.

## 9. Veiligheid

- Een kiosk is een **toestel zonder medewerker**. Hij kan alleen de kaart lezen, een
  kiosk-bestelling aanmaken, betalen en zijn eigen status lezen. Hij kan geen tafels openen,
  geen rapporten zien, geen korting geven en niet terugbetalen.
- Elke kiosk krijgt automatisch een technische medewerker "Kiosk <naam>", zonder PIN en zonder
  aanmelden. Zo blijven journaal en audit volledig: wie verkocht, op welk toestel.
- De prijzen komen altijd van de server. Een gewijzigde pagina op de kiosk kan dus geen andere
  prijs doorgeven.
- Een gestolen of verdachte kiosk trek je in, zoals elk toestel.
- Een grens per kiosk: hoogstens een paar lopende betalingen tegelijk, en een maximumbedrag per
  bestelling, in te stellen (standaard € 150).

## 10. Opsplitsing in sprints

**Sprint 25: Kiosk A, bestellen en betalen met de terminal**
- toesteltype `kiosk` met de technische medewerker, en kioskinstellingen per toestel;
- vinkjes "op de kiosk" en "bevat alcohol" en foto's in de catalogus; alcohol nooit op de kiosk;
- de kioskpagina met wachtscherm, ter plaatse of meenemen, kaart, mandje, betalen met de
  terminal, nummer en klantenbon;
- de afwerking op de server, met de cron als vangnet;
- aanrekening per kiosk (Platformbeheer, Mollie, factuur);
- `kiosk-pi-setup.sh`, tests, een browsertest, en een uitbreiding van de stresstest voor kiosken;
- documentatie, handleiding en help.

**Sprint 26: Kiosk B, QR-betaling, suggesties en talen**
- betalen met QR via Mollie (Bancontact), met webhook;
- talen NL/FR/EN: vertaalbestand en vertalingen van artikels in Beheer;
- suggesties: extra's, en **menu's met een eigen prijs** (ook aan de kassa), waarbij de korting
  verdeeld wordt over de onderdelen;
- de grenzen per kiosk en de melding "printer zonder papier".

## 11. Testen

- Eenheids- en integratietests:
  - prijzen alleen van de server;
  - eerst betaald, dan naar de keuken;
  - opnieuw proberen maakt niets dubbel;
  - de cron werkt achtergebleven bestellingen af;
  - de kiosk mag niets dat een kassa wel mag;
  - de aanrekening telt de kiosken juist.
- Browsertest (Playwright, staand 1080×1920): een volledige bestelling met de oefenterminal.
- De stresstest uitgebreid met kiosken.
- Op de echte Pi met het 27"-scherm: opstarten, stroom eraf en weer erop, wifi weg, en een
  printer zonder papier.

## Open punten

- Mollie-account van de zaak (voor de QR-betaling in Sprint 26).
- Merk en type van het 27"-scherm, de zuil en de bonprinter: na een eerste test met de Pi.
